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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arms, keeps, re-arms and retires the one-shot timers of once schedules.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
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
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes and clears the `engineTimerId` marker.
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
	 */
	private function outcomeOf(ObjectEntity $schedule, ScheduleFlowBridge $identities, DateTimeImmutable $now): string {
		$data = $schedule->getObject();
		if ((string)($data['kind'] ?? '') !== 'once' && trim((string)($data['engineTimerId'] ?? '')) === '') {
			// Neither a once schedule nor one that still carries a timer.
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
	 */
	public function armReason(ObjectEntity $schedule, ?string $runAs, DateTimeImmutable $now): ?string {
		$runAt = $this->runAt(schedule: $schedule);
		$reasons = [
			'runAt has passed; the local dispatcher fires it on its next tick' => ($runAt !== null && $runAt <= $now),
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
	 */
	private function holdReason(ObjectEntity $schedule, ?string $runAs): ?string {
		$data = $schedule->getObject();
		$reasons = [
			'not a once schedule' => ((string)($data['kind'] ?? '') !== 'once'),
			'the schedule is disabled' => (($data['enabled'] ?? false) !== true),
			'the schedule has no organisation' => (trim((string)($schedule->getOrganisation() ?? '')) === ''),
			'runAt is not a moment' => ($this->runAt(schedule: $schedule) === null),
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
	 */
	private function held(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): string {
		$reason = $this->holdReason(schedule: $schedule, runAs: $held->runAs) ?? $this->firingReason(schedule: $schedule, held: $held, now: $now);
		if ($reason === null) {
			return 'kept';
		}

		$this->retire(schedule: $schedule, reason: $reason);
		if ($reason !== 'runAt moved') {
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
	 */
	private function firingReason(ObjectEntity $schedule, OnceTimerHold $held, DateTimeImmutable $now): ?string {
		$fireAt = $this->timers->armedFireAt(timerUuid: $held->timerId);
		$runAt = $this->runAt(schedule: $schedule);
		if ($fireAt === null || $runAt === null) {
			return 'its timer is no longer armed';
		}

		$reasons = [
			'runAt moved' => ($fireAt->getTimestamp() !== $runAt->getTimestamp()),
			'the engine did not fire its timer within an hour of runAt' => ($runAt < $now->modify(self::FIRE_GRACE)),
		];

		return array_key_first(array_filter($reasons));
	}//end firingReason()

	/**
	 * Arm a taken-back schedule again at its moved runAt, when it still may.
	 *
	 * @param ObjectEntity $schedule The schedule, its marker already cleared.
	 * @param string|null $runAs The identity its run acts as.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string rearmed or retired.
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
	 */
	private function arm(ObjectEntity $schedule, string $runAs): void {
		$runAt = $this->runAt(schedule: $schedule);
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
	 * The schedule's runAt as a moment, or null when it is not one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return DateTimeImmutable|null
	 */
	private function runAt(ObjectEntity $schedule): ?DateTimeImmutable {
		$value = trim((string)($schedule->getObject()['runAt'] ?? ''));
		if ($value === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (Throwable) {
			return null;
		}
	}//end runAt()
}//end class
