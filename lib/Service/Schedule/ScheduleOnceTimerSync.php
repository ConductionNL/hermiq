<?php

/**
 * Hermiq ScheduleOnceTimerSync.
 *
 * Keeps each once schedule's one-shot OpenRegister timer in step with the
 * schedule (schedules-onto-engine-triggers task 2.1). A future, enabled once
 * schedule gets one timer at its `runAt` and carries the timer's uuid as
 * `engineTimerId`; from then on the timer's firing runs it
 * (`ScheduleTimerFiredListener` re-enters `ScheduleService::runNow()`, so the
 * kill switch, budget, approval, retry, delivery and audit all still apply)
 * and the app-local dispatcher stops selecting it by nextRun.
 *
 * The clock has one owner at every moment. Taking it back always clears the
 * marker FIRST and cancels the timer second: a crash in between leaves a
 * timer whose firing the listener refuses, never a double clock. The local
 * dispatcher takes a once schedule back when it is disabled, edited away from
 * `once`, loses its organisation or acting identity, when its timer is no
 * longer armed while the schedule is still enabled (a firing that did not
 * consume it, or a timer cancelled in OpenRegister), and when the engine has
 * not fired an armed timer within an hour of `runAt` (no timer worker runs).
 * A moved `runAt` re-arms.
 *
 * An interval schedule whose interval has no 5-field cron form (90 minutes,
 * say, which no mirror flow can carry) rides the same timer as a re-arm
 * chain (task 2.3): its timer fires at the schedule's `nextRun`, the firing
 * runs it through `runNow()`, which moves `nextRun` one interval on, and the
 * next pass arms the following link at the new `nextRun`. A link whose
 * `nextRun` did not move into the future (a firing that ran nothing) hands
 * the clock back to the local tick, which fires the overdue occurrence.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arms, keeps, re-arms and retires the one-shot timers of once schedules
 * and of intervals no cron expresses.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
 */
class ScheduleOnceTimerSync {

	/**
	 * How long past `runAt` an armed, unfired timer is trusted before the
	 * local dispatcher takes the occurrence back.
	 *
	 * @var string
	 */
	public const FIRE_GRACE = '-1 hour';

	/**
	 * The reason a timer that no longer fits is replaced by a new one, not
	 * handed back: its fire moment moved, or an interval's link fired.
	 *
	 * @var string
	 */
	private const REASON_MOVED = 'its fire moment moved';

	/**
	 * The reason an interval's fired link is followed by the next one.
	 *
	 * @var string
	 */
	private const REASON_LINK_FIRED = 'its interval link fired';

	/**
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes and clears the `engineTimerId` marker.
	 * @param ScheduleOnceTimer $timers The OpenRegister timer surface.
	 * @param ScheduleCadenceMapper $cadence Tells an interval a mirror flow carries from one it cannot.
	 * @param LoggerInterface $logger Sync diagnostics.
	 */
	public function __construct(
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly ScheduleOnceTimer $timers,
		private readonly ScheduleCadenceMapper $cadence,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Bring every once schedule's timer in step, once. Idempotent; one bad
	 * schedule never blocks the rest. Called from the mirror-flow sync pass
	 * with every schedule it read (not only the once ones: a schedule edited
	 * away from `once` must still lose its marker), so the schedules are read
	 * once per tick.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass read.
	 * @param ScheduleFlowBridge $identities Resolves the identity a run acts as
	 *                                       (the resolution the mirrors use).
	 * @param DateTimeImmutable $now The pass clock.
	 *
	 * @return array{armed:int,kept:int,rearmed:int,retired:int,skipped:int,failed:int} What the pass did.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function syncSchedules(array $schedules, ScheduleFlowBridge $identities, DateTimeImmutable $now): array {
		$stats = ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];
		if ($this->timers->isAvailable() === false) {
			// No timer surface: every once schedule stays on the local tick.
			return $stats;
		}

		foreach (array_filter($schedules, static fn (mixed $schedule): bool => $schedule instanceof ObjectEntity) as $schedule) {
			$stats[$this->outcomeOf(schedule: $schedule, identities: $identities, now: $now)]++;
		}

		return $stats;
	}//end syncSchedules()

	/**
	 * One schedule's outcome in the pass; a failure is logged and counted, never thrown.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param ScheduleFlowBridge $identities Resolves the identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string The outcome.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function outcomeOf(ObjectEntity $schedule, ScheduleFlowBridge $identities, DateTimeImmutable $now): string {
		if ($this->timedShape(schedule: $schedule) === false && trim((string)($schedule->getObject()['engineTimerId'] ?? '')) === '') {
			// Not a shape a timer times, and no timer left to take back.
			return 'skipped';
		}

		try {
			return $this->syncOne(schedule: $schedule, runAs: $identities->resolveRunAs(schedule: $schedule), now: $now);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('[hermiq] Once schedule timer sync failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
			return 'failed';
		}
	}//end outcomeOf()

	/**
	 * Sync one schedule: arm, keep, re-arm, retire, or leave alone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of armed|kept|rearmed|retired|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function syncOne(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): string {
		$timerId = trim((string)($schedule->getObject()['engineTimerId'] ?? ''));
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
	 * Why this schedule cannot wait on a timer now, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null The reason it stays local, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	public function armReason(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): ?string {
		$fireAt = $this->fireAt(schedule: $schedule);
		$reasons = [
			$this->momentField(schedule: $schedule) . ' has passed; the local dispatcher fires it on its next tick' => ($fireAt !== null && $fireAt <= $now),
			'an open retry sequence stays on the local dispatcher' => (($schedule->getObject()['retryState'] ?? null) !== null),
		];

		return $this->holdReason(schedule: $schedule, runAs: $runAs) ?? array_key_first(array_filter($reasons));
	}//end armReason()

	/**
	 * Why a delegated schedule cannot stay on its timer, or null when it can,
	 * judged on the schedule alone. The first failing check names the reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		$data = $schedule->getObject();
		$reasons = [
			'neither a once schedule nor an interval without a cron form' => ($this->timedShape(schedule: $schedule) === false),
			'the schedule is disabled' => (($data['enabled'] ?? false) !== true),
			'the schedule has no organisation' => (trim((string)($schedule->getOrganisation() ?? '')) === ''),
			$this->momentField(schedule: $schedule) . ' is not a moment' => ($this->fireAt(schedule: $schedule) === null),
			'no live acting identity resolves' => ($runAs === null),
		];

		return array_key_first(array_filter($reasons));
	}//end holdReason()

	/**
	 * Keep, re-arm or retire a schedule that carries a timer.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param OnceTimerHold $held The timer it names and the identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of kept|rearmed|retired.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function held(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): string {
		$reason = $this->holdReason(schedule: $schedule, runAs: $held->runAs) ?? $this->firingReason(schedule: $schedule, held: $held, now: $now);
		if ($reason === null) {
			return 'kept';
		}

		$this->retire(schedule: $schedule, reason: $reason);
		if ($reason !== self::REASON_MOVED && $reason !== self::REASON_LINK_FIRED) {
			return 'retired';
		}

		return $this->rearm(schedule: $schedule, runAs: $held->runAs, now: $now);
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
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function firingReason(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): ?string {
		$armedAt = $this->timers->armedFireAt(timerUuid: $held->timerId);
		$fireAt = $this->fireAt(schedule: $schedule);
		if ($armedAt === null && $this->isInterval(schedule: $schedule) === true) {
			// The link fired (or was cancelled): follow it with the next one,
			// which re-arming refuses when nextRun did not move into the future.
			return self::REASON_LINK_FIRED;
		}

		if ($armedAt === null || $fireAt === null) {
			return 'its timer is no longer armed';
		}

		$reasons = [
			self::REASON_MOVED => ($armedAt->getTimestamp() !== $fireAt->getTimestamp()),
			'the engine did not fire its timer within an hour of ' . $this->momentField(schedule: $schedule) => ($fireAt < $now->modify(self::FIRE_GRACE)),
		];

		return array_key_first(array_filter($reasons));
	}//end firingReason()

	/**
	 * Arm a taken-back schedule again at its moved fire moment, or arm an
	 * interval's next link, when it still may.
	 *
	 * @param ObjectEntity $schedule The schedule, its marker already cleared.
	 * @param string|null $runAs The identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string rearmed or retired.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function rearm(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): string {
		if ($runAs === null || $this->armReason(schedule: $schedule, runAs: $runAs, now: $now) !== null) {
			return 'retired';
		}

		$this->arm(schedule: $schedule, runAs: $runAs);
		return 'rearmed';
	}//end rearm()

	/**
	 * Arm the schedule's timer, then record it on the schedule.
	 *
	 * @param ObjectEntity $schedule The eligible schedule.
	 * @param string $runAs The identity its run acts as (the arming identity).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function arm(ObjectEntity $schedule, string $runAs): void {
		$runAt = $this->fireAt(schedule: $schedule);
		if ($runAt === null) {
			return;
		}

		$timerId = $this->timers->arm(
			schedule: new OnceTimerSubject(
				uuid: (string)$schedule->getUuid(),
				organisation: (string)$schedule->getOrganisation(),
				name: (string)($schedule->getObject()['name'] ?? '')
			),
			runAt: $runAt,
			actor: $runAs
		);
		$this->scheduleService->markEngineTimer(schedule: $schedule, timerId: $timerId);
	}//end arm()

	/**
	 * Take the clock back: marker first, timer second.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $reason Why, recorded on the timer's ledger.
	 *
	 * @return void
	 */
	private function retire(ObjectEntity $schedule, string $reason): void {
		$this->scheduleService->clearEngineTimer(schedule: $schedule);
		$this->timers->cancel(scheduleUuid: (string)$schedule->getUuid(), reason: 'Hermiq took the schedule back: ' . $reason . '.');

		// The cleared marker lives on the object the caller holds as well, so a
		// re-arm in the same pass sees the schedule as unmarked.
		$data = $schedule->getObject();
		$data['engineTimerId'] = '';
		$schedule->setObject($data);
	}//end retire()

	/**
	 * Whether a timer times this schedule's shape: a once schedule, or an
	 * interval no 5-field cron expresses (an expressible one is a mirror flow).
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function timedShape(ObjectEntity $schedule): bool {
		if ((string)($schedule->getObject()['kind'] ?? '') === 'once') {
			return true;
		}

		return $this->isInterval(schedule: $schedule) === true && $this->cadence->mappedCron(schedule: $schedule) === null;
	}//end timedShape()

	/**
	 * Whether the schedule is an interval schedule.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function isInterval(ObjectEntity $schedule): bool {
		return (string)($schedule->getObject()['kind'] ?? '') === 'interval';
	}//end isInterval()

	/**
	 * The field that holds the moment the timer fires at: an interval's
	 * `nextRun`, a once schedule's `runAt`.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function momentField(ObjectEntity $schedule): string {
		if ($this->isInterval(schedule: $schedule) === true) {
			return 'nextRun';
		}

		return 'runAt';
	}//end momentField()

	/**
	 * The moment the schedule's timer fires at, or null when it is not one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	private function fireAt(ObjectEntity $schedule): ?DateTimeImmutable {
		$value = trim((string)($schedule->getObject()[$this->momentField(schedule: $schedule)] ?? ''));
		if ($value === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (Throwable) {
			return null;
		}
	}//end fireAt()
}//end class
