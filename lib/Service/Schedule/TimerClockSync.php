<?php

/**
 * Hermiq TimerClockSync.
 *
 * The shared hand-over of one schedule clock to an OpenRegister one-shot
 * timer (schedules-onto-engine-triggers tasks 2.1, 2.3 and 2.4). A subclass
 * names which clock it hands over (a once schedule's `runAt`, an
 * inexpressible interval's `nextRun`, a delegated schedule's next retry
 * attempt), the marker field that records the timer, and when the schedule
 * may wait on a timer at all; this class arms, keeps, follows and retires the
 * timer the same way for every clock.
 *
 * The clock has one owner at every moment. Taking it back always clears the
 * marker FIRST and cancels the timer second: a crash in between leaves a
 * timer whose firing the listener refuses, never a double clock. A timer
 * whose fire moment moved, or that fired while the clock still has a future
 * moment, is followed by a new one; an unfired timer an hour past its moment
 * hands the clock back to the local tick.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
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
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arms, keeps, follows and retires the one-shot timer that owns one clock.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */
abstract class TimerClockSync {

	/**
	 * How long past its moment an armed, unfired timer is trusted before the
	 * local dispatcher takes the clock back.
	 *
	 * @var string
	 */
	public const FIRE_GRACE = '-1 hour';

	/**
	 * The timer no longer fires at the clock's moment: a new one replaces it.
	 *
	 * @var string
	 */
	protected const REASON_MOVED = 'its fire moment moved';

	/**
	 * The timer fired and the clock goes on: the next timer follows it.
	 *
	 * @var string
	 */
	protected const REASON_FOLLOW = 'its timer fired; the next one follows';

	/**
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes and clears the clock's marker.
	 * @param ScheduleOnceTimer $timers The OpenRegister timer surface.
	 * @param LoggerInterface $logger Sync diagnostics.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function __construct(
		protected readonly ScheduleServiceInterface $scheduleService,
		protected readonly ScheduleOnceTimer $timers,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The schedule field that records the timer owning this clock.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function markerField(): string;

	/**
	 * Which clock the timer is (`ScheduleOnceTimer::CLOCK_*`).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function clock(): string;

	/**
	 * Whether this clock applies to the schedule's shape at all.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function concerns(ObjectEntity $schedule): bool;

	/**
	 * Why the schedule cannot keep a timer on this clock, judged on the
	 * schedule alone, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function holdReason(ObjectEntity $schedule, ?string $runAs): ?string;

	/**
	 * Why a held schedule cannot get a new timer now, beyond holdReason(), or null.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function pendingReason(ObjectEntity $schedule, DateTimeImmutable $now): ?string;

	/**
	 * What a timer that is no longer armed means for this schedule: follow it
	 * (REASON_FOLLOW) or hand the clock back.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function unarmedReason(ObjectEntity $schedule): string;

	/**
	 * The moment this clock's timer fires at, or null when there is none.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function fireAt(ObjectEntity $schedule): ?DateTimeImmutable;

	/**
	 * The moment's name in a reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function momentLabel(ObjectEntity $schedule): string;

	/**
	 * Bring every schedule's timer on this clock in step, once. Idempotent;
	 * one bad schedule never blocks the rest. Called from the mirror-flow
	 * sync pass with every schedule it read, so the schedules are read once
	 * per tick.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass read.
	 * @param ScheduleFlowBridge $identities Resolves the identity a run acts as.
	 * @param DateTimeImmutable $now The pass clock.
	 *
	 * @return array{armed:int,kept:int,rearmed:int,retired:int,skipped:int,failed:int} What the pass did.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function syncSchedules(array $schedules, ScheduleFlowBridge $identities, DateTimeImmutable $now): array {
		$stats = ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];
		if ($this->timers->isAvailable() === false) {
			// No timer surface: the clock stays on the local tick.
			return $stats;
		}

		foreach (array_filter($schedules, static fn (mixed $schedule): bool => $schedule instanceof ObjectEntity) as $schedule) {
			$stats[$this->outcomeOf(schedule: $schedule, identities: $identities, now: $now)]++;
		}

		return $stats;
	}//end syncSchedules()

	/**
	 * Sync one schedule: arm, keep, follow, retire, or leave alone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of armed|kept|rearmed|retired|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function syncOne(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): string {
		$timerId = $this->marker(schedule: $schedule);
		if ($timerId !== '') {
			return $this->held(schedule: $schedule, held: new OnceTimerHold(timerId: $timerId, runAs: $runAs), now: $now);
		}

		if ($runAs === null || $this->armReason(schedule: $schedule, runAs: $runAs, now: $now) !== null) {
			return 'skipped';
		}

		$this->arm(schedule: $schedule, runAs: $runAs);
		return 'armed';
	}//end syncOne()

	/**
	 * Why this schedule cannot wait on a timer on this clock now, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null The reason the clock stays local, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function armReason(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): ?string {
		return $this->holdReason(schedule: $schedule, runAs: $runAs) ?? $this->pendingReason(schedule: $schedule, now: $now);
	}//end armReason()

	/**
	 * One schedule's outcome in the pass; a failure is logged and counted, never thrown.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param ScheduleFlowBridge $identities Resolves the identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string The outcome.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function outcomeOf(ObjectEntity $schedule, ScheduleFlowBridge $identities, DateTimeImmutable $now): string {
		if ($this->concerns(schedule: $schedule) === false && $this->marker(schedule: $schedule) === '') {
			// Not a shape this clock times, and no timer left to take back.
			return 'skipped';
		}

		try {
			return $this->syncOne(schedule: $schedule, runAs: $identities->resolveRunAs(schedule: $schedule), now: $now);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('[hermiq] %s timer sync failed for %s: %s', $this->clock(), (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
			return 'failed';
		}
	}//end outcomeOf()

	/**
	 * Keep, follow or retire a schedule that carries a timer on this clock.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param OnceTimerHold $held The timer it names and the identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of kept|rearmed|retired.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function held(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): string {
		$reason = $this->holdReason(schedule: $schedule, runAs: $held->runAs) ?? $this->firingReason(schedule: $schedule, held: $held, now: $now);
		if ($reason === null) {
			return 'kept';
		}

		$this->retire(schedule: $schedule, reason: $reason);
		$follows = ($reason === self::REASON_MOVED || $reason === self::REASON_FOLLOW);
		if ($follows === false || $held->runAs === null || $this->armReason(schedule: $schedule, runAs: $held->runAs, now: $now) !== null) {
			return 'retired';
		}

		$this->arm(schedule: $schedule, runAs: $held->runAs);
		return 'rearmed';
	}//end held()

	/**
	 * Why a schedule's timer no longer fits it, or null when it does.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param OnceTimerHold $held The timer it names.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function firingReason(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): ?string {
		$armedAt = $this->timers->armedFireAt(timerUuid: $held->timerId);
		$fireAt = $this->fireAt(schedule: $schedule);
		if ($armedAt === null) {
			return $this->unarmedReason(schedule: $schedule);
		}

		if ($fireAt === null) {
			return 'its timer is no longer armed';
		}

		$reasons = [
			self::REASON_MOVED => ($armedAt->getTimestamp() !== $fireAt->getTimestamp()),
			'the engine did not fire its timer within an hour of ' . $this->momentLabel(schedule: $schedule) => ($fireAt < $now->modify(self::FIRE_GRACE)),
		];

		return array_key_first(array_filter($reasons));
	}//end firingReason()

	/**
	 * Arm the timer at the clock's moment, then record it on the schedule.
	 *
	 * @param ObjectEntity $schedule The eligible schedule.
	 * @param string $runAs The identity its run acts as (the arming identity).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function arm(ObjectEntity $schedule, string $runAs): void {
		$fireAt = $this->fireAt(schedule: $schedule);
		if ($fireAt === null) {
			return;
		}

		$timerId = $this->timers->arm(
			schedule: new OnceTimerSubject(
				uuid: (string)$schedule->getUuid(),
				organisation: (string)$schedule->getOrganisation(),
				name: (string)($schedule->getObject()['name'] ?? '')
			),
			runAt: $fireAt,
			actor: $runAs,
			clock: $this->clock()
		);
		$this->mark(schedule: $schedule, timerId: $timerId);
	}//end arm()

	/**
	 * Record the armed timer as this clock's owner.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $timerId The armed timer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function mark(ObjectEntity $schedule, string $timerId): void;

	/**
	 * Clear this clock's marker on the stored schedule.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	abstract protected function clear(ObjectEntity $schedule): void;

	/**
	 * Take the clock back: marker first, timer second.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $reason Why, recorded on the timer's ledger.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function retire(ObjectEntity $schedule, string $reason): void {
		$this->clear(schedule: $schedule);
		$this->timers->cancel(scheduleUuid: (string)$schedule->getUuid(), reason: 'Hermiq took the ' . $this->clock() . ' clock back: ' . $reason . '.');

		// The cleared marker lives on the object the caller holds as well, so a
		// follow-up arm in the same pass sees the schedule as unmarked.
		$data = $schedule->getObject();
		$data[$this->markerField()] = '';
		$schedule->setObject($data);
	}//end retire()

	/**
	 * A stored date-time as a moment, or null when it is empty or not one.
	 *
	 * @param string $value The stored value.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function moment(string $value): ?DateTimeImmutable {
		if (trim($value) === '') {
			return null;
		}

		try {
			return new DateTimeImmutable(trim($value));
		} catch (Throwable) {
			return null;
		}
	}//end moment()

	/**
	 * The timer the schedule names as this clock's owner, or ''.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function marker(ObjectEntity $schedule): string {
		return trim((string)($schedule->getObject()[$this->markerField()] ?? ''));
	}//end marker()
}//end class
