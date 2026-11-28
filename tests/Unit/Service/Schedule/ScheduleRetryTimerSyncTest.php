<?php

/**
 * Unit tests for ScheduleRetryTimerSync.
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
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Schedule\OnceTimerSubject;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\Hermiq\Service\Schedule\ScheduleRetryTimerSync;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Arm, keep, follow and retire: a delegated schedule's retry has one clock.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */
class ScheduleRetryTimerSyncTest extends TestCase {

	/**
	 * The pass clock.
	 *
	 * @var string
	 */
	private const NOW = '2030-03-01T12:00:00+00:00';

	/**
	 * The future attempt the tests arm for.
	 *
	 * @var string
	 */
	private const ATTEMPT_AT = '2030-03-01T12:10:00+00:00';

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
	 * Every marker write and timer call, in order.
	 *
	 * @var array<int, string>
	 */
	private array $calls = [];

	/**
	 * Wire the mocks: a timer surface and a recorded order.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->calls = [];
		$this->scheduleService = $this->createMock(originalClassName: ScheduleServiceInterface::class);
		$this->scheduleService->method('markEngineRetryTimer')->willReturnCallback(
			function (ObjectEntity $schedule, string $timerId): void {
				$this->calls[] = 'mark:' . $timerId;
			}
		);
		$this->scheduleService->method('clearEngineRetryTimer')->willReturnCallback(
			function (ObjectEntity $schedule): void {
				$this->calls[] = 'clear';
			}
		);
		$this->scheduleService->expects($this->never())->method('markEngineTimer');
		$this->timers = $this->createMock(originalClassName: ScheduleOnceTimer::class);
		$this->timers->method('isAvailable')->willReturn(true);
		$this->timers->method('cancel')->willReturnCallback(
			function (string $scheduleUuid, string $reason): int {
				$this->calls[] = 'cancel:' . $scheduleUuid;
				return 1;
			}
		);
	}//end setUp()

	/**
	 * The sync under test.
	 *
	 * @return ScheduleRetryTimerSync
	 */
	private function sync(): ScheduleRetryTimerSync {
		return new ScheduleRetryTimerSync(
			scheduleService: $this->scheduleService,
			timers: $this->timers,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end sync()

	/**
	 * A flow-delegated, enabled schedule with an open retry sequence.
	 *
	 * @param array<string, mixed> $payload Overrides.
	 * @param string $organisation The organisation.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(array $payload = [], string $organisation = 'org-1'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('sched-1');
		$entity->setOwner('alice');
		$entity->setOrganisation($organisation);
		$entity->setObject(
			$payload + [
				'name' => 'Morning brief',
				'kind' => 'cron',
				'cronExpr' => '0 8 * * *',
				'enabled' => true,
				'engineFlowId' => 'flow-1',
				'retryEnabled' => true,
				'retryState' => ['attempt' => 1, 'nextAttemptAt' => self::ATTEMPT_AT],
			]
		);

		return $entity;
	}//end schedule()

	/**
	 * Arming records the timer the adapter armed, on the retry clock.
	 *
	 * @param string $timerId The uuid the arm returns.
	 *
	 * @return void
	 */
	private function armReturns(string $timerId): void {
		$this->timers->method('arm')->willReturnCallback(
			function (OnceTimerSubject $schedule, DateTimeImmutable $runAt, string $actor, string $clock) use ($timerId): string {
				$this->calls[] = 'arm:' . $schedule->uuid . '@' . $runAt->format('c') . ' as ' . $actor . ' on ' . $clock;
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
	 * A delegated schedule's future retry attempt is armed on the retry clock
	 * and recorded after the arm.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testAFutureRetryAttemptIsArmed(): void {
		$this->armReturns(timerId: 'timer-1');

		$this->assertSame(expected: 'armed', actual: $this->syncOne(schedule: $this->schedule()));
		$this->assertSame(expected: ['arm:sched-1@' . self::ATTEMPT_AT . ' as alice on retry', 'mark:timer-1'], actual: $this->calls);

	}//end testAFutureRetryAttemptIsArmed()

	/**
	 * Retries the engine must not time stay on the local tick, each with its
	 * reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testRetriesTheEngineMustNotTimeStayLocal(): void {
		$this->timers->expects($this->never())->method('arm');
		$sync = $this->sync();
		$now = new DateTimeImmutable(self::NOW);

		$cases = [
			'no open retry sequence' => $this->schedule(payload: ['retryState' => null]),
			'the schedule is not delegated to an engine flow' => $this->schedule(payload: ['engineFlowId' => '']),
			'an occurrence timer holds the schedule' => $this->schedule(payload: ['engineTimerId' => 'timer-9']),
			'the schedule is disabled' => $this->schedule(payload: ['enabled' => false]),
			'the schedule has no organisation' => $this->schedule(payload: [], organisation: ''),
			'the next attempt is due; the local dispatcher runs it on this tick' => $this->schedule(
				payload: ['retryState' => ['attempt' => 2, 'nextAttemptAt' => '2030-03-01T11:59:00+00:00']]
			),
		];
		foreach ($cases as $reason => $schedule) {
			$this->assertSame(expected: $reason, actual: $sync->armReason(schedule: $schedule, runAs: 'alice', now: $now));
		}

		$this->assertSame(expected: 'no live acting identity resolves', actual: $sync->armReason(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame(expected: 'skipped', actual: $sync->syncOne(schedule: $this->schedule(), runAs: null, now: $now));
		$this->assertSame(expected: [], actual: $this->calls);

	}//end testRetriesTheEngineMustNotTimeStayLocal()

	/**
	 * An armed retry timer at the next attempt is kept.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testAnInStepRetryTimerIsKept(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable(self::ATTEMPT_AT));
		$this->timers->expects($this->never())->method('arm');

		$this->assertSame(expected: 'kept', actual: $this->syncOne(schedule: $this->schedule(payload: ['engineRetryTimerId' => 'timer-1'])));
		$this->assertSame(expected: [], actual: $this->calls);

	}//end testAnInStepRetryTimerIsKept()

	/**
	 * A fired retry timer whose attempt failed again (the sequence is still
	 * open, its next attempt later) is followed by the next timer, marker first.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testAFiredRetryTimerIsFollowedByTheNextAttempt(): void {
		$this->timers->method('armedFireAt')->willReturn(null);
		$this->armReturns(timerId: 'timer-2');
		$later = '2030-03-01T12:40:00+00:00';
		$failedAgain = $this->schedule(payload: ['engineRetryTimerId' => 'timer-1', 'retryState' => ['attempt' => 2, 'nextAttemptAt' => $later]]);

		$this->assertSame(expected: 'rearmed', actual: $this->syncOne(schedule: $failedAgain));
		$this->assertSame(expected: ['clear', 'cancel:sched-1', 'arm:sched-1@' . $later . ' as alice on retry', 'mark:timer-2'], actual: $this->calls);

	}//end testAFiredRetryTimerIsFollowedByTheNextAttempt()

	/**
	 * A moved attempt re-arms; a closed sequence, a schedule taken off its
	 * flow and an unfired timer an hour past its attempt are retired.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testAMovedAttemptReArmsAndAClosedOrUndelegatedOneRetires(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2030-03-01T12:05:00+00:00'));
		$this->armReturns(timerId: 'timer-2');

		$this->assertSame(expected: 'rearmed', actual: $this->syncOne(schedule: $this->schedule(payload: ['engineRetryTimerId' => 'timer-1'])));
		$closed = $this->schedule(payload: ['engineRetryTimerId' => 'timer-1', 'retryState' => null]);
		$undelegated = $this->schedule(payload: ['engineRetryTimerId' => 'timer-1', 'engineFlowId' => '']);
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $closed));
		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $undelegated));

		$expected = [
			'clear', 'cancel:sched-1', 'arm:sched-1@' . self::ATTEMPT_AT . ' as alice on retry', 'mark:timer-2',
			'clear', 'cancel:sched-1', 'clear', 'cancel:sched-1',
		];
		$this->assertSame(expected: $expected, actual: $this->calls);

	}//end testAMovedAttemptReArmsAndAClosedOrUndelegatedOneRetires()

	/**
	 * An armed retry timer the engine has not fired an hour after its attempt
	 * hands the attempt back to the local tick.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testAnUnfiredRetryTimerIsTrustedForAnHour(): void {
		$attempt = '2030-03-01T10:30:00+00:00';
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable($attempt));
		$this->timers->expects($this->never())->method('arm');
		$late = $this->schedule(payload: ['engineRetryTimerId' => 'timer-1', 'retryState' => ['attempt' => 1, 'nextAttemptAt' => $attempt]]);

		$this->assertSame(expected: 'retired', actual: $this->syncOne(schedule: $late));
		$this->assertSame(expected: ['clear', 'cancel:sched-1'], actual: $this->calls);

	}//end testAnUnfiredRetryTimerIsTrustedForAnHour()

	/**
	 * The pass: nothing without the timer surface; schedules with no retry and
	 * no marker are skipped without resolving an identity; a failing arm is
	 * counted without stopping the rest.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testThePassCountsAndIsolatesEachSchedule(): void {
		$this->timers->method('arm')->willThrowException(new RuntimeException('calendar bends hours'));
		$bridge = $this->createMock(originalClassName: ScheduleFlowBridge::class);
		$bridge->expects($this->once())->method('resolveRunAs')->willReturn('alice');
		$quiet = $this->schedule(payload: ['retryState' => null]);

		$now = new DateTimeImmutable(self::NOW);
		$stats = $this->sync()->syncSchedules(schedules: [$this->schedule(), $quiet, 'not-an-object'], identities: $bridge, now: $now);

		$this->assertSame(expected: ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 1, 'failed' => 1], actual: $stats);
		$this->assertSame(expected: [], actual: $this->calls, message: 'A refused arm leaves the retry on the local tick.');

		$unavailable = $this->createMock(originalClassName: ScheduleOnceTimer::class);
		$unavailable->method('isAvailable')->willReturn(false);
		$unavailable->expects($this->never())->method('arm');
		$this->timers = $unavailable;
		$stats = $this->sync()->syncSchedules(schedules: [$this->schedule()], identities: $bridge, now: new DateTimeImmutable(self::NOW));
		$this->assertSame(expected: 0, actual: array_sum($stats));

	}//end testThePassCountsAndIsolatesEachSchedule()
}//end class
