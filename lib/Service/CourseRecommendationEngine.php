<?php

/**
 * Hermiq CourseRecommendationEngine (ai-course-recommendations).
 *
 * The Hermiq-owned, EU-AI-Act-governed next-best-course recommendation engine.
 * Reads a learner's own `Enrolment`, `Course`, `XapiStatement` and `LearningPlan`
 * objects cross-app from Scholiq's OpenRegister register (the mirror direction of
 * `AssessmentPublishGuard.php`'s proven Scholiq→Hermiq read), computes a
 * DETERMINISTIC weighted-signal score per candidate course, and — only once the
 * ranking is fixed — MAY call the credential-broker-backed `ProviderFactory` to
 * phrase (never re-rank) a natural-language explanation.
 *
 * EU AI Act Annex III §3 posture (see design.md "EU AI Act posture" for the full
 * rationale):
 * - The `course-recommendations` AiFeature gate (2.2 below) is checked FIRST,
 *   before any Scholiq read or LLM call — a disabled feature has zero Scholiq/LLM
 *   footprint, not merely a hidden UI. This check also re-runs on every cached-hit
 *   path (getOrRegenerate() never trusts a stale "was enabled" cache entry): once
 *   the DPO/admin disables the feature, serving stops immediately, not after the
 *   24h TTL.
 * - The ranking (scoreCandidates()) is a pure, deterministic weighted-signal sum
 *   over explicit signals — no LLM call, no training data, fully reproducible from
 *   the same input. An optional LLM call (explain()) ONLY phrases the explanation
 *   string for an already-fixed candidate; it can never add, remove, or reorder a
 *   recommendation, and its prompt is scoped to that ONE candidate's own
 *   `matchedSignals` — never the full candidate list or another learner's data.
 * - No `Enrolment` is ever written by this engine — advisory only.
 *
 * Reconciliation note (kill-switch scope): design.md's "Ranking approach" Stage 2
 * and spec.md's Requirement 4 both describe the tenant kill-switch
 * (`ScheduleService::isOrganisationEngaged()`) as skipping ONLY the optional LLM
 * phrasing step (falls back to a deterministic template; ranking still runs).
 * design.md's "Alternatives considered" section describes a DIFFERENT, rejected
 * alternative ("fail the entire recommendation closed") using near-identical
 * language, which reads as an unreconciled draft-stage note. This implementation
 * follows the two normative Requirement-4/Stage-2 sources (the deterministic
 * ranking is not an "agent run" in `ScheduleService`'s own docblock sense, so
 * halting only the LLM step is the internally-consistent reading) — the engine's
 * unit tests assert this behavior explicitly.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/course-recommendations/spec.md
 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#2-recommendation-engine-cross-app-read-deterministic-scoring-optional-llm-phrasing
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\Contracts\CourseRecommendationEngineInterface;
use OCA\Hermiq\Service\AiFeature\AiFeatureLookup;
use OCA\Hermiq\Service\Course\RecommendationRegeneration;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Cross-app-aware, deterministic-ranking course recommender.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   Reuses seven existing governance/read
 *   collaborators (feature gate, kill-switch, tenant resolution, LLM broker, cross-app
 *   read, persistence, logging) rather than inventing new ones — see design.md "Goals".
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)     scoreCandidates() and the signal
 *   constants are public specifically so tests can exercise the deterministic ranking
 *   as a pure function without mocking any I/O collaborator (task 2.6).
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) The sum of many small, single-purpose
 *   private helpers (gate checks, five independent signal reads, the pure scorer, the
 *   two-stage explanation pipeline, persistence) — mirrors the accepted precedent in
 *   `ScheduleService`/`OrganisationOpsService`/`DeliveryService` for governed-pipeline classes.
 *
 * @spec openspec/specs/course-recommendations/spec.md
 */
class CourseRecommendationEngine implements CourseRecommendationEngineInterface {

	/**
	 * OpenRegister register slug that holds Hermiq's own objects.
	 *
	 * @var string
	 */
	private const HERMIQ_REGISTER = 'hermiq';

	/**
	 * Schema slug for CourseRecommendation objects.
	 *
	 * @var string
	 */
	private const SCHEMA_COURSE_RECOMMENDATION = 'courserecommendation';

	/**
	 * AiFeature slug governing this capability (EU AI Act Annex III §3, high-risk).
	 *
	 * @var string
	 */
	private const AIFEATURE_SLUG = 'course-recommendations';

	/**
	 * The app id STAMPED ONTO a persisted CourseRecommendation.
	 *
	 * 🔴 FROZEN, and deliberately not {@see LearnerSignalRegister::CANONICAL_APP}.
	 * `sourceApp` is a required schema property already carrying `scholiq` in
	 * stored rows and in the mock register; renaming it in code splits the field
	 * into two vocabularies rather than migrating it. Stored data stays put, only
	 * LOOKUPS follow the rename.
	 *
	 * @var string
	 */
	private const SOURCE_APP_STAMP = 'scholiq';

	/**
	 * Unavailable because the DPO has not enabled the AiFeature.
	 *
	 * @var string
	 */
	public const REASON_FEATURE_NOT_ENABLED = 'feature-not-enabled';

	/**
	 * Freshness TTL (hours) — a plain constant, not configurable at this revision.
	 *
	 * @var int
	 */
	private const TTL_HOURS = 24;

	/**
	 * How many top-ranked candidates get an attempted LLM-phrased explanation;
	 * the rest always get the deterministic template (cost/latency bound).
	 *
	 * @var int
	 */
	private const TOP_N_FOR_EXPLANATION = 5;

	/**
	 * Named signal: candidate overlaps an open LearningPlan goal.
	 *
	 * @var string
	 */
	public const SIGNAL_GOAL_ALIGNMENT = CourseCandidateScorer::SIGNAL_GOAL_ALIGNMENT;

	/**
	 * Named signal: candidate continues a programme/parent the learner is already in.
	 *
	 * @var string
	 */
	public const SIGNAL_CURRICULUM_PATH = CourseCandidateScorer::SIGNAL_CURRICULUM_PATH;

	/**
	 * Named signal: candidate is the renewal course for a completed mandatory course.
	 *
	 * @var string
	 */
	public const SIGNAL_MANDATORY_RENEWAL = CourseCandidateScorer::SIGNAL_MANDATORY_RENEWAL;

	/**
	 * Named signal: the learner has recent xAPI activity on a sibling/parent course.
	 *
	 * @var string
	 */
	public const SIGNAL_ENGAGEMENT_RECENCY = CourseCandidateScorer::SIGNAL_ENGAGEMENT_RECENCY;

	/**
	 * Named signal: candidate closes a documented competency gap (optional).
	 *
	 * @var string
	 */
	public const SIGNAL_COMPETENCY_GAP = CourseCandidateScorer::SIGNAL_COMPETENCY_GAP;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister read/write (single write-path).
	 * @param LearnerSignalRegister $signalRegister Tells "app or register absent" from "no data".
	 * @param LearnerSignalReader $signalReader Reads the learner signals from the resolved register.
	 * @param AiFeatureLookup $aiFeatureLookup The AiFeature DPO-ack gate (2.2).
	 * @param ScheduleService $scheduleService The tenant kill-switch (2.3/Stage 2).
	 * @param ProviderFactory $providerFactory Credential-broker-backed LLM call.
	 * @param OrganisationMapper $organisationMapper Resolves the caller's own organisation.
	 * @param LoggerInterface $logger PSR-3 logger.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Eight distinct, reused collaborators.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LearnerSignalRegister $signalRegister,
		private readonly LearnerSignalReader $signalReader,
		private readonly AiFeatureLookup $aiFeatureLookup,
		private readonly ScheduleService $scheduleService,
		private readonly ProviderFactory $providerFactory,
		private readonly OrganisationMapper $organisationMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Serve the learner's current recommendations, regenerating when stale/absent.
	 *
	 * The AiFeature gate and the Scholiq-installed check run UNCONDITIONALLY first
	 * — even on what would otherwise be a fresh-cache hit — so a feature disabled
	 * (or Scholiq uninstalled) after a recommendation was generated stops being
	 * served immediately, not only after the 24h TTL (EU AI Act fail-closed
	 * posture: "the feature genuinely does not compute or serve anything
	 * pre-acknowledgement", design.md "EU AI Act posture" §1).
	 *
	 * @param string $learnerUid The caller's own Nextcloud user id (self-scoped;
	 *                           callers MUST resolve this from their own session,
	 *                           never from request input — spec.md "Recommendation
	 *                           access is self-scoped").
	 *
	 * @return array<string, mixed> The CourseRecommendation payload (plus `uuid`
	 *                              when persisted).
	 *
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-8
	 */
	public function getOrRegenerate(string $learnerUid): array {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		// Gate 1 (2.2): the AiFeature DPO-ack gate — zero Scholiq/LLM footprint
		// when missing or not enabled.
		$feature = $this->aiFeatureLookup->findBySlug(slug: self::AIFEATURE_SLUG);
		if ($feature === null || (string)($feature->getObject()['lifecycle'] ?? '') !== 'enabled') {
			return $this->unavailableResult(learnerUid: $learnerUid, reason: self::REASON_FEATURE_NOT_ENABLED);
		}

		// Gate 2 (2.4, extended): the learner-signal app AND its register, asked
		// together because they can disagree. Asking only the first half is what
		// let a pinned slug read nothing and report success; the why is in
		// {@see LearnerSignalRegister}.
		['slug' => $registerSlug, 'reason' => $absenceReason] = $this->signalRegister->slugOrReason();
		if ($registerSlug === null) {
			return $this->unavailableResult(learnerUid: $learnerUid, reason: (string)$absenceReason);
		}

		$existing = $this->findExistingRecommendation(learnerUid: $learnerUid);
		$fresh    = self::freshPayload(existing: $existing, now: $now);
		if ($fresh !== null) {
			return $fresh;
		}

		return $this->regenerate(
			learnerUid: $learnerUid,
			regeneration: new RecommendationRegeneration(
				existing: $existing,
				now: $now,
				registerSlug: $registerSlug
			)
		);
	}//end getOrRegenerate()

	/**
	 * The stored recommendation's payload when it is still fresh, so no regeneration is needed.
	 *
	 * @param ObjectEntity|null $existing The learner's stored recommendation, if any.
	 * @param DateTimeImmutable $now      The current time (UTC).
	 *
	 * @return array<string, mixed>|null The payload with its `uuid`, or null when it must be regenerated.
	 */
	private static function freshPayload(?ObjectEntity $existing, DateTimeImmutable $now): ?array {
		if ($existing === null) {
			return null;
		}

		$data = $existing->getObject();
		if (self::isFreshAt(data: $data, now: $now) === false) {
			return null;
		}

		$data['uuid'] = (string)$existing->getUuid();
		return $data;
	}//end freshPayload()

	/**
	 * Whether a stored recommendation is marked fresh and has not gone stale yet.
	 *
	 * @param array<string, mixed> $data The stored recommendation.
	 * @param DateTimeImmutable    $now  The current time (UTC).
	 *
	 * @return bool
	 */
	private static function isFreshAt(array $data, DateTimeImmutable $now): bool {
		return (string)($data['status'] ?? '') === 'fresh' && self::isAfter(stamp: ($data['staleAt'] ?? null), now: $now) === true;
	}//end isFreshAt()

	/**
	 * Whether a stored timestamp lies after now; a missing or empty one does not.
	 *
	 * @param mixed             $stamp The stored timestamp.
	 * @param DateTimeImmutable $now   The current time (UTC).
	 *
	 * @return bool
	 */
	private static function isAfter(mixed $stamp, DateTimeImmutable $now): bool {
		return is_string($stamp) === true && $stamp !== '' && $now < new DateTimeImmutable($stamp);
	}//end isAfter()

	/**
	 * Compute a fresh recommendation set (both gates already passed) and persist it.
	 *
	 * @param string $learnerUid The learner's NC user id.
	 * @param RecommendationRegeneration $regeneration The stored recommendation being regenerated, and where it lives.
	 *
	 * @return array<string, mixed> The persisted (or, on a write failure, in-memory) payload.
	 *
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-5
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-6
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-7
	 */
	private function regenerate(string $learnerUid, RecommendationRegeneration $regeneration): array {
		$existing = $regeneration->existing;
		$now = $regeneration->now;
		$organisation = $this->resolveOrganisation(uid: $learnerUid);
		$signals = $this->signalReader->collect(learnerUid: $learnerUid, registerSlug: $regeneration->registerSlug);
		$ranked = $this->rankSignals(signals: $signals, now: $now);

		$payload = $this->regeneratedPayload(
			base: ['learnerId' => $learnerUid, 'tenantId' => $organisation, 'now' => $now, 'existing' => $existing],
			signals: $signals,
			ranked: $ranked,
			explained: $this->explainedFor(ranked: $ranked, organisation: $organisation)
		);

		return $this->persist(payload: $payload, existingUuid: self::uuidOf(object: $existing));
	}//end regenerate()

	/**
	 * Score the collected signals into ranked candidates.
	 *
	 * @param array<string, mixed> $signals The collected signals.
	 * @param DateTimeImmutable    $now     The generation time (UTC).
	 *
	 * @return array<string, mixed> The scored candidates.
	 */
	private function rankSignals(array $signals, DateTimeImmutable $now): array {
		return $this->scoreCandidates(
			courses: $signals['courses'],
			enrolments: $signals['enrolments'],
			xapiStatements: $signals['xapiStatements'],
			goals: $signals['goals'],
			gapIds: $signals['gapIds'],
			now: $now
		);
	}//end rankSignals()

	/**
	 * The uuid of a stored object, or null when there is none.
	 *
	 * @param ObjectEntity|null $object The stored recommendation, if any.
	 *
	 * @return string|null
	 */
	private static function uuidOf(?ObjectEntity $object): ?string {
		if ($object === null) {
			return null;
		}

		return (string)$object->getUuid();
	}//end uuidOf()

	/**
	 * The ranked recommendations with their explanation, honouring the kill-switch.
	 *
	 * @param array<string, mixed> $ranked       The scored candidates.
	 * @param string               $organisation The learner's organisation, '' when it has none.
	 *
	 * @return array<string, mixed> The recommendations, the explanation mode and the model used.
	 */
	private function explainedFor(array $ranked, string $organisation): array {
		[$recommendations, $mode, $model] = $this->explain(
			recommendations: $ranked['recommendations'],
			organisation: $organisation,
			killSwitchEngaged: ($organisation !== '' && $this->scheduleService->isOrganisationEngaged(organisation: $organisation) === true)
		);

		return ['recommendations' => $recommendations, 'mode' => $mode, 'model' => $model];
	}//end explainedFor()

	/**
	 * The payload of a freshly generated recommendation set.
	 *
	 * @param array<string, mixed> $base      The learner, tenant, generation time and the set it replaces.
	 * @param array<string, mixed> $signals   The collected signals.
	 * @param array<string, mixed> $ranked    The scored candidates.
	 * @param array<string, mixed> $explained The recommendations with their explanation mode and model.
	 *
	 * @return array<string, mixed> The payload to persist.
	 *
	 * @spec openspec/specs/course-recommendations/spec.md
	 */
	private function regeneratedPayload(array $base, array $signals, array $ranked, array $explained): array {
		$now      = $base['now'];
		$existing = $base['existing'];
		$viewedAt = null;
		if ($existing !== null) {
			$viewedAt = ($existing->getObject()['viewedAt'] ?? null);
		}

		return [
			'learnerId' => $base['learnerId'],
			'sourceApp' => self::SOURCE_APP_STAMP,
			'tenantId' => $base['tenantId'],
			'status' => 'fresh',
			'generatedAt' => $now->format('c'),
			'staleAt' => $now->add(new DateInterval('PT' . self::TTL_HOURS . 'H'))->format('c'),
			'signalsUsed' => $signals['signalsUsed'],
			'candidateCount' => $ranked['candidateCount'],
			'recommendations' => $explained['recommendations'],
			'explanationMode' => $explained['mode'],
			'modelUsed' => $explained['model'],
			'viewedAt' => $viewedAt,
		];
	}//end regeneratedPayload()

	/**
	 * Persist the computed payload via ObjectService (single write-path); on a
	 * write failure, log and return the in-memory payload rather than raising —
	 * the caller already has a fully-computed, correctly-explained result even
	 * when the cache write itself fails.
	 *
	 * @param array<string, mixed> $payload The CourseRecommendation payload.
	 * @param string|null $existingUuid The uuid to update, or null to create.
	 *
	 * @return array<string, mixed> The persisted (or in-memory) payload.
	 */
	private function persist(array $payload, ?string $existingUuid): array {
		try {
			$saved = $this->objectService->saveObject(
				object: $payload,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: self::HERMIQ_REGISTER,
							schema: self::SCHEMA_COURSE_RECOMMENDATION
						),
					uuid: $existingUuid
				)
			);
			$result = $saved->getObject();
			$result['uuid'] = (string)$saved->getUuid();
			return $result;
		} catch (Throwable $e) {
			$this->logger->error(
				'[CourseRecommendationEngine] Could not persist the recommendation set: ' . $e->getMessage(),
				['exception' => $e]
			);
			return $payload;
		}

	}//end persist()

	/**
	 * Pure, deterministic candidate filter + weighted score — no I/O, unit-testable
	 * directly. Same inputs always produce the same `rank`/`score`/`matchedSignals`
	 * (spec.md "Re-running the deterministic stage on the same data yields the same
	 * ranking"). The scoring itself lives in CourseCandidateScorer.
	 *
	 * Candidate set = published Course objects (already filtered by the caller's
	 * read query) minus courses the learner has an active/completed Enrolment for.
	 * A candidate with zero matched signals is excluded — spec.md "A recommendation
	 * is never returned without an explanation" requires at least one matched
	 * signal, so a signal-less candidate cannot be validly explained.
	 *
	 * @param array<int, array<string, mixed>> $courses Course payloads (each carries `_uuid`).
	 * @param array<int, array<string, mixed>> $enrolments The learner's Enrolment payloads.
	 * @param array<int, array<string, mixed>> $xapiStatements The learner's XapiStatement payloads.
	 * @param array<int, array<string, mixed>> $goals The learner's OPEN LearningPlan goals.
	 * @param array<int, string> $gapIds Competency ids representing an open gap.
	 * @param DateTimeImmutable $now The current time (recency window anchor).
	 *
	 * @return array{candidateCount: int, recommendations: array<int, array<string, mixed>>}
	 *
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-6
	 * @spec openspec/specs/course-recommendations/spec.md#requirement-ranking-is-deterministic-and-reproducible-explanation-phrasing-is-optional-and-never-changes-it
	 */
	public function scoreCandidates(
		array $courses,
		array $enrolments,
		array $xapiStatements,
		array $goals,
		array $gapIds,
		DateTimeImmutable $now,
	): array {
		return (new CourseCandidateScorer())->score(
			learner: [
				'courses' => $courses,
				'enrolments' => $enrolments,
				'xapiStatements' => $xapiStatements,
				'goals' => $goals,
				'gapIds' => $gapIds,
			],
			now: $now
		);
	}//end scoreCandidates()

	/**
	 * Optional explanation phrasing (Stage 2) — never alters rank/score/matchedSignals
	 * or the candidate set; only ever sets/overwrites the `explanation` string.
	 *
	 * The tenant kill-switch and a `ProviderUnavailableException` (or any other LLM
	 * failure) are treated identically: fall back to the deterministic template.
	 * The LLM is resolved ONCE per call (not per-candidate) so a genuinely
	 * unavailable provider does not retry N times; a per-candidate call failure
	 * (e.g. a later candidate) still degrades that ONE candidate to its template
	 * without affecting the others already phrased.
	 *
	 * @param array<int, array<string, mixed>> $recommendations The ranked, deterministic candidates.
	 * @param string $organisation The caller's organisation (model-policy scope).
	 * @param bool $killSwitchEngaged Whether the tenant kill-switch is engaged.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: string, 2: string|null}
	 *                                                                               [recommendations-with-explanation, explanationMode, modelUsed]
	 *
	 * @spec openspec/changes/archive/2026-07-16-ai-course-recommendations/tasks.md#task-2-7
	 * @spec openspec/specs/course-recommendations/spec.md#requirement-a-recommendation-is-never-returned-without-an-explanation
	 */
	private function explain(array $recommendations, string $organisation, bool $killSwitchEngaged): array {
		$driver = null;
		$explanationMode = 'template';
		$modelUsed = null;

		if ($killSwitchEngaged === false) {
			$driver = $this->resolveLlmDriver(organisation: $organisation);
		}

		foreach ($recommendations as $i => $candidate) {
			$explanation = null;

			if ($driver !== null && $i < self::TOP_N_FOR_EXPLANATION) {
				$explanation = $this->tryLlmExplanation(candidate: $candidate);
				if ($explanation !== null) {
					$explanationMode = 'llm-assisted';
					$modelUsed = $driver->provider . ':' . $driver->model;
				}
			}

			if ($explanation === null) {
				$explanation = $this->buildTemplateExplanation(candidate: $candidate);
			}

			$recommendations[$i]['explanation'] = $explanation;
		}

		return [$recommendations, $explanationMode, $modelUsed];
	}//end explain()

	/**
	 * Resolve the currently-configured chat driver, or null when unavailable —
	 * resolved ONCE per explain() call (not per-candidate) so a genuinely
	 * unavailable provider does not retry N times.
	 *
	 * @param string $organisation The caller's organisation (model-policy scope), or ''.
	 *
	 * @return ChatDriver|null The resolved driver, or null when unavailable.
	 */
	private function resolveLlmDriver(string $organisation): ?ChatDriver {
		$organisationScope = null;
		if ($organisation !== '') {
			$organisationScope = $organisation;
		}

		try {
			$llmConfig = $this->providerFactory->getLlmConfig();
			return $this->providerFactory->createChatDriver(llmConfig: $llmConfig, organisation: $organisationScope);
		} catch (Throwable $e) {
			$this->logger->info(
				'[CourseRecommendationEngine] LLM provider unavailable; using deterministic '
				. 'template explanations: ' . $e->getMessage()
			);
			return null;
		}

	}//end resolveLlmDriver()

	/**
	 * Attempt the LLM-phrased explanation for ONE candidate; a per-candidate
	 * failure degrades only that candidate to its template, without affecting
	 * candidates already phrased.
	 *
	 * @param array<string, mixed> $candidate One scored candidate.
	 *
	 * @return string|null The phrased explanation, or null on failure/empty output.
	 */
	private function tryLlmExplanation(array $candidate): ?string {
		try {
			$text = trim($this->providerFactory->generateText(prompt: $this->buildExplanationPrompt(candidate: $candidate)));
			if ($text !== '') {
				return $text;
			}

			return null;
		} catch (Throwable $e) {
			$this->logger->info(
				'[CourseRecommendationEngine] LLM phrasing failed for one candidate; using the '
				. 'deterministic template for it: ' . $e->getMessage()
			);
			return null;
		}

	}//end tryLlmExplanation()

	/**
	 * Build the LLM explanation prompt for ONE candidate — scoped strictly to that
	 * candidate's own `matchedSignals`; never includes the full candidate list or
	 * any other learner's data (spec.md "LLM phrasing does not change which
	 * courses are recommended").
	 *
	 * @param array<string, mixed> $candidate One scored candidate.
	 *
	 * @return string The prompt.
	 */
	private function buildExplanationPrompt(array $candidate): string {
		$labels = array_map(fn (string $signal): string => $this->signalLabel(signal: $signal), (array)($candidate['matchedSignals'] ?? []));

		return 'Write one or two short, plain-language sentences (no markdown, no lists) explaining to a '
			. 'learner why the course "' . ($candidate['courseName'] ?? '') . '" (' . ($candidate['courseCode'] ?? '') . ') '
			. 'is being recommended, based strictly on these matched signals and nothing else: '
			. implode('; ', $labels) . '. Do not invent facts beyond these signals. Do not mention any other course.';

	}//end buildExplanationPrompt()

	/**
	 * Build the deterministic, template-built explanation for one candidate,
	 * grounded strictly in its own `matchedSignals` — never absent (spec.md "A
	 * recommendation is never returned without an explanation").
	 *
	 * @param array<string, mixed> $candidate One scored candidate.
	 *
	 * @return string The explanation.
	 */
	private function buildTemplateExplanation(array $candidate): string {
		$labels = array_map(fn (string $signal): string => $this->signalLabel(signal: $signal), (array)($candidate['matchedSignals'] ?? []));
		$courseName = (string)($candidate['courseName'] ?? 'This course');
		if ($labels === []) {
			// Defensive only — scoreCandidates() already excludes signal-less candidates.
			return $courseName . ' is recommended.';
		}

		return $courseName . ' is recommended because it ' . implode('; and it ', $labels) . '.';
	}//end buildTemplateExplanation()

	/**
	 * Human-readable label for one named signal (used by both explanation paths).
	 *
	 * @param string $signal One of the SIGNAL_* constants.
	 *
	 * @return string The label.
	 */
	private function signalLabel(string $signal): string {
		return match ($signal) {
			self::SIGNAL_GOAL_ALIGNMENT => 'aligns with one of your open learning-plan goals',
			self::SIGNAL_CURRICULUM_PATH => 'continues a curriculum path you are already enrolled in',
			self::SIGNAL_MANDATORY_RENEWAL => 'is the renewal training for a mandatory course you completed',
			self::SIGNAL_ENGAGEMENT_RECENCY => 'follows on from courses you have recently been active in',
			self::SIGNAL_COMPETENCY_GAP => 'closes a documented competency gap',
			default => 'matches your learning profile',
		};

	}//end signalLabel()

	/**
	 * Find the learner's existing persisted CourseRecommendation, if any.
	 *
	 * @param string $learnerUid The learner's NC user id.
	 *
	 * @return ObjectEntity|null The object, or null when absent.
	 */
	private function findExistingRecommendation(string $learnerUid): ?ObjectEntity {
		$objects = $this->objectService
			->setRegister(self::HERMIQ_REGISTER)
			->setSchema(self::SCHEMA_COURSE_RECOMMENDATION)
			->findAll(config: ['filters' => ['learnerId' => $learnerUid], 'limit' => 1]);

		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity) {
				return $object;
			}
		}

		return null;
	}//end findExistingRecommendation()

	/**
	 * Resolve the caller's own organisation (for the kill-switch check + model
	 * policy scope) — reuses `OrganisationMapper::findByUserId()`, the same
	 * primitive `DashboardController::provideKillSwitchCapability()` already
	 * uses. A read failure degrades to "no organisation" (kill-switch check
	 * no-ops; the AiFeature gate remains the primary fail-closed control).
	 *
	 * @param string $uid The Nextcloud user id.
	 *
	 * @return string The organisation UUID, or an empty string.
	 */
	private function resolveOrganisation(string $uid): string {
		try {
			$organisations = $this->organisationMapper->findByUserId($uid);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[CourseRecommendationEngine] Could not resolve an organisation for "' . $uid . '": ' . $e->getMessage()
			);
			return '';
		}

		foreach ($organisations as $organisation) {
			$uuid = (string)$organisation->getUuid();
			if ($uuid !== '') {
				return $uuid;
			}
		}

		return '';
	}//end resolveOrganisation()

	/**
	 * The in-memory "unavailable" result for a fully-gated request — never
	 * persisted (zero Scholiq/LLM footprint per the AiFeature-disabled /
	 * Scholiq-absent gates).
	 *
	 * Carries WHY: three different repairs used to arrive here as one indistinct
	 * `unavailable`, and the absent-register one did not arrive here at all. The
	 * field is additive and this payload is never persisted, so the
	 * CourseRecommendation schema is untouched by it.
	 *
	 * @param string $learnerUid The learner's NC user id.
	 * @param string $reason One of the REASON_* constants.
	 *
	 * @return array<string, mixed> The unavailable payload.
	 */
	private function unavailableResult(string $learnerUid, string $reason): array {
		return [
			'learnerId' => $learnerUid,
			'sourceApp' => self::SOURCE_APP_STAMP,
			'tenantId' => '',
			'status' => 'unavailable',
			'unavailableReason' => $reason,
			'generatedAt' => null,
			'staleAt' => null,
			'signalsUsed' => [
				'enrolmentCount' => 0,
				'completedCourseCount' => 0,
				'xapiStatementCount' => 0,
				'goalCount' => 0,
				'competencyDataAvailable' => false,
			],
			'candidateCount' => 0,
			'recommendations' => [],
			'explanationMode' => 'template',
			'modelUsed' => null,
			'viewedAt' => null,
		];

	}//end unavailableResult()
}//end class
