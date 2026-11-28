<?php

/**
 * Hermiq ScheduleTimerFiredListener.
 *
 * Runs a once schedule when the one-shot OpenRegister timer that owns its
 * clock fires (schedules-onto-engine-triggers task 2.1), and an interval no
 * cron expresses when the current link of its timer chain fires (task 2.3:
 * the run moves `nextRun` on and the next sync pass arms the next link). The
 * occurrence goes
 * through `ScheduleService::runNow()`, the same governed path a tick, a
 * "Run now" and the mirror flows' dispatch step use: the kill switch, budget,
 * approval gate, retry, delivery and audit all still apply, and the run
 * commits the schedule's run-state (a once schedule is consumed) before the
 * agent turn starts.
 *
 * A delegated schedule's retry timer (task 2.4, `metadata.hermiq.clock`
 * `retry`) runs the same way: `runNow()` reads the open `retryState` and runs
 * the next attempt; that firing is checked against `engineRetryTimerId`.
 *
 * A firing is refused, without running anything, when it is not hermiq's,
 * when the schedule is gone or disabled, and when the schedule no longer names
 * this timer as its clock (`engineTimerId`): a leftover timer of a re-armed or
 * taken-back schedule must never give it a second clock.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
 * @package  OCA\Hermiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Schedule\ScheduleOnceTimer;
use OCA\OpenRegister\Db\FlowTimer;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\FlowTimerFiredEvent;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the once schedule a fired hermiq timer names.
 *
 * @implements IEventListener<Event>
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleTimerFiredListener implements IEventListener {

	/**
	 * FQN of OpenRegister's timer-fired event, as a string on purpose (the
	 * filinq#988 pattern: registering by name never autoloads a foreign class).
	 *
	 * @var string
	 */
	public const EVENT_TIMER_FIRED = 'OCA\\OpenRegister\\Event\\FlowTimerFiredEvent';

	/**
	 * The firing kind of a timer reaching its fire moment.
	 *
	 * @var string
	 */
	private const KIND_EXPIRY = 'expiry';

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
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService The governed dispatch path (runNow).
	 * @param ObjectService $objectService Loads the schedule.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Handle a fired timer; only a hermiq once-schedule timer is acted on.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function handle(Event $event): void {
		$timer = $this->hermiqTimerOf(event: $event);
		$scheduleId = $this->scheduleIdOf(timer: $timer);
		if ($timer === null || $scheduleId === '') {
			return;
		}

		$timerId = (string)$timer->getUuid();
		$schedule = $this->runnableSchedule(scheduleId: $scheduleId, timerId: $timerId, marker: $this->markerOf(timer: $timer));
		if ($schedule === null) {
			return;
		}

		try {
			$this->scheduleService->runNow(schedule: $schedule);
		} catch (Throwable $e) {
			// The failure is already recorded on the schedule by runNow(), which
			// re-threw it; the timer worker must not stop for it.
			$this->logger->error(
				'[hermiq] Once schedule ' . $scheduleId . ' failed on its timer ' . $timerId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}
	}//end handle()

	/**
	 * The fired timer an expiry firing carries, or null for anything else.
	 *
	 * Routed by the event NAME at registration; an OpenRegister without the
	 * timer surface never dispatches it, so the instanceof never autoloads.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return FlowTimer|null
	 */
	private function hermiqTimerOf(Event $event): ?FlowTimer {
		if (($event instanceof FlowTimerFiredEvent) === false || $event->getKind() !== self::KIND_EXPIRY) {
			return null;
		}

		$timer = $event->getTimer();
		if (($timer instanceof FlowTimer) === false) {
			return null;
		}

		return $timer;
	}//end hermiqTimerOf()


	/**
	 * The schedule to run, or null (logged) when this firing must not run it.
	 *
	 * @param string $scheduleId The schedule the timer names.
	 * @param string $timerId The fired timer.
	 * @param string $marker The schedule field that names the timer owning this clock.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function runnableSchedule(string $scheduleId, string $timerId, string $marker): ?ObjectEntity {
		$schedule = $this->loadSchedule(scheduleId: $scheduleId);
		$data = $schedule?->getObject() ?? [];
		$refusal = array_key_first(
			array_filter(
				[
					'which no longer exists' => ($schedule === null),
					'which no longer waits on it' => ($timerId === '' || trim((string)($data[$marker] ?? '')) !== $timerId),
					'which is disabled' => (($data['enabled'] ?? false) !== true),
				]
			)
		);
		if ($refusal !== null) {
			$this->logger->info('[hermiq] Timer ' . $timerId . ' fired for schedule ' . $scheduleId . ', ' . $refusal . '; nothing ran.');
			return null;
		}

		return $schedule;
	}//end runnableSchedule()

	/**
	 * The schedule field that names the timer owning the fired clock: a retry
	 * timer is held by `engineRetryTimerId`, every other hermiq timer (and one
	 * armed before the clock key existed) by `engineTimerId`.
	 *
	 * @param FlowTimer $timer The fired timer.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function markerOf(FlowTimer $timer): string {
		$metadata = $timer->getMetadata();
		if (is_array($metadata['hermiq'] ?? null) === true && ($metadata['hermiq']['clock'] ?? '') === ScheduleOnceTimer::CLOCK_RETRY) {
			return 'engineRetryTimerId';
		}

		return 'engineTimerId';
	}//end markerOf()

	/**
	 * The hermiq marker on a hermiq timer: `metadata.hermiq.scheduleId`.
	 *
	 * @param FlowTimer|null $timer The fired timer.
	 *
	 * @return string The schedule uuid, or '' for no timer or a foreign one.
	 */
	private function scheduleIdOf(?FlowTimer $timer): string {
		$metadata = $timer?->getMetadata();
		if ($timer?->getAppId() !== AppIdentity::APP_ID || is_array($metadata['hermiq'] ?? null) === false) {
			return '';
		}

		return trim((string)($metadata['hermiq']['scheduleId'] ?? ''));
	}//end scheduleIdOf()

	/**
	 * The schedule, read system-wide, or null when it cannot be read.
	 *
	 * @param string $scheduleId The schedule uuid.
	 *
	 * @return ObjectEntity|null
	 */
	private function loadSchedule(string $scheduleId): ?ObjectEntity {
		$target = new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG);
		try {
			$found = $this->objectService->find(id: $scheduleId, options: $target, _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			$found = null;
		}

		if (($found instanceof ObjectEntity) === false) {
			return null;
		}

		return $found;
	}//end loadSchedule()
}//end class
