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
use OCA\Hermiq\Service\Schedule\ScheduleCadenceMapper;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimerSync;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IConfig;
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
	 * Mock schedule service.
	 *
	 * @var ScheduleServiceInterface&MockObject
	 */
	private ScheduleServiceInterface $scheduleService;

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
		$this->scheduleService = $this->createMock(originalClassName: ScheduleServiceInterface::class);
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
		$this->timers = $this->createMock(originalClassName: ScheduleOnceTimer::class);
		$this->timers->method('isAvailable')->willReturn(true);
		$this->timers->method('cancel')->willReturnCallback(
			function (string $scheduleUuid, string $reason): int {
				$this->calls[] = 'cancel:' . $scheduleUuid;
				return 1;
			}
		);
		$this->bridge = $this->createMock(originalClassName: ScheduleFlowBridge::class);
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
			cadence: new ScheduleCadenceMapper(config: $this->createMock(originalClassName: IConfig::class)),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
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

		$this->assertSame(expected: 'armed', actual: $this->syncOne(schedule: $this->schedule()));
		$this->assertSame(expected: ['arm:sched-1@' . self::RUN_AT . ' as alice in org-1', 'mark:timer-1'], actual: $this->calls);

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

		$cases = [
			'runAt has passed; the local dispatcher fires it on its next tick' => $this->schedule(payload: ['runAt' => '2030-03-01T11:59:00+00:00']),
			'neither a once schedule nor an interval without a cron form' => $this->schedule(payload: ['kind' => 'cron', 'cronExpr' => '0 8 * * *']),
			'the schedule is disabled' => $this->schedule(payload: ['enabled' => false]),
			'the schedule has no organisation' => $this->schedule(payload: [], organisation: ''),
			'runAt is not a moment' => $this->schedule(payload: ['runAt' => 'tomorrow-ish']),
			'an open retry sequence stays on the local dispatcher' => $this->schedule(
				payload: ['retryState' => ['attempt' => 1, 'nextAttemptAt' => self::RUN_AT]]
			),
		];
		foreach ($cases as $reason => $schedule) {
			$this->assertSame(expected: $reason, actual: $sync->armReason(schedule: $schedule, runAs: 'alice', now: $now));
		}

		$this->assertSame(expected: 'skipped', actual: $this->syncOne(schedule: $this->schedule(payload: ['enabled' => false])));

		$this->assertSame(expected: 'no live acting identity resolves', actual: $sync->armReason(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame(expected: 'skipped', actual: $sync->syncOne(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame(expected: [], actual: $this->calls);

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

		$this->assertSame(expected: 'kept', actual: $this->syncOne(schedule: $this->schedule(payload: ['engineTimerId' => 'timer-1'])));
		$this->assertSame(expected: [], actual: $this->calls);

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

		$this->assertSame(expected: 'rearmed', actual: $this->syncOne(schedule: $this->schedule(payload: ['engineTimerId' => 'timer-1'])));
		$expected = ['clear', 'cancel:sched-1', 'arm:sched-1@' . self::RUN_AT . ' as alice in org-1', 'mark:timer-2'];
		$this->assertSame(expected: $expected, actual: $this->calls);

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

		$disabled = $this->schedule(payload: ['engineTimerId' => 'timer-1', 'enabled' => false]);
		$edited = $this->schedule(payload: ['engineTimerId' => 'timer-1', 'kind' => 'interval', 'intervalMinutes' => 15]);
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $disabled));
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $edited));
		$this->assertSame(expected: ['clear', 'cancel:sched-1', 'clear', 'cancel:sched-1'], actual: $this->calls);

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

		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $this->schedule(payload: ['engineTimerId' => 'timer-1'])));
		$this->assertSame(expected: ['clear', 'cancel:sched-1'], actual: $this->calls);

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

		$late = $this->schedule(payload: ['engineTimerId' => 'timer-1', 'runAt' => '2030-03-01T10:30:00+00:00']);
		$this->assertSame(expected: 'retired', actual: $sync->syncOne(schedule: $late, runAs: 'alice', now: new DateTimeImmutable(self::NOW)));

		$recent = $this->schedule(payload: ['engineTimerId' => 'timer-1', 'runAt' => '2030-03-01T10:30:00+00:00']);
		$withinTheHour = new DateTimeImmutable('2030-03-01T11:00:00+00:00');
		$this->assertSame(expected: 'kept', actual: $sync->syncOne(schedule: $recent, runAs: 'alice', now: $withinTheHour));
		$this->assertSame(expected: ['clear', 'cancel:sched-1'], actual: $this->calls);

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
		$cron = $this->schedule(payload: ['kind' => 'cron', 'cronExpr' => '0 8 * * *']);
		$this->timers->method('arm')->willThrowException(new RuntimeException('calendar bends hours'));

		$now = new DateTimeImmutable(self::NOW);
		$stats = $this->sync()->syncSchedules(schedules: [$failing, $cron, 'not-an-object'], identities: $this->bridge, now: $now);

		$this->assertSame(expected: ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 1, 'failed' => 1], actual: $stats);
		$this->assertSame(expected: [], actual: $this->calls, message: 'A refused arm leaves the schedule unmarked, on the local tick.');

		$unavailable = $this->createMock(originalClassName: ScheduleOnceTimer::class);
		$unavailable->method('isAvailable')->willReturn(false);
		$unavailable->expects($this->never())->method('arm');
		$this->timers = $unavailable;
		$stats = $this->sync()->syncSchedules(schedules: [$this->schedule()], identities: $this->bridge, now: new DateTimeImmutable(self::NOW));
		$this->assertSame(expected: 0, actual: array_sum($stats));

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
		$bridge = $this->createMock(originalClassName: ScheduleFlowBridge::class);
		$bridge->method('resolveRunAs')->willReturnOnConsecutiveCalls('bob', null);

		$now = new DateTimeImmutable(self::NOW);
		$stats = $this->sync()->syncSchedules(schedules: [$this->schedule(), $this->schedule()], identities: $bridge, now: $now);

		$this->assertSame(expected: 1, actual: $stats['armed']);
		$this->assertSame(expected: 1, actual: $stats['skipped']);
		$this->assertSame(expected: ['arm:sched-1@' . self::RUN_AT . ' as bob in org-1', 'mark:timer-1'], actual: $this->calls);

	}//end testThePassArmsAsTheIdentityTheBridgeResolves()

	/**
	 * A 90-minute interval schedule (no cron form).
	 *
	 * @param array<string, mixed> $payload Overrides.
	 *
	 * @return ObjectEntity
	 */
	private function interval(array $payload = []): ObjectEntity {
		return $this->schedule(payload: $payload + ['kind' => 'interval', 'intervalMinutes' => 90, 'nextRun' => self::RUN_AT, 'runAt' => '']);
	}//end interval()

	/**
	 * An interval no cron expresses is armed at its nextRun; an expressible
	 * one is the mirror flow's and never gets a timer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function testAnInexpressibleIntervalIsArmedAtItsNextRun(): void {
		$this->armReturns(timerId: 'timer-1');

		$this->assertSame(expected: 'armed', actual: $this->syncOne(schedule: $this->interval()));
		$this->assertSame(expected: ['arm:sched-1@' . self::RUN_AT . ' as alice in org-1', 'mark:timer-1'], actual: $this->calls);

		$sync = $this->sync();
		$now = new DateTimeImmutable(self::NOW);
		$this->assertSame(
			expected: 'neither a once schedule nor an interval without a cron form',
			actual: $sync->armReason(schedule: $this->interval(payload: ['intervalMinutes' => 15]), runAs: 'alice', now: $now)
		);
		$this->assertSame(
			expected: 'nextRun is not a moment',
			actual: $sync->armReason(schedule: $this->interval(payload: ['nextRun' => '']), runAs: 'alice', now: $now)
		);
		$this->assertSame(
			expected: 'nextRun has passed; the local dispatcher fires it on its next tick',
			actual: $sync->armReason(schedule: $this->interval(payload: ['nextRun' => '2030-03-01T11:00:00+00:00']), runAs: 'alice', now: $now)
		);

	}//end testAnInexpressibleIntervalIsArmedAtItsNextRun()

	/**
	 * The pass never resolves an identity for, nor arms, an expressible
	 * interval without a timer: that schedule is the mirror flow's.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function testThePassSkipsAnExpressibleInterval(): void {
		$this->timers->expects($this->never())->method('arm');
		$bridge = $this->createMock(originalClassName: ScheduleFlowBridge::class);
		$bridge->expects($this->never())->method('resolveRunAs');

		$expressible = $this->interval(payload: ['intervalMinutes' => 30]);
		$stats = $this->sync()->syncSchedules(schedules: [$expressible], identities: $bridge, now: new DateTimeImmutable(self::NOW));

		$this->assertSame(expected: 1, actual: $stats['skipped']);

	}//end testThePassSkipsAnExpressibleInterval()

	/**
	 * The chain: once a link fired and the run moved nextRun on, the next
	 * pass takes the fired link back (marker first) and arms the next one at
	 * the new nextRun.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function testAFiredLinkIsFollowedByTheNextOne(): void {
		$this->timers->method('armedFireAt')->willReturn(null);
		$this->armReturns(timerId: 'timer-2');
		$next = '2030-03-05T10:30:00+00:00';

		$fired = $this->interval(payload: ['engineTimerId' => 'timer-1', 'nextRun' => $next]);
		$this->assertSame(expected: 'rearmed', actual: $this->syncOne(schedule: $fired));
		$this->assertSame(expected: ['clear', 'cancel:sched-1', 'arm:sched-1@' . $next . ' as alice in org-1', 'mark:timer-2'], actual: $this->calls);

	}//end testAFiredLinkIsFollowedByTheNextOne()

	/**
	 * A fired link whose run did not move nextRun into the future (it ran
	 * nothing), or an interval with an open retry, hands the clock back to
	 * the local tick instead of arming a link in the past.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function testAFiredLinkThatDidNotMoveHandsTheClockBack(): void {
		$this->timers->method('armedFireAt')->willReturn(null);
		$this->timers->expects($this->never())->method('arm');

		$stale = $this->interval(payload: ['engineTimerId' => 'timer-1', 'nextRun' => '2030-03-01T10:30:00+00:00']);
		$retrying = $this->interval(payload: ['engineTimerId' => 'timer-1', 'retryState' => ['attempt' => 1, 'nextAttemptAt' => self::RUN_AT]]);
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $stale));
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $retrying));
		$this->assertSame(expected: ['clear', 'cancel:sched-1', 'clear', 'cancel:sched-1'], actual: $this->calls);

	}//end testAFiredLinkThatDidNotMoveHandsTheClockBack()

	/**
	 * An armed link stays while nextRun matches it, re-arms when nextRun moved
	 * (a manual run), and is retired when the interval becomes expressible,
	 * because a mirror flow takes that schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function testAnArmedLinkIsKeptMovedOrRetired(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable(self::RUN_AT));
		$this->armReturns(timerId: 'timer-2');
		$moved = '2030-03-05T11:00:00+00:00';

		$this->assertSame(expected: 'kept', actual: $this->syncOne(schedule: $this->interval(payload: ['engineTimerId' => 'timer-1'])));
		$movedLink = $this->interval(payload: ['engineTimerId' => 'timer-1', 'nextRun' => $moved]);
		$hourly = $this->interval(payload: ['engineTimerId' => 'timer-1', 'intervalMinutes' => 60]);
		$this->assertSame(expected: 'rearmed', actual: $this->syncOne(schedule: $movedLink));
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $hourly));
		$expected = ['clear', 'cancel:sched-1', 'arm:sched-1@' . $moved . ' as alice in org-1', 'mark:timer-2', 'clear', 'cancel:sched-1'];
		$this->assertSame(expected: $expected, actual: $this->calls);

	}//end testAnArmedLinkIsKeptMovedOrRetired()
}//end class
