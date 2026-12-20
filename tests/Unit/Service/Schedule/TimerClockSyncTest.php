<?php

/**
 * Hermiq TimerClockSync unit tests (the shared arm / keep / retire / rearm loop).
 *
 * Drives the abstract base through a minimal concrete clock whose hooks are
 * plain properties, so each branch of the shared loop is pinned on its own.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Schedule\OnceTimerSubject;
use OCA\Hermiq\Service\Schedule\ScheduleFlowBridge;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\Hermiq\Service\Schedule\TimerClockSync;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Minimal concrete clock: every hook is a public property.
 */
class FakeTimerClockSync extends TimerClockSync {

	/**
	 * Whether the clock concerns a schedule.
	 *
	 * @var boolean
	 */
	public bool $concerns = true;

	/**
	 * The hold reason.
	 *
	 * @var string|null
	 */
	public ?string $hold = null;

	/**
	 * The pending reason.
	 *
	 * @var string|null
	 */
	public ?string $pending = null;

	/**
	 * The fire moment.
	 *
	 * @var DateTimeImmutable|null
	 */
	public ?DateTimeImmutable $fire = null;

	/**
	 * Timer ids marked on schedules.
	 *
	 * @var array<int, string>
	 */
	public array $marked = [];

	/**
	 * Number of clears.
	 *
	 * @var integer
	 */
	public int $cleared = 0;

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function markerField(): string {
		return 'fakeTimerId';
	}//end markerField()

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function clock(): string {
		return 'fake';
	}//end clock()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 */
	protected function concerns(ObjectEntity $schedule): bool {
		return $this->concerns;
	}//end concerns()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null  $runAs    The run-as user.
	 *
	 * @return string|null
	 */
	protected function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		return $this->hold;
	}//end holdReason()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity      $schedule The schedule.
	 * @param DateTimeImmutable $now      Now.
	 *
	 * @return string|null
	 */
	protected function pendingReason(ObjectEntity $schedule, DateTimeImmutable $now): ?string {
		return $this->pending;
	}//end pendingReason()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 */
	protected function unarmedReason(ObjectEntity $schedule): string {
		return 'its timer fired; the next one follows';
	}//end unarmedReason()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 */
	protected function fireAt(ObjectEntity $schedule): ?DateTimeImmutable {
		return $this->fire;
	}//end fireAt()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 */
	protected function momentLabel(ObjectEntity $schedule): string {
		return 'its moment';
	}//end momentLabel()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string       $timerId  The timer id.
	 *
	 * @return void
	 */
	protected function mark(ObjectEntity $schedule, string $timerId): void {
		$this->marked[] = $timerId;
		$data           = $schedule->getObject();
		$data['fakeTimerId'] = $timerId;
		$schedule->setObject($data);
	}//end mark()

	/**
	 * {@inheritDoc}
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return void
	 */
	protected function clear(ObjectEntity $schedule): void {
		$this->cleared++;
	}//end clear()

	/**
	 * Expose the moment parser.
	 *
	 * @param string $value The stored value.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function parse(string $value): ?DateTimeImmutable {
		return $this->moment($value);
	}//end parse()
}//end class

/**
 * Unit tests for TimerClockSync.
 */
class TimerClockSyncTest extends TestCase {

	/**
	 * Timer service mock.
	 *
	 * @var ScheduleOnceTimer&MockObject
	 */
	private ScheduleOnceTimer&MockObject $timers;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The clock under test.
	 *
	 * @var FakeTimerClockSync
	 */
	private FakeTimerClockSync $sync;

	/**
	 * Now.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Build the clock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->timers = $this->createMock(ScheduleOnceTimer::class);
		$this->timers->method('isAvailable')->willReturn(true);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->sync   = new FakeTimerClockSync(
			scheduleService: $this->createMock(ScheduleServiceInterface::class),
			timers: $this->timers,
			logger: $this->logger
		);
		$this->now    = new DateTimeImmutable('2026-12-20T10:00:00+00:00');
		$this->sync->fire = new DateTimeImmutable('2026-12-20T12:00:00+00:00');
	}//end setUp()

	/**
	 * A schedule, optionally already holding a timer.
	 *
	 * @param string $timerId The held timer id.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(string $timerId=''): ObjectEntity {
		$schedule = new ObjectEntity();
		$schedule->setUuid('sched-1');
		$schedule->setOrganisation('org-a');
		$schedule->setObject(['name' => 'Nightly', 'fakeTimerId' => $timerId]);
		return $schedule;
	}//end schedule()

	/**
	 * An unheld, due-able schedule is armed with its fire moment and actor.
	 *
	 * @return void
	 */
	public function testArmsAnUnheldSchedule(): void {
		$this->timers->expects(self::once())->method('arm')->with(
			self::callback(static fn (OnceTimerSubject $s): bool => $s->uuid === 'sched-1' && $s->organisation === 'org-a' && $s->name === 'Nightly'),
			$this->sync->fire,
			'alice',
			'fake'
		)->willReturn('timer-1');

		self::assertSame('armed', $this->sync->syncOne($this->schedule(), 'alice', $this->now));
		self::assertSame(['timer-1'], $this->sync->marked);
	}//end testArmsAnUnheldSchedule()

	/**
	 * Without an actor, or with a hold or pending reason, nothing is armed.
	 *
	 * @return void
	 */
	public function testSkipsWithoutActorOrWithAReason(): void {
		$this->timers->expects(self::never())->method('arm');

		self::assertSame('skipped', $this->sync->syncOne($this->schedule(), null, $this->now));
		$this->sync->pending = 'not due';
		self::assertSame('skipped', $this->sync->syncOne($this->schedule(), 'alice', $this->now));
		self::assertSame('not due', $this->sync->armReason($this->schedule(), 'alice', $this->now));
		$this->sync->hold = 'paused';
		self::assertSame('paused', $this->sync->armReason($this->schedule(), 'alice', $this->now));
	}//end testSkipsWithoutActorOrWithAReason()

	/**
	 * A held timer at the same fire moment is kept.
	 *
	 * @return void
	 */
	public function testKeepsAMatchingTimer(): void {
		$this->timers->method('armedFireAt')->with('timer-1')->willReturn(new DateTimeImmutable('2026-12-20T12:00:00+00:00'));
		$this->timers->expects(self::never())->method('cancel');

		self::assertSame('kept', $this->sync->syncOne($this->schedule('timer-1'), 'alice', $this->now));
	}//end testKeepsAMatchingTimer()

	/**
	 * A held timer whose moment moved is retired and a new one armed.
	 *
	 * @return void
	 */
	public function testRearmsWhenTheMomentMoved(): void {
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2026-12-20T11:00:00+00:00'));
		$this->timers->expects(self::once())->method('cancel')->with(
			'sched-1',
			'Hermiq took the fake clock back: its fire moment moved.'
		);
		$this->timers->expects(self::once())->method('arm')->willReturn('timer-2');
		$schedule = $this->schedule('timer-1');

		self::assertSame('rearmed', $this->sync->syncOne($schedule, 'alice', $this->now));
		self::assertSame(1, $this->sync->cleared);
		self::assertSame('timer-2', $schedule->getObject()['fakeTimerId']);
	}//end testRearmsWhenTheMomentMoved()

	/**
	 * A fired timer is followed by the next one.
	 *
	 * @return void
	 */
	public function testAFiredTimerIsFollowed(): void {
		$this->timers->method('armedFireAt')->willReturn(null);
		$this->timers->expects(self::once())->method('arm')->willReturn('timer-2');

		self::assertSame('rearmed', $this->sync->syncOne($this->schedule('timer-1'), 'alice', $this->now));
	}//end testAFiredTimerIsFollowed()

	/**
	 * A held timer the engine missed by more than an hour is retired, not rearmed.
	 *
	 * @return void
	 */
	public function testRetiresAMissedTimer(): void {
		$this->sync->fire = new DateTimeImmutable('2026-12-20T08:00:00+00:00');
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2026-12-20T08:00:00+00:00'));
		$this->timers->expects(self::once())->method('cancel')->with(
			'sched-1',
			'Hermiq took the fake clock back: the engine did not fire its timer within an hour of its moment.'
		);
		$this->timers->expects(self::never())->method('arm');
		$schedule = $this->schedule('timer-1');

		self::assertSame('retired', $this->sync->syncOne($schedule, 'alice', $this->now));
		self::assertSame('', $schedule->getObject()['fakeTimerId']);
	}//end testRetiresAMissedTimer()

	/**
	 * A held timer on a schedule that now has a hold reason is retired, not rearmed.
	 *
	 * @return void
	 */
	public function testRetiresWhenHeld(): void {
		$this->sync->hold = 'paused';
		$this->timers->expects(self::once())->method('cancel')->with('sched-1', 'Hermiq took the fake clock back: paused.');
		$this->timers->expects(self::never())->method('arm');

		self::assertSame('retired', $this->sync->syncOne($this->schedule('timer-1'), 'alice', $this->now));
	}//end testRetiresWhenHeld()

	/**
	 * A held timer whose schedule lost its fire moment is retired.
	 *
	 * @return void
	 */
	public function testRetiresWithoutAFireMoment(): void {
		$this->sync->fire = null;
		$this->timers->method('armedFireAt')->willReturn(new DateTimeImmutable('2026-12-20T12:00:00+00:00'));
		$this->timers->expects(self::once())->method('cancel')->with('sched-1', 'Hermiq took the fake clock back: its timer is no longer armed.');

		self::assertSame('retired', $this->sync->syncOne($this->schedule('timer-1'), 'alice', $this->now));
	}//end testRetiresWithoutAFireMoment()

	/**
	 * The batch counts outcomes, skips foreign and unconcerned schedules, and logs failures.
	 *
	 * @return void
	 */
	public function testSyncSchedulesCountsOutcomes(): void {
		$identities = $this->createMock(ScheduleFlowBridge::class);
		$identities->method('resolveRunAs')->willReturnOnConsecutiveCalls('alice', self::throwException(new RuntimeException('no user')));
		$this->timers->method('arm')->willReturn('timer-1');
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('fake timer sync failed for sched-1: no user'));

		$stats = $this->sync->syncSchedules([$this->schedule(), 'not-an-entity', $this->schedule()], $identities, $this->now);

		self::assertSame(['armed' => 1, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 1], $stats);

		$this->sync->concerns = false;
		$stats = $this->sync->syncSchedules([$this->schedule()], $identities, $this->now);
		self::assertSame(1, $stats['skipped']);
	}//end testSyncSchedulesCountsOutcomes()

	/**
	 * Without the engine's timers nothing is touched.
	 *
	 * @return void
	 */
	public function testNothingWithoutTimers(): void {
		$timers = $this->createMock(ScheduleOnceTimer::class);
		$timers->method('isAvailable')->willReturn(false);
		$timers->expects(self::never())->method('arm');
		$sync = new FakeTimerClockSync(
			scheduleService: $this->createMock(ScheduleServiceInterface::class),
			timers: $timers,
			logger: $this->logger
		);

		$stats = $sync->syncSchedules([$this->schedule()], $this->createMock(ScheduleFlowBridge::class), $this->now);

		self::assertSame(0, array_sum($stats));
	}//end testNothingWithoutTimers()

	/**
	 * Stored moments parse leniently.
	 *
	 * @return void
	 */
	public function testMomentParsing(): void {
		self::assertNull($this->sync->parse('  '));
		self::assertNull($this->sync->parse('not a date'));
		self::assertSame('2026-12-20T12:00:00+00:00', $this->sync->parse(' 2026-12-20T12:00:00+00:00 ')?->format('c'));
	}//end testMomentParsing()
}//end class
