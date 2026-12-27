<?php

/**
 * Hermiq: Stores an evaluation run and reads the previous one.
 *
 * Split out of EvalRunService, which keeps the order of one evaluation run.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Service\Eval\L5EvidenceContext;
use OCA\Hermiq\Service\Eval\EvalRunRecord;
use DateTime;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stores an evaluation run and reads the previous one.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalRunStore {

	/**
	 * OpenRegister schema slug for EvalRun objects.
	 *
	 * @var string
	 */
	private const EVALRUN_SCHEMA = 'evalrun';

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
	 * @param ObjectService $objectService Injected.
	 * @param LoggerInterface $logger Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Persist the completed (or failed) EvalRun object via OpenRegister's single
	 * write-path, pinned to the target agent's organisation (mirrors
	 * `BudgetService::create()`'s `@self.organisation` trick) rather than the
	 * acting user's own active organisation.
	 *
	 * @param EvalRunRecord $record What one stored eval run records.
	 *
	 * @return ObjectEntity The persisted EvalRun.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Every field is a distinct EvalRun
	 *   column being persisted, not a logic-bearing argument list.
	 * @SuppressWarnings(PHPMD.LongVariable)           $regressionThresholdPercent mirrors
	 *   the persisted EvalRun schema field of the same name — the clarity IS the length.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function persistEvalRun(EvalRunRecord $record): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->evalRunPayload(record: $record),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::EVALRUN_SCHEMA)),
			_rbac: false,
			_multitenancy: false
		);
	}//end persistEvalRun()

	/**
	 * The EvalRun object's data: its identity, its outcome, the pinned organisation, then
	 * the paired-mode fields (a plain run's payload is byte-identical to before: `$extra`
	 * empty adds no key).
	 *
	 * @param EvalRunRecord $record What one stored eval run records.
	 *
	 * @return array<string, mixed> The object data to save.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private function evalRunPayload(EvalRunRecord $record): array {
		return array_merge(
			[
				'datasetId' => $record->datasetId,
				'agentId' => $record->agentId,
				'agentVersionId' => $record->agentVersionId,
				'status' => $record->status,
				'startedAt' => $record->startedAt->format('c'),
				'endedAt' => $record->endedAt->format('c'),
			],
			$this->evalRunOutcome(record: $record),
			['@self' => ['organisation' => $record->organisation]],
			$record->extra
		);
	}//end evalRunPayload()

	/**
	 * The result fields of an EvalRun: its results, pass rate and regression gate.
	 *
	 * @param EvalRunRecord $record What one stored eval run records.
	 *
	 * @return array<string, mixed> The outcome fields.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private function evalRunOutcome(EvalRunRecord $record): array {
		return [
			'results' => $record->results,
			'passRate' => $record->passRate,
			'regressionGateResult' => $record->regressionGateResult,
			'previousPassRate' => $record->previousPassRate,
			'regressionThresholdPercent' => $record->regressionThresholdPercent,
		];
	}//end evalRunOutcome()

	/**
	 * Load the most recent completed EvalRun for the same dataset+agent, system-wide
	 * (fails open to null on a read error — a regression-gate comparison is never
	 * worth breaking the run over).
	 *
	 * @param string $datasetId The dataset UUID.
	 * @param string $agentId The agent UUID.
	 *
	 * @return ObjectEntity|null The most recent completed run, or null when none exists.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function findPreviousCompletedRun(string $datasetId, string $agentId): ?ObjectEntity {
		try {
			$objects = $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::EVALRUN_SCHEMA)
				->findAll(config: ['limit' => 1000], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq could not load prior eval runs for the regression gate: ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		$matching = $this->completedRunsOf(objects: $objects, datasetId: $datasetId, agentId: $agentId);

		if ($matching === []) {
			return null;
		}

		usort($matching, $this->newestFirst(...));

		return $matching[0];
	}//end findPreviousCompletedRun()

	/**
	 * The completed EvalRuns of one dataset and agent among the listed objects.
	 *
	 * @param iterable $objects   The listed objects.
	 * @param string   $datasetId The dataset UUID.
	 * @param string   $agentId   The agent UUID.
	 *
	 * @return array<int, ObjectEntity> The matching runs, in listed order.
	 */
	private function completedRunsOf(iterable $objects, string $datasetId, string $agentId): array {
		$matching = [];
		foreach ($objects as $object) {
			if ($this->isCompletedRunOf(object: $object, datasetId: $datasetId, agentId: $agentId) === true) {
				$matching[] = $object;
			}
		}

		return $matching;
	}//end completedRunsOf()

	/**
	 * Order two runs newest first, a run without a creation time counting as the oldest.
	 *
	 * @param ObjectEntity $left  One run.
	 * @param ObjectEntity $right The other run.
	 *
	 * @return int Negative when the left run is newer.
	 */
	private function newestFirst(ObjectEntity $left, ObjectEntity $right): int {
		$leftCreated = ($left->getCreated() ?? new DateTime('@0'));
		$rightCreated = ($right->getCreated() ?? new DateTime('@0'));
		return ($rightCreated <=> $leftCreated);
	}//end newestFirst()

	/**
	 * Whether an object is a completed EvalRun of this dataset and agent.
	 *
	 * @param mixed  $object    A listed object.
	 * @param string $datasetId The dataset UUID.
	 * @param string $agentId   The agent UUID.
	 *
	 * @return bool True for a completed run of the dataset and agent.
	 */
	private function isCompletedRunOf(mixed $object, string $datasetId, string $agentId): bool {
		if (($object instanceof ObjectEntity) === false) {
			return false;
		}

		$data = $object->getObject();
		foreach (['datasetId' => $datasetId, 'agentId' => $agentId, 'status' => 'completed'] as $key => $expected) {
			if ((string)($data[$key] ?? '') !== $expected) {
				return false;
			}
		}

		return true;
	}//end isCompletedRunOf()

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
	private function writeL5Evidence(array $skillResults, L5EvidenceContext $l5Context): void {
		foreach ($skillResults as $entry) {
			$skillId = (string)($entry['skillId'] ?? '');
			if ($skillId === '') {
				continue;
			}

			try {
				$this->writeSkillL5(entry: $entry, l5Context: $l5Context);
			} catch (Throwable $e) {
				$this->logger->warning(
					sprintf('Hermiq could not write l5 evidence on skill %s: %s', $skillId, $e->getMessage()),
					['exception' => $e]
				);
			}
		}
	}//end writeL5Evidence()

	/**
	 * Write one skill's l5 evidence; a skill that does not resolve is skipped with a warning.
	 *
	 * @param array<string, mixed> $entry     The skill's paired result (skillId, passRateWith, baselineDelta).
	 * @param L5EvidenceContext    $l5Context The dataset, attribution mode and end time of the run.
	 *
	 * @return void
	 *
	 * @throws Throwable When reading or saving the skill fails.
	 */
	private function writeSkillL5(array $entry, L5EvidenceContext $l5Context): void {
		$skillId = (string)$entry['skillId'];
		$skill = $this->findSkill(skillId: $skillId);
		if ($skill === null) {
			return;
		}

		$data = $skill->getObject();
		$l5 = $this->l5Of(entry: $entry, l5Context: $l5Context);
		$data['levelEvidence'] = $this->withL5(evidence: ($data['levelEvidence'] ?? []), l5: $l5);

		$target = new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA);
		$options = new ObjectSaveOptions(target: $target, uuid: $skillId);
		$this->objectService->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);
	}//end writeSkillL5()

	/**
	 * The skill, unscoped; null (with a warning) when it does not resolve.
	 *
	 * @param string $skillId The skill's UUID.
	 *
	 * @return ObjectEntity|null The skill, or null.
	 */
	private function findSkill(string $skillId): ?ObjectEntity {
		$skill = $this->objectService->find(
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA),
			id: $skillId,
			_multitenancy: false,
			_rbac: false
		);
		if (($skill instanceof ObjectEntity) === false) {
			$this->logger->warning(sprintf('Hermiq paired eval could not resolve skill %s for l5 evidence — skipped.', $skillId));
			return null;
		}

		return $skill;
	}//end findSkill()

	/**
	 * The skill's level evidence with its l5 entry replaced; other levels are kept.
	 *
	 * @param mixed                $evidence The skill's current `levelEvidence`.
	 * @param array<string, mixed> $l5       The new l5 entry.
	 *
	 * @return array<string, mixed> The level evidence to store.
	 */
	private function withL5(mixed $evidence, array $l5): array {
		if (is_array($evidence) === false) {
			$evidence = [];
		}

		$evidence['l5'] = $l5;
		return $evidence;
	}//end withL5()

	/**
	 * The l5 entry for one skill's paired result.
	 *
	 * @param array<string, mixed> $entry     The skill's paired result.
	 * @param L5EvidenceContext    $l5Context The dataset, attribution mode and end time of the run.
	 *
	 * @return array{evalDatasetId: string, passRate: float, baselineDelta: float, lastValidated: string, mode: string} The entry.
	 */
	private function l5Of(array $entry, L5EvidenceContext $l5Context): array {
		return [
			'evalDatasetId' => $l5Context->datasetId,
			'passRate' => (float)($entry['passRateWith'] ?? 0.0),
			'baselineDelta' => (float)($entry['baselineDelta'] ?? 0.0),
			'lastValidated' => $l5Context->endedAt->format('c'),
			'mode' => $l5Context->attributionMode,
		];
	}//end l5Of()

	/**
	 * The persisted run with the run context's start time, usage, exposed skills
	 * and agent; the caller sets the outcome's status, pass rate and results.
	 *
	 * @param ObjectEntity         $evalRun The persisted EvalRun.
	 * @param array<string, mixed> $run     The run context.
	 *
	 * @return RecordedEvalRun
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function recordedRun(ObjectEntity $evalRun, array $run): RecordedEvalRun {
		$recorded = new RecordedEvalRun(evalRun: $evalRun, startedAt: $run['startedAt']);
		$recorded->usage = $run['usage'];
		$recorded->skillsUsed = $run['skillsUsed'];
		$recorded->agentId = $run['agentId'];
		$recorded->organisation = $run['organisation'];

		return $recorded;

	}//end recordedRun()

	/**
	 * L5 evidence: ONLY for a paired run that completed (every case of ALL halves
	 * executed), in BOTH attribution modes. Failed and plain runs write nothing.
	 *
	 * @param array<string, mixed> $run The run context.
	 * @param array<string, mixed> $outcome The run's outcome.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function recordPairedEvidence(array $run, array $outcome): void {
		if (isset($outcome['paired']) === false || $outcome['status'] !== 'completed') {
			return;
		}

		$this->writeL5Evidence(
			skillResults: $outcome['paired']['skillResults'],
			l5Context: new L5EvidenceContext(
				datasetId: $run['datasetId'],
				attributionMode: $run['mode'],
				endedAt: $outcome['endedAt']
			)
		);
	}//end recordPairedEvidence()
}//end class
