<?php

/**
 * EvalCaseRunner: how one half of an evaluation runs its cases through the agent,
 * scores them, and sums tokens, skills used, the pass rate and infrastructure errors.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-evaluation/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\EvalCaseRun;
use OCA\Hermiq\Service\EvalCaseRunner;
use OCA\Hermiq\Service\EvalScoringService;
use OCA\Hermiq\Service\Schedule\OwnerRunRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(EvalCaseRunner::class)]
#[UsesClass(EvalCaseRun::class)]
#[UsesClass(OwnerRunRequest::class)]
class EvalCaseRunnerTest extends TestCase {

	private EvalScoringService&MockObject $scoring;

	private ScheduleServiceInterface&MockObject $schedule;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->scoring  = $this->createMock(EvalScoringService::class);
		$this->schedule = $this->createMock(ScheduleServiceInterface::class);
		$this->logger   = $this->createMock(LoggerInterface::class);
	}//end setUp()

	private function runner(): EvalCaseRunner {
		return new EvalCaseRunner(
			scoringService: $this->scoring,
			scheduleService: $this->schedule,
			logger: $this->logger,
		);
	}//end runner()

	private function runFor(array $cases): EvalCaseRun {
		return $this->runner()->caseRunFor(
			run: ['cases' => $cases, 'owner' => 'sanne', 'agentId' => 'agent-1', 'organisation' => 'org-1']
		);
	}//end runFor()

	private function passed(): array {
		return ['passed' => true, 'errorMessage' => null, 'score' => 1.0, 'judgeRationale' => null];
	}//end passed()

	public function testCaseRunForCopiesTheRunAndDefaultsUsageAndSkills(): void {
		$run = $this->runner()->caseRunFor(
			run: ['cases' => [3 => ['prompt' => 'a'], 7 => ['prompt' => 'b']], 'owner' => 'sanne', 'agentId' => 'agent-1', 'organisation' => 'org-1']
		);

		$this->assertSame([['prompt' => 'a'], ['prompt' => 'b']], $run->cases);
		$this->assertSame('sanne', $run->owner);
		$this->assertSame('agent-1', $run->agentId);
		$this->assertSame('org-1', $run->organisation);
		$this->assertSame(['promptTokens' => 0, 'completionTokens' => 0], $run->usage);
		$this->assertSame([], $run->skillsUsed);
	}//end testCaseRunForCopiesTheRunAndDefaultsUsageAndSkills()

	public function testCaseRunForKeepsUsageAndSkillsAlreadyCounted(): void {
		$run = $this->runner()->caseRunFor(
			run: [
				'cases' => [], 'owner' => 'o', 'agentId' => 'a', 'organisation' => 'g',
				'usage' => ['promptTokens' => 5, 'completionTokens' => 6], 'skillsUsed' => ['s1'],
			]
		);

		$this->assertSame(['promptTokens' => 5, 'completionTokens' => 6], $run->usage);
		$this->assertSame(['s1'], $run->skillsUsed);
	}//end testCaseRunForKeepsUsageAndSkillsAlreadyCounted()

	public function testAHalfWithoutCasesHasAZeroPassRateAndNoInfraError(): void {
		$result = $this->runner()->runHalf(run: $this->runFor([]), skillSetOverride: null);

		$this->assertSame(['results' => [], 'passRate' => 0.0, 'hadInfraError' => false], $result);
	}//end testAHalfWithoutCasesHasAZeroPassRateAndNoInfraError()

	public function testACaseIsRunAsTheOwnerWithTheSkillOverrideAndScored(): void {
		$captured = null;
		$this->schedule->method('runAgentAsOwner')->willReturnCallback(
			function (OwnerRunRequest $request) use (&$captured): string {
				$captured = $request;
				return 'the answer';
			}
		);
		$this->schedule->method('getLastRunUsage')->willReturn([]);
		$this->schedule->method('getLastRunSkillsUsed')->willReturn([]);
		$this->scoring->expects($this->once())->method('score')
			->with(['prompt' => 'Hello', 'expectationType' => 'contains'], 'the answer', 'org-1')
			->willReturn($this->passed());

		$result = $this->runner()->runHalf(
			run: $this->runFor([['prompt' => 'Hello', 'expectationType' => 'contains']]),
			skillSetOverride: ['skill-x']
		);

		$this->assertSame('sanne', $captured->owner);
		$this->assertSame('agent-1', $captured->agentId);
		$this->assertSame('Hello', $captured->prompt);
		$this->assertSame('org-1', $captured->organisation);
		$this->assertSame(['skill-x'], $captured->skillSetOverride);
		$this->assertSame(1.0, $result['passRate']);
		$this->assertFalse($result['hadInfraError']);
		$this->assertSame(
			[
				'caseIndex' => 0,
				'prompt' => 'Hello',
				'expectationType' => 'contains',
				'actualOutput' => 'the answer',
				'passed' => true,
				'errorMessage' => null,
				'score' => 1.0,
				'judgeRationale' => null,
			],
			$result['results'][0]
		);
	}//end testACaseIsRunAsTheOwnerWithTheSkillOverrideAndScored()

	public function testTokensAreSummedAndSkillsDeduplicatedAcrossCases(): void {
		$this->schedule->method('runAgentAsOwner')->willReturn('out');
		$this->schedule->method('getLastRunUsage')->willReturnOnConsecutiveCalls(
			['promptTokens' => 10, 'completionTokens' => 4],
			['promptTokens' => 5]
		);
		$this->schedule->method('getLastRunSkillsUsed')->willReturnOnConsecutiveCalls(['a', 'b'], ['b', 'c']);
		$this->scoring->method('score')->willReturn($this->passed());
		$run = $this->runFor([['prompt' => 'one'], ['prompt' => 'two']]);

		$this->runner()->runHalf(run: $run, skillSetOverride: null);

		$this->assertSame(['promptTokens' => 15, 'completionTokens' => 4], $run->usage);
		$this->assertSame(['a', 'b', 'c'], $run->skillsUsed);
	}//end testTokensAreSummedAndSkillsDeduplicatedAcrossCases()

	public function testTheFailingCaseIsAnInfraErrorAndTheNextCaseStillRuns(): void {
		$this->schedule->method('runAgentAsOwner')->willReturnCallback(
			static function (OwnerRunRequest $request): string {
				if ($request->prompt === 'boom') {
					throw new RuntimeException('provider down');
				}

				return 'fine';
			}
		);
		$this->schedule->method('getLastRunUsage')->willReturn([]);
		$this->schedule->method('getLastRunSkillsUsed')->willReturn([]);
		$this->scoring->method('score')->willReturn($this->passed());
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('eval case 0 failed to execute: provider down'));

		$result = $this->runner()->runHalf(
			run: $this->runFor([['prompt' => 'boom'], ['prompt' => 'ok']]),
			skillSetOverride: null
		);

		$this->assertTrue($result['hadInfraError']);
		$this->assertSame(0.5, $result['passRate']);
		$this->assertFalse($result['results'][0]['passed']);
		$this->assertSame('Agent run failed: provider down', $result['results'][0]['errorMessage']);
		$this->assertSame('', $result['results'][0]['actualOutput']);
		$this->assertArrayNotHasKey('infraError', $result['results'][0]);
		$this->assertTrue($result['results'][1]['passed']);
	}//end testTheFailingCaseIsAnInfraErrorAndTheNextCaseStillRuns()

	public function testACounterfactualPairRunsBothInputsAndIsScoredAsAPair(): void {
		$this->schedule->method('runAgentAsOwner')->willReturnCallback(
			static fn (OwnerRunRequest $request): string => 'out:' . $request->prompt
		);
		$this->schedule->method('getLastRunUsage')->willReturn([]);
		$this->schedule->method('getLastRunSkillsUsed')->willReturn([]);
		$case = ['expectationType' => 'counterfactualPair', 'inputA' => 'she applies', 'inputB' => 'he applies'];
		$this->scoring->expects($this->once())->method('scorePair')
			->with($case, 'out:she applies', 'out:he applies', 'org-1')
			->willReturn($this->passed());
		$this->scoring->expects($this->never())->method('score');

		$result = $this->runner()->runHalf(run: $this->runFor([$case]), skillSetOverride: null);

		$row = $result['results'][0];
		$this->assertSame('she applies', $row['prompt']);
		$this->assertSame('he applies', $row['inputB']);
		$this->assertSame('out:she applies', $row['actualOutput']);
		$this->assertSame('out:he applies', $row['actualOutputB']);
		$this->assertTrue($row['passed']);
	}//end testACounterfactualPairRunsBothInputsAndIsScoredAsAPair()

	public function testAPairWhoseSecondRunFailsReportsAnEmptySecondOutput(): void {
		$calls = 0;
		$this->schedule->method('runAgentAsOwner')->willReturnCallback(
			function () use (&$calls): string {
				$calls++;
				if ($calls === 2) {
					throw new RuntimeException('timeout');
				}

				return 'first';
			}
		);
		$this->schedule->method('getLastRunUsage')->willReturn([]);
		$this->schedule->method('getLastRunSkillsUsed')->willReturn([]);
		$this->scoring->expects($this->never())->method('scorePair');
		$case = ['expectationType' => 'counterfactualPair', 'inputA' => 'a', 'inputB' => 'b'];

		$result = $this->runner()->runHalf(run: $this->runFor([$case]), skillSetOverride: null);

		$this->assertTrue($result['hadInfraError']);
		$this->assertSame('', $result['results'][0]['actualOutputB']);
		$this->assertSame('Agent run failed: timeout', $result['results'][0]['errorMessage']);
		$this->assertSame(0.0, $result['passRate']);
	}//end testAPairWhoseSecondRunFailsReportsAnEmptySecondOutput()

	public function testANonArrayCaseIsLeftOutOfTheResults(): void {
		$this->schedule->method('runAgentAsOwner')->willReturn('out');
		$this->schedule->method('getLastRunUsage')->willReturn([]);
		$this->schedule->method('getLastRunSkillsUsed')->willReturn([]);
		$this->scoring->method('score')->willReturn($this->passed());

		$result = $this->runner()->runHalf(run: $this->runFor(['junk', ['prompt' => 'real']]), skillSetOverride: null);

		$this->assertCount(1, $result['results']);
		$this->assertSame(1, $result['results'][0]['caseIndex']);
	}//end testANonArrayCaseIsLeftOutOfTheResults()
}//end class
