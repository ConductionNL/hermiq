<?php

/**
 * Tests the dispatch tick's arming pass and its failure isolation.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\ScheduleTask;
use OCA\Hermiq\Service\GoalService;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimerSync;
use OCA\Hermiq\Service\ScheduleService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The tick arms first and never lets the bridge block the dispatch.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */
class ScheduleTaskTest extends TestCase {

	/**
	 * The tick syncs the engine delegation BEFORE dispatching, so a schedule
	 * created since the last tick delegates within one poll interval.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function testArmsBeforeDispatching(): void {
		$order = [];

		$bridge = $this->createMock(ScheduleFlowBridge::class);
		$bridge->expects($this->once())->method('syncAll')->willReturnCallback(
			function () use (&$order): array {
				$order[] = 'sync';
				return ['mirrored' => 0, 'refreshed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];
			}
		);

		$scheduleService = $this->createMock(ScheduleService::class);
		$scheduleService->expects($this->once())->method('run')->willReturnCallback(
			function () use (&$order): void {
				$order[] = 'dispatch';
			}
		);

		$task = new ScheduleTask(
			time: $this->createMock(ITimeFactory::class),
			scheduleService: $scheduleService,
			flowBridge: $bridge,
			onceTimers: $this->createMock(ScheduleOnceTimerSync::class),
			goals: $this->createMock(GoalService::class),
			logger: $this->createMock(LoggerInterface::class),
		);
		$task->run(argument: null);

		$this->assertSame(['sync', 'dispatch'], $order);

	}//end testArmsBeforeDispatching()

	/**
	 * A bridge failure is isolated: the tick still dispatches locally, so an
	 * engine-side outage never silences every schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function testBridgeFailureNeverBlocksTheTick(): void {
		$bridge = $this->createMock(ScheduleFlowBridge::class);
		$bridge->method('syncAll')->willThrowException(new RuntimeException('flow store down'));

		$scheduleService = $this->createMock(ScheduleService::class);
		$scheduleService->expects($this->once())->method('run');

		$task = new ScheduleTask(
			time: $this->createMock(ITimeFactory::class),
			scheduleService: $scheduleService,
			flowBridge: $bridge,
			onceTimers: $this->createMock(ScheduleOnceTimerSync::class),
			goals: $this->createMock(GoalService::class),
			logger: $this->createMock(LoggerInterface::class),
		);
		$task->run(argument: null);

	}//end testBridgeFailureNeverBlocksTheTick()

	/**
	 * The tick takes the due goals' turns after the schedules, and a goal
	 * failure never breaks the tick (agents-standing-goal).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agents-standing-goal/specs/agent-schedule/spec.md#requirement-goal-turns-continue-the-same-session-through-the-scheduled-run-gates-req-aggoal-002
	 */
	public function testTheTickTakesGoalTurnsAfterTheSchedules(): void {
		$order = [];
		$scheduleService = $this->createMock(ScheduleService::class);
		$scheduleService->method('run')->willReturnCallback(
			function () use (&$order): void {
				$order[] = 'dispatch';
			}
		);
		$goals = $this->createMock(GoalService::class);
		$goals->expects($this->once())->method('run')->willReturnCallback(
			function () use (&$order): int {
				$order[] = 'goals';
				throw new RuntimeException('goal store down');
			}
		);

		$task = new ScheduleTask(
			time: $this->createMock(ITimeFactory::class),
			scheduleService: $scheduleService,
			flowBridge: $this->createMock(ScheduleFlowBridge::class),
			onceTimers: $this->createMock(ScheduleOnceTimerSync::class),
			goals: $goals,
			logger: $this->createMock(LoggerInterface::class),
		);
		$task->run(argument: null);

		$this->assertSame(['dispatch', 'goals'], $order);

	}//end testTheTickTakesGoalTurnsAfterTheSchedules()

	/**
	 * The tick arms once schedules on OpenRegister's one-shot timer after the
	 * mirror flows and before dispatching, and a timer-sync failure never
	 * blocks the tick (schedules-onto-engine-triggers 2.1).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testTheTickArmsOnceTimersBeforeDispatching(): void {
		$order = [];
		$bridge = $this->createMock(ScheduleFlowBridge::class);
		$bridge->method('syncAll')->willReturnCallback(
			function () use (&$order): array {
				$order[] = 'mirrors';
				return [];
			}
		);
		$onceTimers = $this->createMock(ScheduleOnceTimerSync::class);
		$onceTimers->expects($this->once())->method('syncAll')->willReturnCallback(
			function () use (&$order): array {
				$order[] = 'timers';
				throw new RuntimeException('timer store down');
			}
		);
		$scheduleService = $this->createMock(ScheduleService::class);
		$scheduleService->expects($this->once())->method('run')->willReturnCallback(
			function () use (&$order): void {
				$order[] = 'dispatch';
			}
		);

		$task = new ScheduleTask(
			time: $this->createMock(ITimeFactory::class),
			scheduleService: $scheduleService,
			flowBridge: $bridge,
			onceTimers: $onceTimers,
			goals: $this->createMock(GoalService::class),
			logger: $this->createMock(LoggerInterface::class),
		);
		$task->run(argument: null);

		$this->assertSame(['mirrors', 'timers', 'dispatch'], $order);

	}//end testTheTickArmsOnceTimersBeforeDispatching()
	/**
	 * The dispatcher never starts a tick while the previous one still runs, so a
	 * schedule whose run is still going is not started a second time: parallel
	 * runs are off, on a five-minute, time-sensitive tick (spec-coverage-built-rows).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-a-schedule-does-not-start-a-new-run-while-its-last-run-is-still-going-req-spcov-014
	 */
	public function testATickNeverStartsWhileTheLastOneRuns(): void {
		$task = new ScheduleTask(
			time: $this->createMock(ITimeFactory::class),
			scheduleService: $this->createMock(ScheduleService::class),
			flowBridge: $this->createMock(ScheduleFlowBridge::class),
			onceTimers: $this->createMock(ScheduleOnceTimerSync::class),
			goals: $this->createMock(GoalService::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$this->assertFalse($task->getAllowParallelRuns());
		$this->assertSame(300, $task->getInterval());
		$this->assertTrue($task->isTimeSensitive());

	}//end testATickNeverStartsWhileTheLastOneRuns()
}//end class
