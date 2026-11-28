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
 * The hand-over itself (marker first, timer second; follow, keep or retire)
 * is TimerClockSync's, shared with the retry clock. The local dispatcher takes a once schedule back when it is disabled, edited away from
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
 * The occurrence clock of once schedules and of intervals no cron expresses.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
 */
class ScheduleOnceTimerSync extends TimerClockSync {

	/**
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes and clears the `engineTimerId` marker.
	 * @param ScheduleOnceTimer $timers The OpenRegister timer surface.
	 * @param ScheduleCadenceMapper $cadence Tells an interval a mirror flow carries from one it cannot.
	 * @param LoggerInterface $logger Sync diagnostics.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function __construct(
		ScheduleServiceInterface $scheduleService,
		ScheduleOnceTimer $timers,
		private readonly ScheduleCadenceMapper $cadence,
		LoggerInterface $logger,
	) {
		parent::__construct(scheduleService: $scheduleService, timers: $timers, logger: $logger);
	}//end __construct()

	/**
	 * The occurrence timer's marker.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	protected function markerField(): string {
		return 'engineTimerId';
	}//end markerField()

	/**
	 * The occurrence clock.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	protected function clock(): string {
		return ScheduleOnceTimer::CLOCK_OCCURRENCE;
	}//end clock()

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
	protected function concerns(ObjectEntity $schedule): bool {
		if ((string)($schedule->getObject()['kind'] ?? '') === 'once') {
			return true;
		}

		return $this->isInterval(schedule: $schedule) === true && $this->cadence->mappedCron(schedule: $schedule) === null;
	}//end concerns()

	/**
	 * Why a schedule cannot stay on an occurrence timer, or null when it can.
	 * The first failing check names the reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	protected function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		$data = $schedule->getObject();
		$reasons = [
			'neither a once schedule nor an interval without a cron form' => ($this->concerns(schedule: $schedule) === false),
			'the schedule is disabled' => (($data['enabled'] ?? false) !== true),
			'the schedule has no organisation' => (trim((string)($schedule->getOrganisation() ?? '')) === ''),
			$this->momentLabel(schedule: $schedule) . ' is not a moment' => ($this->fireAt(schedule: $schedule) === null),
			'no live acting identity resolves' => ($runAs === null),
		];

		return array_key_first(array_filter($reasons));
	}//end holdReason()

	/**
	 * A passed moment is the local tick's to fire, and an open retry sequence
	 * stays on the local dispatcher.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	protected function pendingReason(ObjectEntity $schedule, DateTimeImmutable $now): ?string {
		$fireAt = $this->fireAt(schedule: $schedule);
		$reasons = [
			$this->momentLabel(schedule: $schedule) . ' has passed; the local dispatcher fires it on its next tick' => ($fireAt !== null && $fireAt <= $now),
			'an open retry sequence stays on the local dispatcher' => (($schedule->getObject()['retryState'] ?? null) !== null),
		];

		return array_key_first(array_filter($reasons));
	}//end pendingReason()

	/**
	 * A fired interval link is followed by the next (re-arming refuses when
	 * nextRun did not move into the future); a once timer that is gone while
	 * the schedule is still enabled hands the clock back.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	protected function unarmedReason(ObjectEntity $schedule): string {
		if ($this->isInterval(schedule: $schedule) === true) {
			return self::REASON_FOLLOW;
		}

		return 'its timer is no longer armed';
	}//end unarmedReason()

	/**
	 * The moment the timer fires at: an interval's `nextRun`, a once schedule's `runAt`.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 */
	protected function fireAt(ObjectEntity $schedule): ?DateTimeImmutable {
		$value = trim((string)($schedule->getObject()[$this->momentLabel(schedule: $schedule)] ?? ''));
		if ($value === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (Throwable) {
			return null;
		}
	}//end fireAt()

	/**
	 * The field that holds the moment: `nextRun` for an interval, `runAt` otherwise.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	protected function momentLabel(ObjectEntity $schedule): string {
		if ($this->isInterval(schedule: $schedule) === true) {
			return 'nextRun';
		}

		return 'runAt';
	}//end momentLabel()

	/**
	 * Record the occurrence timer.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $timerId The armed timer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	protected function mark(ObjectEntity $schedule, string $timerId): void {
		$this->scheduleService->markEngineTimer(schedule: $schedule, timerId: $timerId);
	}//end mark()

	/**
	 * Clear the occurrence timer's marker.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	protected function clear(ObjectEntity $schedule): void {
		$this->scheduleService->clearEngineTimer(schedule: $schedule);
	}//end clear()

	/**
	 * Whether the schedule is an interval schedule.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	private function isInterval(ObjectEntity $schedule): bool {
		return (string)($schedule->getObject()['kind'] ?? '') === 'interval';
	}//end isInterval()
}//end class
