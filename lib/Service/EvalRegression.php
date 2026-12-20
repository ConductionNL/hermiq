<?php

/**
 * Hermiq: Decides whether an evaluation run regressed against the previous one.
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

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;

/**
 * Decides whether an evaluation run regressed against the previous one.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalRegression {

	/**
	 * Default regression-gate threshold (percentage points) when unset.
	 *
	 * @var int
	 */
	private const DEFAULT_REGRESSION_THRESHOLD = 10;

	/**
	 * Baseline attribution mode: ONE without-half detaching all linked skills
	 * together — joint delta, ~2× cost (the default, also when unset).
	 *
	 * @var string
	 */
	private const MODE_JOINT = 'joint';

	/**
	 * IAppConfig key (app `hermiq`) for the instance-wide regression-gate threshold
	 * (percentage points of pass-rate drop). A per-trigger request may override it.
	 *
	 * @var string
	 */
	private const REGRESSION_THRESHOLD_KEY = 'eval.regressionThresholdPercent';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig Injected.
	 * @param EvalRunStore $store Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly EvalRunStore $store,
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
	public function previousPassRate(array $run): ?float {
		$previous = $this->store->findPreviousCompletedRun(datasetId: $run['datasetId'], agentId: $run['agentId']);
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

		return (($previousPassRate - $passRate) * 100.0);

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

	/**
	 * What `run()` returns for a recorded run.
	 *
	 * @param ObjectEntity         $evalRun The persisted EvalRun.
	 * @param array<string, mixed> $outcome The run's outcome.
	 *
	 * @return array{evalRunId:string,status:string,passRate:float,regressionGateResult:string,previousPassRate:?float}
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function runSummary(ObjectEntity $evalRun, array $outcome): array {
		return [
			'evalRunId' => (string)$evalRun->getUuid(),
			'status' => $outcome['status'],
			'passRate' => $outcome['passRate'],
			'regressionGateResult' => $outcome['regressionGateResult'],
			'previousPassRate' => $outcome['previousPassRate'],
		];

	}//end runSummary()

	/**
	 * The paired-mode fields the EvalRun carries: the attribution mode, the
	 * per-skill results and, in joint mode, the without-half's results.
	 *
	 * @param array<string, mixed> $run The paired-run context.
	 * @param array<string, mixed> $halves The executed halves (see runPairedHalves()).
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function pairedFields(array $run, array $halves): array {
		$paired = [
			'baselineMode' => true,
			'attributionMode' => $run['mode'],
			'skillResults' => $halves['skillResults'],
		];
		if ($run['mode'] === self::MODE_JOINT) {
			$paired['baselineResults'] = $halves['baselineResults'];
			$paired['baselinePassRate'] = $halves['baselinePassRate'];
		}

		return $paired;
	}//end pairedFields()
}//end class
