<?php

/**
 * Hermiq ScheduleOnceTimer.
 *
 * The one file that touches OpenRegister's business-timer surface for
 * schedules (schedules-onto-engine-triggers task 2.1). A once schedule's
 * single occurrence is a deadline, which is exactly the timer service's
 * primitive: this class arms one timer that fires at the schedule's `runAt`,
 * cancels it, and reads back when an armed timer fires.
 *
 * The subject contract for these ownerless timers: subject type `object`,
 * subject uuid the schedule object's uuid, `appId` hermiq, purpose `expiry`
 * with legal effect `none` (advisory: OpenRegister applies no outcome, it only
 * fires `FlowTimerFiredEvent`), and `metadata.hermiq.scheduleId`/`runAt` so
 * the firing can be matched back without a lookup table. `metadata.hermiq.clock`
 * names which clock the timer is: `occurrence` (a once schedule's runAt, an
 * inexpressible interval's nextRun) or `retry` (a delegated schedule's next
 * retry attempt, task 2.4), so the firing checks the marker that clock owns.
 *
 * The fire moment: OpenRegister budgets in whole units of at least 1, so the
 * timer anchors one hour BEFORE `runAt` with a one-hour SLA in wall-clock
 * hours, which lands exactly on `runAt`. A working calendar with declared
 * service hours would bend that hour; `arm()` therefore checks the fire moment
 * OpenRegister computed and refuses a timer that does not fire at `runAt`.
 *
 * `FlowTimerService` and `FlowTimerMapper` are resolved from the container by
 * FQN string at CALL time, never constructor-injected: an OpenRegister without
 * the timer surface must not fatal hermiq's dispatcher, its once schedules
 * simply stay on the local tick.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\FlowTimer;
use OCA\OpenRegister\Db\FlowTimerMapper;
use OCA\OpenRegister\Kernel\Contracts\TimerChange;
use OCA\OpenRegister\Kernel\Contracts\TimerSubjectRef;
use OCA\OpenRegister\Service\Flow\Timer\FlowTimerService;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Arms, cancels and reads the one-shot timer of a once schedule.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleOnceTimer {

	/**
	 * FQN of OpenRegister's timer service, as a string on purpose.
	 *
	 * @var string
	 */
	public const TIMER_SERVICE_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\Timer\\FlowTimerService';

	/**
	 * FQN of OpenRegister's timer mapper, as a string on purpose.
	 *
	 * @var string
	 */
	public const TIMER_MAPPER_CLASS = 'OCA\\OpenRegister\\Db\\FlowTimerMapper';

	/**
	 * The timer subject type a schedule object is.
	 *
	 * @var string
	 */
	public const SUBJECT_TYPE = 'object';

	/**
	 * The open timer state.
	 *
	 * @var string
	 */
	private const STATE_ARMED = 'armed';

	/**
	 * The clock of a timer that fires a schedule's occurrence.
	 *
	 * @var string
	 */
	public const CLOCK_OCCURRENCE = 'occurrence';

	/**
	 * The clock of a timer that fires a schedule's next retry attempt.
	 *
	 * @var string
	 */
	public const CLOCK_RETRY = 'retry';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Lazy, call-time resolution of the timer surface.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Whether the installed OpenRegister ships the timer surface.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function isAvailable(): bool {
		return $this->service() !== null && $this->mapper() !== null;
	}//end isAvailable()

	/**
	 * Arm the timer that fires a once schedule at its `runAt`.
	 *
	 * @param OnceTimerSubject $schedule The schedule's uuid, organisation and display name.
	 * @param DateTimeImmutable $runAt When the single occurrence is due.
	 * @param string $actor The identity the schedule's run acts as (recorded as arming identity).
	 * @param string $clock Which clock the timer is (CLOCK_OCCURRENCE or CLOCK_RETRY).
	 *
	 * @return string The armed timer's uuid.
	 *
	 * @throws RuntimeException When the surface is absent, or the timer would not fire at `runAt`
	 *                          (it is cancelled again before this throws).
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function arm(OnceTimerSubject $schedule, DateTimeImmutable $runAt, string $actor, string $clock = self::CLOCK_OCCURRENCE): string {
		$service = $this->service();
		if ($service === null) {
			throw new RuntimeException('OpenRegister has no timer service.');
		}

		$timer = $service->arm(config: $this->config(schedule: $schedule, runAt: $runAt, clock: $clock), actor: $actor);
		$uuid = (string)$timer->getUuid();
		$fireAt = $timer->getFireAt();

		if (($fireAt instanceof DateTimeInterface) === false || $fireAt->getTimestamp() !== $runAt->getTimestamp()) {
			$this->cancel(scheduleUuid: $schedule->uuid, reason: 'The timer would not fire at the schedule\'s runAt.');
			throw new RuntimeException(
				sprintf(
					'The timer for schedule %s would fire at %s instead of %s (a working calendar with service hours bends wall-clock hours).',
					$schedule->uuid,
					$this->moment(value: $fireAt),
					gmdate(format: 'c', timestamp: $runAt->getTimestamp())
				)
			);
		}

		return $uuid;
	}//end arm()

	/**
	 * Cancel every open timer of a schedule. Idempotent: no open timer is 0.
	 *
	 * @param string $scheduleUuid The schedule's uuid.
	 * @param string $reason Why, recorded on the timer's ledger.
	 *
	 * @return int How many timers were cancelled; 0 without the surface.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function cancel(string $scheduleUuid, string $reason): int {
		$service = $this->service();
		if ($service === null) {
			return 0;
		}

		return (int)$service->cancelForSubject(
			subject: new TimerSubjectRef(type: self::SUBJECT_TYPE, uuid: $scheduleUuid),
			change: new TimerChange(reason: $reason, actor: AppIdentity::APP_ID)
		);
	}//end cancel()

	/**
	 * When an ARMED timer fires, or null when it is gone, fired or cancelled.
	 *
	 * @param string $timerUuid The timer's uuid.
	 *
	 * @return DateTimeImmutable|null The fire moment of a still-armed timer.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function armedFireAt(string $timerUuid): ?DateTimeImmutable {
		$timer = $this->findTimer(timerUuid: $timerUuid);
		$fireAt = $timer?->getFireAt();
		if ($timer === null || (string)$timer->getState() !== self::STATE_ARMED || ($fireAt instanceof DateTimeInterface) === false) {
			return null;
		}

		// An '@' moment is UTC.
		return new DateTimeImmutable('@' . $fireAt->getTimestamp());
	}//end armedFireAt()

	/**
	 * A timer by uuid, or null when it is gone or the surface is absent.
	 *
	 * @param string $timerUuid The timer's uuid.
	 *
	 * @return FlowTimer|null
	 */
	private function findTimer(string $timerUuid): ?FlowTimer {
		try {
			return $this->mapper()?->findByUuid(uuid: $timerUuid);
		} catch (Throwable) {
			return null;
		}
	}//end findTimer()

	/**
	 * The arming configuration (see the class comment for the subject contract).
	 *
	 * @param OnceTimerSubject $schedule The schedule.
	 * @param DateTimeImmutable $runAt The fire moment.
	 * @param string $clock Which clock the timer is.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function config(OnceTimerSubject $schedule, DateTimeImmutable $runAt, string $clock): array {
		return [
			'subjectType' => self::SUBJECT_TYPE,
			'subjectUuid' => $schedule->uuid,
			'purpose' => 'expiry',
			'legalEffect' => 'none',
			'sla' => ['value' => 1, 'unit' => 'hours'],
			'anchorEventAt' => gmdate(format: 'c', timestamp: ($runAt->getTimestamp() - 3600)),
			'appId' => AppIdentity::APP_ID,
			'organisation' => $schedule->organisation,
			'title' => $schedule->name,
			'metadata' => [
				'hermiq' => ['scheduleId' => $schedule->uuid, 'runAt' => gmdate(format: 'c', timestamp: $runAt->getTimestamp()), 'clock' => $clock],
			],
		];
	}//end config()

	/**
	 * A moment for a log line.
	 *
	 * @param mixed $value The value read.
	 *
	 * @return string
	 */
	private function moment(mixed $value): string {
		if (($value instanceof DateTimeInterface) === true) {
			return $value->format('c');
		}

		return 'no moment';
	}//end moment()

	/**
	 * The timer service, or null when this OpenRegister has none.
	 *
	 * @return FlowTimerService|null
	 */
	private function service(): ?FlowTimerService {
		$service = $this->resolve(class: self::TIMER_SERVICE_CLASS);
		if (($service instanceof FlowTimerService) === false) {
			return null;
		}

		return $service;
	}//end service()

	/**
	 * The timer mapper, or null when this OpenRegister has none.
	 *
	 * @return FlowTimerMapper|null
	 */
	private function mapper(): ?FlowTimerMapper {
		$mapper = $this->resolve(class: self::TIMER_MAPPER_CLASS);
		if (($mapper instanceof FlowTimerMapper) === false) {
			return null;
		}

		return $mapper;
	}//end mapper()

	/**
	 * A container entry by class name, or null when it cannot be resolved.
	 *
	 * @param string $class The FQN.
	 *
	 * @return mixed
	 */
	private function resolve(string $class): mixed {
		if (class_exists($class) === false) {
			return null;
		}

		try {
			return $this->container->get($class);
		} catch (Throwable) {
			return null;
		}
	}//end resolve()
}//end class
