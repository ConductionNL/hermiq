<?php

/**
 * Hermiq EvalRegressionCheck.
 *
 * Compares an eval run with the dataset's previous completed run.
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

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Regression verdict of an eval run.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
final class EvalRegressionCheck {

	/**
	 * OpenRegister register slug that holds Hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for EvalRun objects.
	 *
	 * @var string
	 */
	private const EVALRUN_SCHEMA = 'evalrun';

	/**
	 * IAppConfig key (app `hermiq`) for the instance-wide regression-gate threshold
	 * (percentage points of pass-rate drop). A per-trigger request may override it.
	 *
	 * @var string
	 */
	private const REGRESSION_THRESHOLD_KEY = 'eval.regressionThresholdPercent';

	/**
	 * Default regression-gate threshold (percentage points) when unset.
	 *
	 * @var int
	 */
	private const DEFAULT_REGRESSION_THRESHOLD = 10;

	/**
	 * Constructor.
	 *
	 * @param ObjectService   $objectService OpenRegister object read.
	 * @param IAppConfig      $appConfig     The regression threshold setting.
	 * @param LoggerInterface $logger        Diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The run's regression-gate verdict on the half's pass rate, its status and its
	 * end time, alongside the half's results.
	 *
	 * The gate compares like-for-like against the previous completed run (paired
	 * or not), through the existing machinery.
	 *
	 * @param array<string, mixed> $run  The run context.
	 * @param array<string, mixed> $half The half the verdict is on (results, passRate, hadInfraError).
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function regressionOutcome(array $run, array $half): array {
		$verdict = $this->regressionVerdict(run: $run, passRate: $half['passRate']);

		return [
			'status' => $this->runStatus(hadInfraError: $half['hadInfraError']),
			'endedAt' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
			'results' => $half['results'],
			'passRate' => $half['passRate'],
		] + $verdict;

	}//end regressionOutcome()

	/**
	 * The regression gate's verdict on a pass rate, with the threshold it applied.
	 *
	 * @param array<string, mixed> $run      The run context.
	 * @param float                $passRate The pass rate the gate judges.
	 *
	 * @return array{regressionGateResult:string,previousPassRate:?float,thresholdPercent:int}
	 */
	private function regressionVerdict(array $run, float $passRate): array {
		$thresholdPercent = $this->regressionThreshold(override: $run['thresholdOverride']);
		$previousPassRate = $this->previousPassRate(run: $run);
		$dropPercentPoints = $this->dropPercentPoints(previousPassRate: $previousPassRate, passRate: $passRate);

		return [
			'regressionGateResult' => $this->regressionGateResult(dropPercentPoints: $dropPercentPoints, thresholdPercent: $thresholdPercent),
			'previousPassRate' => $previousPassRate,
			'thresholdPercent' => $thresholdPercent,
		];

	}//end regressionVerdict()

	/**
	 * The regression threshold: the per-trigger override, else the app setting.
	 *
	 * @param int|null $override Per-trigger threshold override.
	 *
	 * @return int
	 */
	private function regressionThreshold(?int $override): int {
		if ($override !== null) {
			return $override;
		}

		return (int)$this->appConfig->getValueString(
			AppIdentity::APP_ID,
			self::REGRESSION_THRESHOLD_KEY,
			(string)self::DEFAULT_REGRESSION_THRESHOLD
		);
	}//end regressionThreshold()

	/**
	 * The pass rate of the immediately preceding completed EvalRun for the same
	 * dataset+agent, or null when there is none.
	 *
	 * @param array<string, mixed> $run The run context (datasetId, agentId).
	 *
	 * @return float|null
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-regression-gate-compares-aggregate-pass-rate-against-the-previous-run
	 */
	private function previousPassRate(array $run): ?float {
		$previous = $this->findPreviousCompletedRun(datasetId: $run['datasetId'], agentId: $run['agentId']);
		if ($previous === null) {
			return null;
		}

		return (float)($previous->getObject()['passRate'] ?? 0.0);

	}//end previousPassRate()

	/**
	 * The pass-rate drop against the previous run, in percentage points (null
	 * without a previous run).
	 *
	 * @param float|null $previousPassRate The previous run's pass rate.
	 * @param float      $passRate         This run's aggregate pass rate.
	 *
	 * @return float|null
	 */
	private function dropPercentPoints(?float $previousPassRate, float $passRate): ?float {
		if ($previousPassRate === null) {
			return null;
		}

		return (($previousPassRate - $passRate) * 100);

	}//end dropPercentPoints()

	/**
	 * The regression gate's result: not applicable without a previous run, failed
	 * when the drop exceeds the threshold, passed otherwise.
	 *
	 * @param float|null $dropPercentPoints The pass-rate drop in percentage points.
	 * @param int        $thresholdPercent  The effective regression threshold.
	 *
	 * @return string not_applicable|failed|passed
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-regression-gate-compares-aggregate-pass-rate-against-the-previous-run
	 */
	private function regressionGateResult(?float $dropPercentPoints, int $thresholdPercent): string {
		if ($dropPercentPoints === null) {
			return 'not_applicable';
		}

		if ($dropPercentPoints > $thresholdPercent) {
			return 'failed';
		}

		return 'passed';

	}//end regressionGateResult()

	/**
	 * Load the most recent completed EvalRun for the same dataset+agent, system-wide
	 * (fails open to null on a read error — a regression-gate comparison is never
	 * worth breaking the run over).
	 *
	 * @param string $datasetId The dataset UUID.
	 * @param string $agentId The agent UUID.
	 *
	 * @return ObjectEntity|null The most recent completed run, or null when none exists.
	 */
	private function findPreviousCompletedRun(string $datasetId, string $agentId): ?ObjectEntity {
		$matching = array_values(
			array_filter(
				$this->loadEvalRuns(),
				fn (mixed $object): bool => $this->isCompletedRunOf(object: $object, wanted: ['datasetId' => $datasetId, 'agentId' => $agentId])
			)
		);
		if ($matching === []) {
			return null;
		}

		usort($matching, self::newerFirst(...));

		return $matching[0];
	}//end findPreviousCompletedRun()

	/**
	 * Every EvalRun, system-wide; an empty list (logged) on a read error.
	 *
	 * @return array<int, mixed> The runs.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private function loadEvalRuns(): array {
		try {
			return $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::EVALRUN_SCHEMA)
				->findAll(config: ['limit' => 1000], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq could not load prior eval runs for the regression gate: ' . $e->getMessage(),
				['exception' => $e]
			);
			return [];
		}
	}//end loadEvalRuns()

	/**
	 * Whether an object is a completed EvalRun of this dataset and agent.
	 *
	 * @param mixed                                     $object The object.
	 * @param array{datasetId: string, agentId: string} $wanted The dataset and agent UUIDs.
	 *
	 * @return bool True when it is.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private function isCompletedRunOf(mixed $object, array $wanted): bool {
		if (($object instanceof ObjectEntity) === false) {
			return false;
		}

		$data = $object->getObject();

		return (string)($data['datasetId'] ?? '') === $wanted['datasetId']
			&& (string)($data['agentId'] ?? '') === $wanted['agentId']
			&& (string)($data['status'] ?? '') === 'completed';
	}//end isCompletedRunOf()

	/**
	 * Order two runs newest first by creation date (a missing date sorts last).
	 *
	 * @param ObjectEntity $left  One run.
	 * @param ObjectEntity $right The other.
	 *
	 * @return int The comparison.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private static function newerFirst(ObjectEntity $left, ObjectEntity $right): int {
		$leftCreated = ($left->getCreated() ?? new DateTime('@0'));
		$rightCreated = ($right->getCreated() ?? new DateTime('@0'));

		return ($rightCreated <=> $leftCreated);
	}//end newerFirst()

	/**
	 * A run that hit an infrastructure error failed; otherwise it completed.
	 *
	 * @param bool $hadInfraError Whether any case hit an infrastructure error.
	 *
	 * @return string completed|failed
	 */
	private function runStatus(bool $hadInfraError): string {
		if ($hadInfraError === true) {
			return 'failed';
		}

		return 'completed';

	}//end runStatus()
}//end class
