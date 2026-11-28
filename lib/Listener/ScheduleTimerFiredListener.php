<?php

/**
 * Hermiq ScheduleTimerFiredListener.
 *
 * Runs a once schedule when the one-shot OpenRegister timer that owns its
 * clock fires (schedules-onto-engine-triggers task 2.1). The occurrence goes
 * through `ScheduleService::runNow()`, the same governed path a tick, a
 * "Run now" and the mirror flows' dispatch step use: the kill switch, budget,
 * approval gate, retry, delivery and audit all still apply, and the run
 * commits the schedule's run-state (a once schedule is consumed) before the
 * agent turn starts.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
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
		if (get_class($event) !== self::EVENT_TIMER_FIRED || $this->read(subject: $event, getter: 'getKind') !== self::KIND_EXPIRY) {
			return;
		}

		$timer = $this->read(subject: $event, getter: 'getTimer');
		if (is_object($timer) === false || $this->read(subject: $timer, getter: 'getAppId') !== AppIdentity::APP_ID) {
			return;
		}

		$scheduleId = $this->scheduleIdOf(timer: $timer);
		if ($scheduleId === '') {
			return;
		}

		$timerId = (string)$this->read(subject: $timer, getter: 'getUuid');
		$schedule = $this->runnableSchedule(scheduleId: $scheduleId, timerId: $timerId);
		if ($schedule === null) {
			return;
		}

		try {
			$this->scheduleService->runNow(schedule: $schedule);
		} catch (Throwable $e) {
			// runNow() recorded the failure on the schedule before re-throwing;
			// the timer worker must not stop for it.
			$this->logger->error(
				'[hermiq] Once schedule ' . $scheduleId . ' failed on its timer ' . $timerId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}
	}//end handle()

	/**
	 * The schedule to run, or null (logged) when this firing must not run it.
	 *
	 * @param string $scheduleId The schedule the timer names.
	 * @param string $timerId The fired timer.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	private function runnableSchedule(string $scheduleId, string $timerId): ?ObjectEntity {
		$schedule = $this->loadSchedule(scheduleId: $scheduleId);
		if ($schedule === null) {
			$this->logger->info('[hermiq] Timer ' . $timerId . ' fired for schedule ' . $scheduleId . ', which no longer exists; nothing ran.');
			return null;
		}

		$data = $schedule->getObject();
		if ($timerId === '' || trim((string)($data['engineTimerId'] ?? '')) !== $timerId) {
			$this->logger->info('[hermiq] Timer ' . $timerId . ' fired for schedule ' . $scheduleId . ', which no longer waits on it; nothing ran.');
			return null;
		}

		if (($data['enabled'] ?? false) !== true) {
			$this->logger->info('[hermiq] Timer ' . $timerId . ' fired for schedule ' . $scheduleId . ', which is disabled; nothing ran.');
			return null;
		}

		return $schedule;
	}//end runnableSchedule()

	/**
	 * The hermiq marker on the timer: `metadata.hermiq.scheduleId`.
	 *
	 * @param object $timer The fired timer.
	 *
	 * @return string The schedule uuid, or '' for a foreign timer.
	 */
	private function scheduleIdOf(object $timer): string {
		$metadata = $this->read(subject: $timer, getter: 'getMetadata');
		if (is_array($metadata) === false || is_array($metadata['hermiq'] ?? null) === false) {
			return '';
		}

		return trim((string)($metadata['hermiq']['scheduleId'] ?? ''));
	}//end scheduleIdOf()

	/**
	 * Load the schedule, system-wide, or null when it cannot be found.
	 *
	 * @param string $scheduleId The schedule uuid.
	 *
	 * @return ObjectEntity|null
	 */
	private function loadSchedule(string $scheduleId): ?ObjectEntity {
		try {
			$object = $this->objectService->find(
				id: $scheduleId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable) {
			return null;
		}

		if (($object instanceof ObjectEntity) === false) {
			return null;
		}

		return $object;
	}//end loadSchedule()

	/**
	 * Read a value through a getter that works for real methods and NC's
	 * `Entity::__call` magic getters alike.
	 *
	 * @param object $subject The event or timer.
	 * @param string $getter The getter name.
	 *
	 * @return mixed The value, or null when unreadable.
	 */
	private function read(object $subject, string $getter): mixed {
		$callable = [$subject, $getter];
		if (is_callable($callable) === false) {
			return null;
		}

		try {
			return $callable();
		} catch (Throwable) {
			return null;
		}
	}//end read()
}//end class
