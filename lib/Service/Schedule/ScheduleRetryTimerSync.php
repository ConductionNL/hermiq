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
 * The clock has one owner at every moment. Taking it back clears the marker
 * FIRST and cancels the timer second, so a crash in between leaves a timer
 * whose firing the listener refuses, never a double clock. A fired timer is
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
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arms, keeps, follows and retires the retry timer of a flow-delegated schedule.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */
class ScheduleRetryTimerSync {

	/**
	 * The reason a retry timer is replaced by a new one rather than handed
	 * back: the attempt moment moved, or the timer fired.
	 *
	 * @var array<int, string>
	 */
	private const FOLLOW_REASONS = ['the next attempt moved', 'its retry timer is no longer armed'];

	/**
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes and clears the `engineRetryTimerId` marker.
	 * @param ScheduleOnceTimer $timers The OpenRegister timer surface.
	 * @param LoggerInterface $logger Sync diagnostics.
	 */
	public function __construct(
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly ScheduleOnceTimer $timers,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Bring every delegated schedule's retry timer in step, once. Idempotent;
	 * one bad schedule never blocks the rest. Called from the mirror-flow
	 * sync pass with every schedule it read.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass read.
	 * @param ScheduleFlowBridge $identities Resolves the identity a run acts as.
	 * @param DateTimeImmutable $now The pass clock.
	 *
	 * @return array{armed:int,kept:int,rearmed:int,retired:int,skipped:int,failed:int} What the pass did.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function syncSchedules(array $schedules, ScheduleFlowBridge $identities, DateTimeImmutable $now): array {
		$stats = ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];
		if ($this->timers->isAvailable() === false) {
			// No timer surface: every retry stays on the local tick.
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
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function outcomeOf(ObjectEntity $schedule, ScheduleFlowBridge $identities, DateTimeImmutable $now): string {
		if ($this->nextAttemptAt(schedule: $schedule) === null && $this->marker(schedule: $schedule) === '') {
			// No open retry and no retry timer left to take back.
			return 'skipped';
		}

		try {
			return $this->syncOne(schedule: $schedule, runAs: $identities->resolveRunAs(schedule: $schedule), now: $now);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('[hermiq] Retry timer sync failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
			return 'failed';
		}
	}//end outcomeOf()

	/**
	 * Sync one schedule: arm, keep, follow, retire, or leave alone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of armed|kept|rearmed|retired|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function syncOne(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): string {
		$timerId = $this->marker(schedule: $schedule);
		if ($timerId !== '') {
			return $this->held(schedule: $schedule, held: new OnceTimerHold(timerId: $timerId, runAs: $runAs), now: $now);
		}

		if ($this->armReason(schedule: $schedule, runAs: $runAs, now: $now) !== null) {
			return 'skipped';
		}

		$this->arm(schedule: $schedule, runAs: (string)$runAs);
		return 'armed';
	}//end syncOne()

	/**
	 * Why this schedule's retry cannot wait on a timer now, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null The reason the retry stays local, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function armReason(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): ?string {
		$nextAttemptAt = $this->nextAttemptAt(schedule: $schedule);
		$reason = $this->holdReason(schedule: $schedule, runAs: $runAs);
		if ($reason === null && $nextAttemptAt !== null && $nextAttemptAt <= $now) {
			return 'the next attempt is due; the local dispatcher runs it on this tick';
		}

		return $reason;
	}//end armReason()

	/**
	 * Why a schedule cannot keep a retry timer, or null when it can, judged on
	 * the schedule alone. The first failing check names the reason.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		$data = $schedule->getObject();
		$reasons = [
			'no open retry sequence' => ($this->nextAttemptAt(schedule: $schedule) === null),
			'the schedule is not delegated to an engine flow' => (trim((string)($data['engineFlowId'] ?? '')) === ''),
			'an occurrence timer holds the schedule' => (trim((string)($data['engineTimerId'] ?? '')) !== ''),
			'the schedule is disabled' => (($data['enabled'] ?? false) !== true),
			'the schedule has no organisation' => (trim((string)($schedule->getOrganisation() ?? '')) === ''),
			'no live acting identity resolves' => ($runAs === null),
		];

		return array_key_first(array_filter($reasons));
	}//end holdReason()

	/**
	 * Keep, follow or retire a schedule that carries a retry timer.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param OnceTimerHold $held The timer it names and the identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of kept|rearmed|retired.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function held(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): string {
		$reason = $this->holdReason(schedule: $schedule, runAs: $held->runAs) ?? $this->firingReason(schedule: $schedule, held: $held, now: $now);
		if ($reason === null) {
			return 'kept';
		}

		$this->retire(schedule: $schedule, reason: $reason);
		if (in_array($reason, self::FOLLOW_REASONS, true) === false
			|| $this->armReason(schedule: $schedule, runAs: $held->runAs, now: $now) !== null
		) {
			return 'retired';
		}

		$this->arm(schedule: $schedule, runAs: (string)$held->runAs);
		return 'rearmed';
	}//end held()

	/**
	 * Why a schedule's retry timer no longer fits it, or null when it does.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param OnceTimerHold $held The timer it names.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function firingReason(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): ?string {
		$armedAt = $this->timers->armedFireAt(timerUuid: $held->timerId);
		$nextAttemptAt = $this->nextAttemptAt(schedule: $schedule);
		if ($armedAt === null || $nextAttemptAt === null) {
			return 'its retry timer is no longer armed';
		}

		$reasons = [
			'the next attempt moved' => ($armedAt->getTimestamp() !== $nextAttemptAt->getTimestamp()),
			'the engine did not fire the retry timer within an hour' => ($nextAttemptAt < $now->modify(ScheduleOnceTimerSync::FIRE_GRACE)),
		];

		return array_key_first(array_filter($reasons));
	}//end firingReason()

	/**
	 * Arm the retry timer at the next attempt, then record it on the schedule.
	 *
	 * @param ObjectEntity $schedule The eligible schedule.
	 * @param string $runAs The identity its run acts as (the arming identity).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function arm(ObjectEntity $schedule, string $runAs): void {
		$nextAttemptAt = $this->nextAttemptAt(schedule: $schedule);
		if ($nextAttemptAt === null) {
			return;
		}

		$timerId = $this->timers->arm(
			schedule: new OnceTimerSubject(
				uuid: (string)$schedule->getUuid(),
				organisation: (string)$schedule->getOrganisation(),
				name: (string)($schedule->getObject()['name'] ?? '')
			),
			runAt: $nextAttemptAt,
			actor: $runAs,
			clock: ScheduleOnceTimer::CLOCK_RETRY
		);
		$this->scheduleService->markEngineRetryTimer(schedule: $schedule, timerId: $timerId);
	}//end arm()

	/**
	 * Take the retry clock back: marker first, timer second.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $reason Why, recorded on the timer's ledger.
	 *
	 * @return void
	 */
	private function retire(ObjectEntity $schedule, string $reason): void {
		$this->scheduleService->clearEngineRetryTimer(schedule: $schedule);
		$this->timers->cancel(scheduleUuid: (string)$schedule->getUuid(), reason: 'Hermiq took the retry back: ' . $reason . '.');

		// The cleared marker lives on the object the caller holds as well, so a
		// follow-up arm in the same pass sees the schedule as unmarked.
		$data = $schedule->getObject();
		$data['engineRetryTimerId'] = '';
		$schedule->setObject($data);
	}//end retire()

	/**
	 * The retry timer the schedule names, or ''.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string
	 */
	private function marker(ObjectEntity $schedule): string {
		return trim((string)($schedule->getObject()['engineRetryTimerId'] ?? ''));
	}//end marker()

	/**
	 * The open retry sequence's next attempt as a moment, or null when there
	 * is no open sequence or its moment is not one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 */
	private function nextAttemptAt(ObjectEntity $schedule): ?DateTimeImmutable {
		$retryState = (new ScheduleRecordNormaliser())->normaliseRetryState(raw: ($schedule->getObject()['retryState'] ?? null));
		if ($retryState === null) {
			return null;
		}

		try {
			return new DateTimeImmutable($retryState['nextAttemptAt']);
		} catch (Throwable) {
			return null;
		}
	}//end nextAttemptAt()
}//end class
