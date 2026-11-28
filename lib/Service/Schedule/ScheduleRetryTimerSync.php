<?php

/**
 * Hermiq ScheduleRetryTimerSync.
 *
 * Moves a flow-delegated schedule's retry backoff onto OpenRegister's
 * one-shot timer (schedules-onto-engine-triggers task 2.4). A schedule whose
 * occurrences the engine already fires (`engineFlowId`) and that carries an
 * open retry sequence gets one timer at `retryState.nextAttemptAt` and
 * records its uuid as `engineRetryTimerId`. From then on the timer's firing
 * runs the retry attempt (`ScheduleTimerFiredListener` re-enters
 * `ScheduleService::runNow()`, which reads the open `retryState` and runs it
 * as the next attempt), and the app-local dispatcher no longer selects the
 * schedule as due by `nextAttemptAt`.
 *
 * The retry bookkeeping itself stays hermiq's: `runNow()` still records the
 * attempt, computes the next backoff, closes the sequence on success and
 * dead-letters it on exhaustion. Only the clock moves.
 *
 * The hand-over (marker first, timer second; follow, keep or retire) is
 * TimerClockSync's, shared with the occurrence clock. A fired timer is
 * followed by the next one while the sequence is still open with a future
 * `nextAttemptAt`; otherwise the retry returns to the local tick, which never
 * drops an open retry sequence.
 *
 * Only a flow-delegated schedule without an occurrence timer (`engineTimerId`)
 * gets a retry timer: OpenRegister cancels timers per subject, so a schedule
 * holding both would lose one when the other is taken back.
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
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use OCA\OpenRegister\Db\ObjectEntity;
use Throwable;

/**
 * The retry clock of a flow-delegated schedule.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */
class ScheduleRetryTimerSync extends TimerClockSync {

	/**
	 * The retry timer's marker.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function markerField(): string {
		return 'engineRetryTimerId';
	}//end markerField()

	/**
	 * The retry clock.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function clock(): string {
		return ScheduleOnceTimer::CLOCK_RETRY;
	}//end clock()

	/**
	 * Whether the schedule has an open retry sequence.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function concerns(ObjectEntity $schedule): bool {
		return $this->fireAt(schedule: $schedule) !== null;
	}//end concerns()

	/**
	 * Why a schedule cannot keep a retry timer, or null when it can. The first
	 * failing check names the reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		$data = $schedule->getObject();
		$reasons = [
			'no open retry sequence' => ($this->concerns(schedule: $schedule) === false),
			'the schedule is not delegated to an engine flow' => (trim((string)($data['engineFlowId'] ?? '')) === ''),
			'an occurrence timer holds the schedule' => (trim((string)($data['engineTimerId'] ?? '')) !== ''),
			'the schedule is disabled' => (($data['enabled'] ?? false) !== true),
			'the schedule has no organisation' => (trim((string)($schedule->getOrganisation() ?? '')) === ''),
			'no live acting identity resolves' => ($runAs === null),
		];

		return array_key_first(array_filter($reasons));
	}//end holdReason()

	/**
	 * A due attempt is the local tick's to run on this very tick.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function pendingReason(ObjectEntity $schedule, DateTimeImmutable $now): ?string {
		$nextAttemptAt = $this->fireAt(schedule: $schedule);
		if ($nextAttemptAt !== null && $nextAttemptAt <= $now) {
			return 'the next attempt is due; the local dispatcher runs it on this tick';
		}

		return null;
	}//end pendingReason()

	/**
	 * A fired retry timer is followed by the next attempt's while the
	 * sequence is still open with a future attempt.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function unarmedReason(ObjectEntity $schedule): string {
		return self::REASON_FOLLOW;
	}//end unarmedReason()

	/**
	 * The open retry sequence's next attempt as a moment, or null when there
	 * is no open sequence or its moment is not one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function fireAt(ObjectEntity $schedule): ?DateTimeImmutable {
		$retryState = (new ScheduleRecordNormaliser())->normaliseRetryState(raw: ($schedule->getObject()['retryState'] ?? null));
		if ($retryState === null) {
			return null;
		}

		try {
			return new DateTimeImmutable($retryState['nextAttemptAt']);
		} catch (Throwable) {
			return null;
		}
	}//end fireAt()

	/**
	 * The moment's name in a reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function momentLabel(ObjectEntity $schedule): string {
		return 'the next attempt';
	}//end momentLabel()

	/**
	 * Record the retry timer.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $timerId The armed timer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function mark(ObjectEntity $schedule, string $timerId): void {
		$this->scheduleService->markEngineRetryTimer(schedule: $schedule, timerId: $timerId);
	}//end mark()

	/**
	 * Clear the retry timer's marker.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	protected function clear(ObjectEntity $schedule): void {
		$this->scheduleService->clearEngineRetryTimer(schedule: $schedule);
	}//end clear()
}//end class
