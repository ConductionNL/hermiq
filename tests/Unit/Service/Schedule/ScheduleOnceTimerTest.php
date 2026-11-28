<?php

/**
 * Unit tests for ScheduleOnceTimer.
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

use DateTime;
use DateTimeImmutable;
use OCA\Hermiq\Service\Schedule\OnceTimerSubject;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\OpenRegister\Db\FlowTimer;
use OCA\OpenRegister\Db\FlowTimerMapper;
use OCA\OpenRegister\Kernel\Contracts\TimerChange;
use OCA\OpenRegister\Kernel\Contracts\TimerSubjectRef;
use OCA\OpenRegister\Service\Flow\Timer\FlowTimerService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Arming, cancelling and reading a once schedule's timer.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleOnceTimerTest extends TestCase {

	/**
	 * The timer service mock.
	 *
	 * @var FlowTimerService&MockObject
	 */
	private FlowTimerService $service;

	/**
	 * The timer mapper mock.
	 *
	 * @var FlowTimerMapper&MockObject
	 */
	private FlowTimerMapper $mapper;

	/**
	 * Wire the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(originalClassName: FlowTimerService::class);
		$this->mapper = $this->createMock(originalClassName: FlowTimerMapper::class);
	}//end setUp()

	/**
	 * The adapter over a container that hands out the mocks, or nothing.
	 *
	 * @param bool $available Whether the timer surface resolves.
	 *
	 * @return ScheduleOnceTimer
	 */
	private function timers(bool $available = true): ScheduleOnceTimer {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if ($id === ScheduleOnceTimer::TIMER_SERVICE_CLASS) {
					return $this->service;
				}

				return $this->mapper;
			}
		);
		if ($available === false) {
			$container = $this->createMock(originalClassName: ContainerInterface::class);
			$container->method('get')->willThrowException(new RuntimeException('not registered'));
		}

		return new ScheduleOnceTimer(container: $container);
	}//end timers()

	/**
	 * A timer entity.
	 *
	 * @param string $state The timer state.
	 * @param string|null $fireAt Its fire moment.
	 *
	 * @return FlowTimer
	 */
	private function timer(string $state, ?string $fireAt): FlowTimer {
		$timer = new FlowTimer();
		$timer->setUuid('timer-1');
		$timer->setState($state);
		if ($fireAt !== null) {
			$timer->setFireAt(new DateTime($fireAt));
		}

		return $timer;
	}//end timer()

	/**
	 * Arming declares the subject contract and an anchor one hour before runAt
	 * with a one-hour wall-clock SLA, so the timer fires exactly at runAt.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testArmingDeclaresTheSubjectAndFiresAtRunAt(): void {
		$config = null;
		$actor = null;
		$this->service->expects($this->once())->method('arm')->willReturnCallback(
			function (array $cfg, mixed $act = null, mixed $now = null, ?string $actorName = null) use (&$config, &$actor): FlowTimer {
				$config = $cfg;
				$actor = $actorName;
				return $this->timer(state: 'armed', fireAt: '2030-03-05T09:00:00+00:00');
			}
		);
		$this->service->expects($this->never())->method('cancelForSubject');

		$uuid = $this->timers()->arm(
			schedule: new OnceTimerSubject(uuid: 'sched-1', organisation: 'org-1', name: 'Morning brief'),
			runAt: new DateTimeImmutable('2030-03-05T10:00:00+01:00'),
			actor: 'alice'
		);

		$this->assertSame(expected: 'timer-1', actual: $uuid);
		$this->assertSame(expected: 'alice', actual: $actor, message: 'The arming identity is the identity the run acts as.');
		$this->assertSame(expected: 'object', actual: $config['subjectType']);
		$this->assertSame(expected: 'sched-1', actual: $config['subjectUuid']);
		$this->assertSame(expected: 'expiry', actual: $config['purpose']);
		$this->assertSame(expected: 'none', actual: $config['legalEffect'], message: 'An advisory timer: OpenRegister applies no outcome of its own.');
		$this->assertArrayNotHasKey(key: 'onExpiry', array: $config);
		$this->assertSame(expected: ['value' => 1, 'unit' => 'hours'], actual: $config['sla']);
		$this->assertSame(expected: '2030-03-05T08:00:00+00:00', actual: $config['anchorEventAt']);
		$this->assertSame(expected: 'hermiq', actual: $config['appId']);
		$this->assertSame(expected: 'org-1', actual: $config['organisation']);
		$metadata = ['hermiq' => ['scheduleId' => 'sched-1', 'runAt' => '2030-03-05T09:00:00+00:00', 'clock' => 'occurrence']];
		$this->assertSame(expected: $metadata, actual: $config['metadata']);

	}//end testArmingDeclaresTheSubjectAndFiresAtRunAt()

	/**
	 * A retry timer names its clock in the metadata, so its firing is matched
	 * against the retry marker.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testARetryTimerNamesItsClock(): void {
		$config = null;
		$this->service->expects($this->once())->method('arm')->willReturnCallback(
			function (array $cfg) use (&$config): FlowTimer {
				$config = $cfg;
				return $this->timer(state: 'armed', fireAt: '2030-03-05T09:00:00+00:00');
			}
		);

		$this->timers()->arm(
			schedule: new OnceTimerSubject(uuid: 'sched-1', organisation: 'org-1', name: 'Morning brief'),
			runAt: new DateTimeImmutable('2030-03-05T09:00:00+00:00'),
			actor: 'alice',
			clock: ScheduleOnceTimer::CLOCK_RETRY
		);

		$this->assertSame(expected: 'retry', actual: $config['metadata']['hermiq']['clock']);

	}//end testARetryTimerNamesItsClock()

	/**
	 * A timer OpenRegister would fire at another moment (a calendar with
	 * service hours) is cancelled again and the arm refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testATimerThatWouldFireElsewhereIsCancelledAndRefused(): void {
		$this->service->method('arm')->willReturn($this->timer(state: 'armed', fireAt: '2030-03-05T17:00:00+00:00'));
		$cancelled = null;
		$this->service->expects($this->once())->method('cancelForSubject')->willReturnCallback(
			function (TimerSubjectRef $subject, TimerChange $change) use (&$cancelled): int {
				$cancelled = $subject;
				return 1;
			}
		);

		try {
			$this->timers()->arm(
				schedule: new OnceTimerSubject(uuid: 'sched-1', organisation: 'org-1', name: 'x'),
				runAt: new DateTimeImmutable('2030-03-05T09:00:00+00:00'),
				actor: 'alice'
			);
			$this->fail(message: 'A timer that does not fire at runAt must be refused.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(needle: '2030-03-05T17:00:00', haystack: $e->getMessage());
		}

		$this->assertSame(expected: 'object', actual: $cancelled->type);
		$this->assertSame(expected: 'sched-1', actual: $cancelled->uuid);

	}//end testATimerThatWouldFireElsewhereIsCancelledAndRefused()

	/**
	 * Without the timer surface nothing is available, a cancel is a no-op and
	 * an arm is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testWithoutTheSurfaceNothingIsArmed(): void {
		$timers = $this->timers(available: false);

		$this->assertFalse(condition: $timers->isAvailable());
		$this->assertSame(expected: 0, actual: $timers->cancel(scheduleUuid: 'sched-1', reason: 'x'));
		$this->assertNull(actual: $timers->armedFireAt(timerUuid: 'timer-1'));

		$this->expectException(exception: RuntimeException::class);
		$timers->arm(
			schedule: new OnceTimerSubject(uuid: 'sched-1', organisation: 'org-1', name: 'x'),
			runAt: new DateTimeImmutable('2030-03-05T09:00:00+00:00'),
			actor: 'alice'
		);

	}//end testWithoutTheSurfaceNothingIsArmed()

	/**
	 * Cancelling names the schedule as the subject and returns the count.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testCancelNamesTheScheduleAsSubject(): void {
		$this->service->expects($this->once())->method('cancelForSubject')->willReturnCallback(
			function (TimerSubjectRef $subject, TimerChange $change): int {
				$this->assertSame(expected: 'object', actual: $subject->type);
				$this->assertSame(expected: 'sched-1', actual: $subject->uuid);
				$this->assertSame(expected: 'disabled', actual: $change->reason);
				$this->assertSame(expected: 'hermiq', actual: $change->actor);
				return 1;
			}
		);

		$this->assertTrue(condition: $this->timers()->isAvailable());
		$this->assertSame(expected: 1, actual: $this->timers()->cancel(scheduleUuid: 'sched-1', reason: 'disabled'));

	}//end testCancelNamesTheScheduleAsSubject()

	/**
	 * Only an armed timer reports a fire moment; a fired, cancelled or
	 * missing one reads as null.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testOnlyAnArmedTimerReportsItsFireMoment(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(
			function (string $uuid): FlowTimer {
				return match ($uuid) {
					'armed' => $this->timer(state: 'armed', fireAt: '2030-03-05T09:00:00+00:00'),
					'fired' => $this->timer(state: 'fired', fireAt: '2030-03-05T09:00:00+00:00'),
					default => throw new RuntimeException('not found'),
				};
			}
		);

		$timers = $this->timers();
		$this->assertSame(expected: '2030-03-05T09:00:00+00:00', actual: $timers->armedFireAt(timerUuid: 'armed')?->format('c'));
		$this->assertNull(actual: $timers->armedFireAt(timerUuid: 'fired'));
		$this->assertNull(actual: $timers->armedFireAt(timerUuid: 'gone'));

	}//end testOnlyAnArmedTimerReportsItsFireMoment()
}//end class
