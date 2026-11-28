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
use DateTimeZone;
use OCA\Hermiq\Service\ScheduleService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arms, keeps, re-arms and retires the one-shot timers of once schedules.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleOnceTimerSync {

	/**
	 * OpenRegister register slug that holds hermiq schedule objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for schedule objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'schedule';

	/**
	 * How many schedules one pass reads.
	 *
	 * @var int
	 */
	private const LOAD_LIMIT = 1000;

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
	 * @param ObjectService $objectService Reads the once schedules.
	 * @param ScheduleService $scheduleService Writes and clears the `engineTimerId` marker.
	 * @param ScheduleOnceTimer $timers The OpenRegister timer surface.
	 * @param ScheduleFlowBridge $bridge Resolves the identity a run acts as (the same resolution the mirrors use).
	 * @param LoggerInterface $logger Sync diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ScheduleService $scheduleService,
		private readonly ScheduleOnceTimer $timers,
		private readonly ScheduleFlowBridge $bridge,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Bring every once schedule's timer in step, once. Idempotent; one bad
	 * schedule never blocks the rest.
	 *
	 * @param DateTimeImmutable|null $now The clock; null reads the real one.
	 *
	 * @return array{armed:int,kept:int,rearmed:int,retired:int,skipped:int,failed:int} What the pass did.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function syncAll(?DateTimeImmutable $now = null): array {
		$stats = ['armed' => 0, 'kept' => 0, 'rearmed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];
		if ($this->timers->isAvailable() === false) {
			// No timer surface: every once schedule stays on the local tick.
			return $stats;
		}

		$now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
		foreach ($this->loadSchedules() as $schedule) {
			if (($schedule instanceof ObjectEntity) === true) {
				$stats[$this->syncOutcome(schedule: $schedule, now: $now)]++;
			}
		}

		return $stats;
	}//end syncAll()

	/**
	 * Sync one schedule; a failure is logged and counted, never thrown.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string The outcome.
	 */
	private function syncOutcome(ObjectEntity $schedule, DateTimeImmutable $now): string {
		try {
			return $this->syncOne(schedule: $schedule, now: $now);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('[hermiq] Once schedule timer sync failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
			return 'failed';
		}
	}//end syncOutcome()

	/**
	 * Sync one schedule: arm, keep, re-arm, retire, or leave alone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of armed|kept|rearmed|retired|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function syncOne(ObjectEntity $schedule, DateTimeImmutable $now): string {
		$timerId = trim((string)($schedule->getObject()['engineTimerId'] ?? ''));
		if ($timerId === '') {
			if ($this->armReason(schedule: $schedule, now: $now) !== null) {
				return 'skipped';
			}

			$this->arm(schedule: $schedule);
			return 'armed';
		}

		return $this->held(schedule: $schedule, timerId: $timerId, now: $now);
	}//end syncOne()

	/**
	 * Why this schedule cannot wait on a timer now, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string|null The reason it stays local, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function armReason(ObjectEntity $schedule, DateTimeImmutable $now): ?string {
		$reason = $this->holdReason(schedule: $schedule);
		if ($reason !== null) {
			return $reason;
		}

		$runAt = $this->runAt(schedule: $schedule);
		if ($runAt === null || $runAt <= $now) {
			return 'runAt has passed; the local dispatcher fires it on its next tick';
		}

		if (($schedule->getObject()['retryState'] ?? null) !== null) {
			return 'an open retry sequence stays on the local dispatcher';
		}

		return null;
	}//end armReason()

	/**
	 * Why a delegated schedule cannot stay on its timer, or null when it can,
	 * judged on the schedule alone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null
	 */
	private function holdReason(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();
		if ((string)($data['kind'] ?? '') !== 'once') {
			return 'not a once schedule';
		}

		if (($data['enabled'] ?? false) !== true) {
			return 'the schedule is disabled';
		}

		if (trim((string)($schedule->getOrganisation() ?? '')) === '') {
			return 'the schedule has no organisation';
		}

		if ($this->runAt(schedule: $schedule) === null) {
			return 'runAt is not a moment';
		}

		if ($this->bridge->resolveRunAs(schedule: $schedule) === null) {
			return 'no live acting identity resolves';
		}

		return null;
	}//end holdReason()

	/**
	 * Keep, re-arm or retire a schedule that carries a timer.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $timerId The timer it names.
	 * @param DateTimeImmutable $now The clock.
	 *
	 * @return string One of kept|rearmed|retired.
	 */
	private function held(ObjectEntity $schedule, string $timerId, DateTimeImmutable $now): string {
		$reason = $this->holdReason(schedule: $schedule);
		$fireAt = $this->timers->armedFireAt(timerUuid: $timerId);
		$runAt = $this->runAt(schedule: $schedule);
		if ($reason === null && $fireAt === null) {
			$reason = 'its timer is no longer armed';
		}

		if ($reason !== null || $fireAt === null || $runAt === null) {
			$this->retire(schedule: $schedule, reason: (string)$reason);
			return 'retired';
		}

		if ($fireAt->getTimestamp() !== $runAt->getTimestamp()) {
			$this->retire(schedule: $schedule, reason: 'runAt moved');
			if ($this->armReason(schedule: $schedule, now: $now) !== null) {
				return 'retired';
			}

			$this->arm(schedule: $schedule);
			return 'rearmed';
		}

		if ($runAt < $now->modify(self::FIRE_GRACE)) {
			$this->retire(schedule: $schedule, reason: 'the engine did not fire its timer within an hour of runAt');
			return 'retired';
		}

		return 'kept';
	}//end held()

	/**
	 * Arm the schedule's timer, then record it on the schedule.
	 *
	 * @param ObjectEntity $schedule The eligible schedule.
	 *
	 * @return void
	 */
	private function arm(ObjectEntity $schedule): void {
		$data = $schedule->getObject();
		$runAt = $this->runAt(schedule: $schedule);
		if ($runAt === null) {
			return;
		}

		$timerId = $this->timers->arm(
			schedule: new OnceTimerSubject(
				uuid: (string)$schedule->getUuid(),
				organisation: (string)$schedule->getOrganisation(),
				name: (string)($data['name'] ?? '')
			),
			runAt: $runAt,
			actor: (string)$this->bridge->resolveRunAs(schedule: $schedule)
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
	 * The schedule's runAt as a UTC moment, or null when it is not one.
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
			return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
		} catch (Throwable) {
			return null;
		}
	}//end runAt()

	/**
	 * Every schedule, system-wide (not only the once ones: a schedule edited
	 * away from `once` must still lose its marker); a read failure is logged
	 * and reads as none.
	 *
	 * @return array<int, mixed>
	 */
	private function loadSchedules(): array {
		try {
			return $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::SCHEMA_SLUG)
				->findAll(config: ['limit' => self::LOAD_LIMIT], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error('[hermiq] Once schedule timer sync could not load schedules: ' . $e->getMessage(), ['exception' => $e]);
			return [];
		}
	}//end loadSchedules()
}//end class
