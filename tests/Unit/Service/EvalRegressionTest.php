<?php

/**
 * Hermiq EvalRegression unit tests (agent-evals regression gate).
 *
 * Pins the regression verdict on its own: no previous run is not_applicable, a
 * drop above the threshold fails, a drop equal to it passes, a per-run threshold
 * override beats the app config, an infrastructure error marks the run failed,
 * and the paired fields carry the baseline half only in joint mode.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\EvalRegression;
use OCA\Hermiq\Service\EvalRunStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for EvalRegression.
 */
class EvalRegressionTest extends TestCase {

	/**
	 * App config mock.
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * Run store mock.
	 *
	 * @var EvalRunStore&MockObject
	 */
	private EvalRunStore&MockObject $store;

	/**
	 * Build the regression helper with a default 10-point threshold.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default): string => $default
		);
		$this->store = $this->createMock(EvalRunStore::class);
	}//end setUp()

	/**
	 * The helper under test.
	 *
	 * @return EvalRegression
	 */
	private function regression(): EvalRegression {
		return new EvalRegression(appConfig: $this->appConfig, store: $this->store);
	}//end regression()

	/**
	 * Seed the previous completed run's pass rate (null = none).
	 *
	 * @param float|null $passRate The previous pass rate.
	 *
	 * @return void
	 */
	private function previous(?float $passRate): void {
		if ($passRate === null) {
			$this->store->method('findPreviousCompletedRun')->willReturn(null);
			return;
		}

		$entity = new ObjectEntity();
		$entity->setObject(['passRate' => $passRate]);
		$this->store->method('findPreviousCompletedRun')->with('ds-1', 'agent-1')->willReturn($entity);
	}//end previous()

	/**
	 * A run description.
	 *
	 * @param int|null $override The per-run threshold override.
	 *
	 * @return array<string, mixed>
	 */
	private function evalRun(?int $override=null): array {
		return ['datasetId' => 'ds-1', 'agentId' => 'agent-1', 'thresholdOverride' => $override, 'mode' => 'joint'];
	}//end evalRun()

	/**
	 * One half's result.
	 *
	 * @param float $passRate      The half's pass rate.
	 * @param bool  $hadInfraError Whether the half hit an infrastructure error.
	 *
	 * @return array<string, mixed>
	 */
	private function half(float $passRate, bool $hadInfraError=false): array {
		return ['passRate' => $passRate, 'hadInfraError' => $hadInfraError, 'results' => [['case' => 'c1']]];
	}//end half()

	/**
	 * Without a previous completed run the gate is not applicable.
	 *
	 * @return void
	 * @spec openspec/specs/agent-evals/spec.md#scenario-first-run-for-a-datasetagent-has-no-comparison
	 */
	public function testFirstRunIsNotApplicable(): void {
		$this->previous(null);
		$outcome = $this->regression()->regressionOutcome(run: $this->evalRun(), half: $this->half(0.2));

		self::assertSame('not_applicable', $outcome['regressionGateResult']);
		self::assertNull($outcome['previousPassRate']);
		self::assertSame('completed', $outcome['status']);
		self::assertSame(10, $outcome['thresholdPercent']);
		self::assertSame([['case' => 'c1']], $outcome['results']);
	}//end testFirstRunIsNotApplicable()

	/**
	 * A drop above the threshold fails the gate.
	 *
	 * @return void
	 * @spec openspec/specs/agent-evals/spec.md#scenario-pass-rate-drop-beyond-threshold-fails-the-gate
	 */
	public function testDropAboveThresholdFails(): void {
		$this->previous(0.9);
		$outcome = $this->regression()->regressionOutcome(run: $this->evalRun(), half: $this->half(0.75));

		self::assertSame('failed', $outcome['regressionGateResult']);
		self::assertSame(0.9, $outcome['previousPassRate']);
	}//end testDropAboveThresholdFails()

	/**
	 * A drop exactly at the threshold still passes.
	 *
	 * @return void
	 */
	public function testDropAtThresholdPasses(): void {
		$this->previous(0.5);
		$outcome = $this->regression()->regressionOutcome(run: $this->evalRun(override: 25), half: $this->half(0.25));

		self::assertSame('passed', $outcome['regressionGateResult']);
	}//end testDropAtThresholdPasses()

	/**
	 * A per-run override beats the configured threshold.
	 *
	 * @return void
	 */
	public function testOverrideBeatsConfiguredThreshold(): void {
		$this->previous(0.9);
		$outcome = $this->regression()->regressionOutcome(run: $this->evalRun(override: 20), half: $this->half(0.75));

		self::assertSame('passed', $outcome['regressionGateResult']);
		self::assertSame(20, $outcome['thresholdPercent']);
	}//end testOverrideBeatsConfiguredThreshold()

	/**
	 * The configured app value is read when no override is given.
	 *
	 * @return void
	 */
	public function testConfiguredThresholdIsRead(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->with('hermiq', 'eval.regressionThresholdPercent', '10')->willReturn('3');
		$this->previous(0.9);
		$regression = new EvalRegression(appConfig: $appConfig, store: $this->store);

		$outcome = $regression->regressionOutcome(run: $this->evalRun(), half: $this->half(0.85));

		self::assertSame(3, $outcome['thresholdPercent']);
		self::assertSame('failed', $outcome['regressionGateResult']);
	}//end testConfiguredThresholdIsRead()

	/**
	 * An infrastructure error marks the run failed.
	 *
	 * @return void
	 */
	public function testInfraErrorMarksRunFailed(): void {
		$this->previous(null);
		$outcome = $this->regression()->regressionOutcome(run: $this->evalRun(), half: $this->half(1.0, true));

		self::assertSame('failed', $outcome['status']);
	}//end testInfraErrorMarksRunFailed()

	/**
	 * The run summary carries the run uuid and the verdict.
	 *
	 * @return void
	 */
	public function testRunSummary(): void {
		$run = new ObjectEntity();
		$run->setUuid('run-1');
		$summary = $this->regression()->runSummary(
			evalRun: $run,
			outcome: ['status' => 'completed', 'passRate' => 0.5, 'regressionGateResult' => 'passed', 'previousPassRate' => 0.6, 'results' => []]
		);

		self::assertSame(
			['evalRunId' => 'run-1', 'status' => 'completed', 'passRate' => 0.5, 'regressionGateResult' => 'passed', 'previousPassRate' => 0.6],
			$summary
		);
	}//end testRunSummary()

	/**
	 * Joint mode carries the baseline half; per-skill mode does not.
	 *
	 * @return void
	 */
	public function testPairedFieldsCarryBaselineOnlyInJointMode(): void {
		$halves = ['skillResults' => ['s'], 'baselineResults' => ['b'], 'baselinePassRate' => 0.4];

		$joint = $this->regression()->pairedFields(run: ['mode' => 'joint'], halves: $halves);
		self::assertSame(['b'], $joint['baselineResults']);
		self::assertSame(0.4, $joint['baselinePassRate']);
		self::assertTrue($joint['baselineMode']);

		$perSkill = $this->regression()->pairedFields(run: ['mode' => 'per-skill'], halves: $halves);
		self::assertArrayNotHasKey('baselineResults', $perSkill);
		self::assertSame('per-skill', $perSkill['attributionMode']);
		self::assertSame(['s'], $perSkill['skillResults']);
	}//end testPairedFieldsCarryBaselineOnlyInJointMode()
}//end class
