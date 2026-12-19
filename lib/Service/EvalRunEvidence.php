<?php

/**
 * Hermiq EvalRunEvidence.
 *
 * The audit entry, failure captures and level-5 evidence an eval run leaves behind.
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
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\BackgroundJob\SkillLearningsCaptureJob;
use OCA\Hermiq\Service\Eval\L5EvidenceContext;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Evidence written after an eval run.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
final class EvalRunEvidence {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for Skill objects (l5 evidence write-back target;
	 * namespaced to avoid a cross-app slug collision).
	 *
	 * @var string
	 */
	private const SKILL_SCHEMA = 'agentskill';

	/**
	 * Constructor.
	 *
	 * @param ObjectService       $objectService       OpenRegister object read/write.
	 * @param IJobList            $jobList             Background jobs.
	 * @param LoggerInterface     $logger              Diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Skill-learnings design.md Decision 8 PRODUCER: for every FAILING case of a
	 * COMPLETED eval run that actually exercised skills, enqueue the post-run
	 * learnings capture job carrying the failed-eval marker
	 * `<evalRunUuid>#<caseIndex>` — the promotion pass promotes a candidate with
	 * this marker regardless of confirmation count ("explains a failed eval case").
	 *
	 * Deliberately NEVER called from `runDraftComparison()` (its `draft-comparison`
	 * status would be filtered here anyway): a draft's transient content must never
	 * write learnings. Runs AFTER the audit write (the capture job reads the trace
	 * from that entry via `context.runId`), and mirrors
	 * `ScheduleService::enqueueLearningsCapture()`'s hard non-fatal contract — an
	 * enqueue failure is logged and swallowed, never failing the eval run.
	 *
	 * The capture pass is idempotent per (skill, runId): with several failing
	 * cases the first executed job captures and stamps the run id, later jobs
	 * no-op — one marker per run's candidates, exactly what promotion needs.
	 *
	 * @param RecordedEvalRun $recorded The persisted run: its final status, (with-half)
	 *                                  case results, exposed skills, agent and
	 *                                  organisation (budget scope).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-failure-isolated-from-the-run
	 */
	public function enqueueEvalFailCaptures(RecordedEvalRun $recorded): void {
		if ($recorded->status !== 'completed' || $recorded->skillsUsed === []) {
			return;
		}

		foreach ($recorded->results as $result) {
			// Entries are built in-process by executeCase(), so the shape is
			// guaranteed — only the pass/fail verdict needs checking.
			if (($result['passed'] ?? null) === false) {
				$this->enqueueEvalFailCapture(recorded: $recorded, caseIndex: (int)($result['caseIndex'] ?? 0));
			}
		}

	}//end enqueueEvalFailCaptures()

	/**
	 * Enqueue the learnings capture job for one failing case; a failure is logged
	 * and swallowed.
	 *
	 * @param RecordedEvalRun $recorded  The persisted run.
	 * @param int             $caseIndex The failing case's index.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-failure-isolated-from-the-run
	 */
	private function enqueueEvalFailCapture(RecordedEvalRun $recorded, int $caseIndex): void {
		try {
			$this->jobList->add(SkillLearningsCaptureJob::class, $this->evalFailCaptureArgument(recorded: $recorded, caseIndex: $caseIndex));
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not enqueue eval-fail learnings capture for run %s: %s',
					(string)$recorded->evalRun->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
		}

	}//end enqueueEvalFailCapture()

	/**
	 * The capture job's argument for one failing case.
	 *
	 * @param RecordedEvalRun $recorded  The persisted run.
	 * @param int             $caseIndex The failing case's index.
	 *
	 * @return array<string, mixed>
	 */
	private function evalFailCaptureArgument(RecordedEvalRun $recorded, int $caseIndex): array {
		$evalRunUuid = (string)$recorded->evalRun->getUuid();

		return [
			'runId' => $evalRunUuid,
			// The trace anchor: the audit entry lives ON the EvalRun
			// object (same lookup shape a Schedule's runs use).
			'scheduleUuid' => $evalRunUuid,
			'agentId' => $recorded->agentId,
			'skillIds' => $recorded->skillsUsed,
			'organisation' => $recorded->organisation,
			'evalFail' => $evalRunUuid . '#' . $caseIndex,
		];

	}//end evalFailCaptureArgument()

	/**
	 * Write `levelEvidence.l5` on each linked skill after a COMPLETED paired run —
	 * the codebase's ONLY l5 writer (client writes stay silently preserved-over per
	 * the skill-maturity-model contract). Per skill: read the CURRENT stored
	 * object, patch ONLY `levelEvidence.l5` (OR saveObject is PUT-semantic — every
	 * other field is carried forward verbatim), never touching `body`,
	 * `frontmatter`, `files`, `state`, `installedOn`, or `maturityLevel`; the
	 * level itself updates on the next qualify, never here. The `mode` marker
	 * keeps joint evidence honest: a `joint` delta is the joint contribution of
	 * the linked set, `per-skill` is that skill's true marginal. Per-skill
	 * failures are logged, never fatal — one unresolvable skill must not void the
	 * others' evidence.
	 *
	 * @param array<int,array<string,mixed>> $skillResults The run's per-skill entries.
	 * @param L5EvidenceContext $l5Context The dataset, attribution and time the level-5 evidence belongs to.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	public function writeL5Evidence(array $skillResults, L5EvidenceContext $l5Context): void {
		foreach ($skillResults as $entry) {
			$skillId = (string)($entry['skillId'] ?? '');
			if ($skillId !== '') {
				$this->tryWriteSkillL5(skillId: $skillId, l5: self::l5Record(entry: $entry, l5Context: $l5Context));
			}
		}
	}//end writeL5Evidence()

	/**
	 * Write one skill's level-5 evidence, logging (never throwing) a failure so one
	 * unresolvable skill does not void the others' evidence.
	 *
	 * @param string               $skillId The skill uuid.
	 * @param array<string, mixed> $l5      The level-5 evidence record.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	private function tryWriteSkillL5(string $skillId, array $l5): void {
		try {
			$this->writeSkillL5(skillId: $skillId, l5: $l5);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq could not write l5 evidence on skill %s: %s', $skillId, $e->getMessage()),
				['exception' => $e]
			);
		}
	}//end tryWriteSkillL5()

	/**
	 * Write one skill's level-5 evidence; a skill that cannot be resolved is logged and skipped.
	 *
	 * @param string               $skillId The skill uuid.
	 * @param array<string, mixed> $l5      The level-5 evidence record.
	 *
	 * @return void
	 *
	 * @throws Throwable If the skill could not be read or saved; tryWriteSkillL5() logs it.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	private function writeSkillL5(string $skillId, array $l5): void {
		$skill = $this->findSkill(skillId: $skillId);
		if (($skill instanceof ObjectEntity) === false) {
			$this->logger->warning(
				sprintf('Hermiq paired eval could not resolve skill %s for l5 evidence — skipped.', $skillId)
			);
			return;
		}

		$this->saveSkill(skillId: $skillId, data: self::withL5(data: $skill->getObject(), l5: $l5));
	}//end writeSkillL5()

	/**
	 * A skill's data with its level-5 evidence set (other levels kept).
	 *
	 * @param array<string, mixed> $data The skill's data.
	 * @param array<string, mixed> $l5   The level-5 evidence record.
	 *
	 * @return array<string, mixed> The data.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	private static function withL5(array $data, array $l5): array {
		$evidence = ($data['levelEvidence'] ?? []);
		if (is_array($evidence) === false) {
			$evidence = [];
		}

		$evidence['l5'] = $l5;
		$data['levelEvidence'] = $evidence;

		return $data;
	}//end withL5()

	/**
	 * Save a skill as the system.
	 *
	 * @param string               $skillId The skill uuid.
	 * @param array<string, mixed> $data    The skill's data.
	 *
	 * @return void
	 *
	 * @throws Throwable If the skill could not be saved.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	private function saveSkill(string $skillId, array $data): void {
		$this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA),
				uuid: $skillId
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveSkill()

	/**
	 * The level-5 evidence record for one skill.
	 *
	 * @param array<string, mixed> $entry     The run's entry for this skill.
	 * @param L5EvidenceContext    $l5Context The dataset, attribution and time the evidence belongs to.
	 *
	 * @return array<string, mixed> The record.
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-completed-paired-run-is-the-only-writer-of-l5-evidence
	 */
	private static function l5Record(array $entry, L5EvidenceContext $l5Context): array {
		return [
			'evalDatasetId' => $l5Context->datasetId,
			'passRate' => (float)($entry['passRateWith'] ?? 0.0),
			'baselineDelta' => (float)($entry['baselineDelta'] ?? 0.0),
			'lastValidated' => $l5Context->endedAt->format('c'),
			'mode' => $l5Context->attributionMode,
		];
	}//end l5Record()

	/**
	 * One skill by uuid, read as the system.
	 *
	 * @param string $skillId The skill uuid.
	 *
	 * @return mixed What the object store returns for it.
	 */
	private function findSkill(string $skillId): mixed {
		$options = new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA);
		return $this->objectService->find(id: $skillId, options: $options, _rbac: false, _multitenancy: false);
	}//end findSkill()
}//end class
