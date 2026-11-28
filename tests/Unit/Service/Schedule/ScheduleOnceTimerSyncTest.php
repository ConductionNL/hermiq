<?php

/**
 * Unit tests for ScheduleOnceTimerSync.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Service\Schedule\OnceTimerSubject;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimerSync;
use OCA\Hermiq\Service\ScheduleService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Arm, keep, re-arm and retire: the once schedule's clock has one owner.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleOnceTimerSyncTest extends TestCase {

	/**
	 * The pass clock.
	 *
	 * @var string
	 */
	private const NOW = '2030-03-01T12:00:00+00:00';

	/**
	 * The future runAt the tests arm for.
	 *
	 * @var string
	 */
	private const RUN_AT = '2030-03-05T09:00:00+00:00';

	/**
	 * Mock ScheduleService.
	 *
	 * @var ScheduleService&MockObject
	 */
	private ScheduleService $scheduleService;

	/**
	 * Mock timer adapter.
	 *
	 * @var ScheduleOnceTimer&MockObject
	 */
	private ScheduleOnceTimer $timers;

	/**
	 * Mock bridge (acting identity), handed to the pass.
	 *
	 * @var ScheduleFlowBridge&MockObject
	 */
	private ScheduleFlowBridge $bridge;

	/**
	 * Every marker write and timer call, in order.
	 *
	 * @var array<int, string>
	 */
	private array $calls = [];

	/**
	 * Wire the mocks: a timer surface, a live identity, a recorded order.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->calls = [];
		$this->scheduleService = $this->createMock(ScheduleService::class);
		$this->scheduleService->method('markEngineTimer')->willReturnCallback(
			function (ObjectEntity $schedule, string $timerId): void {
				$this->calls[] = 'mark:' . $timerId;
			}
		);
		$this->scheduleService->method('clearEngineTimer')->willReturnCallback(
			function (ObjectEntity $schedule): void {
				$this->calls[] = 'clear';
			}
		);
		$this->timers = $this->createMock(ScheduleOnceTimer::class);
		$this->timers->method('isAvailable')->willReturn(true);
		$this->timers->method('cancel')->willReturnCallback(
			function (string $scheduleUuid, string $reason): int {
				$this->calls[] = 'cancel:' . $scheduleUuid;
				return 1;
			}
		);
		$this->bridge = $this->createMock(ScheduleFlowBridge::class);
		$this->bridge->method('resolveRunAs')->willReturn('alice');
	}//end setUp()

	/**
	 * The sync under test.
	 *
	 * @return ScheduleOnceTimerSync
	 */
	private function sync(): ScheduleOnceTimerSync {
		return new ScheduleOnceTimerSync(
			scheduleService: $this->scheduleService,
			timers: $this->timers,
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end sync()

	/**
	 * A schedule object.
	 *
	 * @param array<string, mixed> $payload The schedule payload over a future, enabled once schedule.
	 * @param string $organisation The organisation.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(array $payload = [], string $organisation = 'org-1'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('sched-1');
		$entity->setOwner('alice');
		$entity->setOrganisation($organisation);
		$entity->setObject($payload + ['name' => 'Morning brief', 'kind' => 'once', 'runAt' => self::RUN_AT, 'enabled' => true, 'agentId' => 'agent-1']);

		return $entity;
	}//end schedule()

	/**
	 * Arming records the timer the adapter armed.
	 *
	 * @param string $timerId The uuid the arm returns.
	 *
	 * @return void
	 */
	private function armReturns(string $timerId): void {
		$this->timers->method('arm')->willReturnCallback(
			function (OnceTimerSubject $schedule, DateTimeImmutable $runAt, string $actor) use ($timerId): string {
				$this->calls[] = 'arm:' . $schedule->uuid . '@' . $runAt->format('c') . ' as ' . $actor . ' in ' . $schedule->organisation;
				return $timerId;
			}
		);
	}//end armReturns()

	/**
	 * Sync one schedule at the test clock.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string The outcome.
	 */
	private function syncOne(ObjectEntity $schedule): string {
		return $this->sync()->syncOne(schedule: $schedule, runAs: 'alice', now: new DateTimeImmutable(self::NOW));
	}//end syncOne()

	/**
	 * A future, enabled once schedule is armed at its runAt, as the identity
	 * its run acts as, and the timer recorded after the arm.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testAFutureOnceScheduleIsArmedAtItsRunAt(): void {
		$this->armReturns(timerId: 'timer-1');

		$this->assertSame('armed', $this->syncOne(schedule: $this->schedule()));
		$this->assertSame(['arm:sched-1@' . self::RUN_AT . ' as alice in org-1', 'mark:timer-1'], $this->calls);

	}//end testAFutureOnceScheduleIsArmedAtItsRunAt()

	/**
	 * Shapes that stay on the local dispatcher are never armed: a past runAt,
	 * another kind, a disabled schedule, no organisation, no identity and an
	 * open retry sequence.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testSchedulesTheEngineMustNotTimeStayLocal(): void {
		$this->timers->expects($this->never())->method('arm');
		$sync = $this->sync();
		$now = new DateTimeImmutable(self::NOW);

		$this->assertStringContainsString('runAt has passed', (string)$sync->armReason(runAs: 'alice', schedule: $this->schedule(['runAt' => '2030-03-01T11:59:00+00:00']), now: $now));
		$this->assertSame('not a once schedule', $sync->armReason(runAs: 'alice', schedule: $this->schedule(['kind' => 'cron', 'cronExpr' => '0 8 * * *']), now: $now));
		$this->assertSame('the schedule is disabled', $sync->armReason(runAs: 'alice', schedule: $this->schedule(['enabled' => false]), now: $now));
		$this->assertSame('the schedule has no organisation', $sync->armReason(runAs: 'alice', schedule: $this->schedule([], organisation: ''), now: $now));
		$this->assertSame('runAt is not a moment', $sync->armReason(runAs: 'alice', schedule: $this->schedule(['runAt' => 'tomorrow-ish']), now: $now));
		$this->assertStringContainsString('retry', (string)$sync->armReason(runAs: 'alice', schedule: $this->schedule(['retryState' => ['attempt' => 1, 'nextAttemptAt' => self::RUN_AT]]), now: $now));
		$this->assertSame('skipped', $this->syncOne(schedule: $this->schedule(['enabled' => false])));

		$this->assertSame('no live acting identity resolves', $sync->armReason(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame('skipped', $sync->syncOne(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame([], $this->calls);

	}//end testSchedulesTheEngineMustNotTimeStayLocal()

	/**
	 * A schedule whose armed timer fires at its runAt is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testAnInStepTimerIsKept(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable(self::RUN_AT));
		$this->timers->expects($this->never())->method('arm');

		$this->assertSame('kept', $this->syncOne(schedule: $this->schedule(['engineTimerId' => 'timer-1'])));
		$this->assertSame([], $this->calls);

	}//end testAnInStepTimerIsKept()

	/**
	 * A moved runAt takes the clock back (marker first, timer second) and arms
	 * a new timer at the new moment.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testAMovedRunAtReArms(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2030-03-04T09:00:00+00:00'));
		$this->armReturns(timerId: 'timer-2');

		$this->assertSame('rearmed', $this->syncOne(schedule: $this->schedule(['engineTimerId' => 'timer-1'])));
		$this->assertSame(['clear', 'cancel:sched-1', 'arm:sched-1@' . self::RUN_AT . ' as alice in org-1', 'mark:timer-2'], $this->calls);

	}//end testAMovedRunAtReArms()

	/**
	 * A disabled schedule, and one edited to another kind, are taken back:
	 * the marker is cleared BEFORE the timer is cancelled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testADisabledOrEditedScheduleIsTakenBackMarkerFirst(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable(self::RUN_AT));
		$this->timers->expects($this->never())->method('arm');

		$this->assertSame('retired', $this->syncOne(schedule: $this->schedule(['engineTimerId' => 'timer-1', 'enabled' => false])));
		$this->assertSame('retired', $this->syncOne(schedule: $this->schedule(['engineTimerId' => 'timer-1', 'kind' => 'interval', 'intervalMinutes' => 15])));
		$this->assertSame(['clear', 'cancel:sched-1', 'clear', 'cancel:sched-1'], $this->calls);

	}//end testADisabledOrEditedScheduleIsTakenBackMarkerFirst()

	/**
	 * A timer that is no longer armed (fired without consuming the schedule,
	 * or cancelled in OpenRegister) hands the clock back to the local tick.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testATimerNoLongerArmedHandsTheClockBack(): void {
		$this->timers->method('armedFireAt')->willReturn(null);
		$this->timers->expects($this->never())->method('arm');

		$this->assertSame('retired', $this->syncOne(schedule: $this->schedule(['engineTimerId' => 'timer-1'])));
		$this->assertSame(['clear', 'cancel:sched-1'], $this->calls);

	}//end testATimerNoLongerArmedHandsTheClockBack()

	/**
	 * An armed timer the engine has not fired within an hour of runAt (no timer
	 * worker runs) hands the occurrence back; within the hour it is trusted.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testAnUnfiredTimerIsTrustedForAnHourAfterRunAt(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2030-03-01T10:30:00+00:00'));
		$sync = $this->sync();

		$late = $this->schedule(['engineTimerId' => 'timer-1', 'runAt' => '2030-03-01T10:30:00+00:00']);
		$this->assertSame('retired', $sync->syncOne(schedule: $late, runAs: 'alice', now: new DateTimeImmutable(self::NOW)));

		$recent = $this->schedule(['engineTimerId' => 'timer-1', 'runAt' => '2030-03-01T10:30:00+00:00']);
		$this->assertSame('kept', $sync->syncOne(schedule: $recent, runAs: 'alice', now: new DateTimeImmutable('2030-03-01T11:00:00+00:00')));
		$this->assertSame(['clear', 'cancel:sched-1'], $this->calls);

	}//end testAnUnfiredTimerIsTrustedForAnHourAfterRunAt()

	/**
	 * The pass: nothing without the timer surface; otherwise every schedule
	 * is counted, and one failing arm is counted without stopping the rest.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testThePassCountsAndIsolatesEachSchedule(): void {
		$failing = $this->schedule();
		$cron = $this->schedule(['kind' => 'cron', 'cronExpr' => '0 8 * * *']);
		$this->timers->method('arm')->willThrowException(new RuntimeException('calendar bends hours'));

		$stats = $this->sync()->syncSchedules(schedules: [$failing, $cron, 'not-an-object'], identities: $this->bridge, now: new DateTimeImmutable(self::NOW));

		$this->assertSame(['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 1, 'failed' => 1], $stats);
		$this->assertSame([], $this->calls, 'A refused arm leaves the schedule unmarked, on the local tick.');

		$unavailable = $this->createMock(ScheduleOnceTimer::class);
		$unavailable->method('isAvailable')->willReturn(false);
		$unavailable->expects($this->never())->method('arm');
		$this->timers = $unavailable;
		$this->assertSame(0, array_sum($this->sync()->syncSchedules(schedules: [$this->schedule()], identities: $this->bridge)));

	}//end testThePassCountsAndIsolatesEachSchedule()

	/**
	 * The pass arms as the identity the bridge resolves, and leaves a schedule
	 * whose identity resolves to nobody on the local tick.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testThePassArmsAsTheIdentityTheBridgeResolves(): void {
		$this->armReturns(timerId: 'timer-1');
		$bridge = $this->createMock(ScheduleFlowBridge::class);
		$bridge->method('resolveRunAs')->willReturnOnConsecutiveCalls('bob', null);

		$stats = $this->sync()->syncSchedules(schedules: [$this->schedule(), $this->schedule()], identities: $bridge, now: new DateTimeImmutable(self::NOW));

		$this->assertSame(1, $stats['armed']);
		$this->assertSame(1, $stats['skipped']);
		$this->assertSame(['arm:sched-1@' . self::RUN_AT . ' as bob in org-1', 'mark:timer-1'], $this->calls);

	}//end testThePassArmsAsTheIdentityTheBridgeResolves()
}//end class
