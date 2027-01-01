<?php

/**
 * Hermiq ScheduleEngineNextRunSync.
 *
 * Makes a flow-delegated schedule show the engine's clock
 * (schedules-onto-engine-triggers task 3.3). Once a mirror flow owns a
 * schedule's occurrences (`engineFlowId`), the time it will next run is the
 * scheduler's to decide: its last fire, the trigger's timezone, a fire that
 * landed late. Computing `nextRun` from hermiq's own cadence as well would
 * show a second clock that can drift from the one that fires. This sync reads
 * OpenRegister's next run per mirror flow and writes it into the schedule's
 * `nextRun`, so every reader (the schedule list, the MCP tools, the claim key)
 * reads the engine's answer.
 *
 * Only `nextRun` moves, only when the instant differs, and only for an enabled
 * schedule whose marker names a flow the scheduler reports. A schedule on the
 * local fallback clock or on a one-shot timer keeps the `nextRun` hermiq
 * computes. An OpenRegister without the read (`FlowScheduleService::nextRuns`)
 * changes nothing: the displayed time stays the locally computed one.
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes the engine's next run into each flow-delegated schedule.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
 */
class ScheduleEngineNextRunSync {

	/**
	 * OpenRegister's scheduler, resolved by name so hermiq boots on an
	 * OpenRegister that predates it.
	 */
	private const FLOW_SCHEDULE_SERVICE = 'OCA\\OpenRegister\\Service\\Flow\\FlowScheduleService';

	/**
	 * Constructor.
	 *
	 * @param ScheduleServiceInterface $scheduleService Writes `nextRun` through the sanitised persist.
	 * @param ContainerInterface $container Lazy resolution of OpenRegister's scheduler.
	 * @param LoggerInterface $logger Sync diagnostics.
	 */
	public function __construct(
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Bring each flow-delegated schedule's `nextRun` in step with the engine.
	 *
	 * @param array<int, mixed> $schedules The schedules the sync pass read.
	 * @param DateTimeImmutable $now The moment to read the engine's clock at.
	 *
	 * @return int How many schedules got a new `nextRun`.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function syncSchedules(array $schedules, DateTimeImmutable $now): int {
		$engine = $this->engineNextRuns(now: $now);
		if ($engine === []) {
			return 0;
		}

		$moved = 0;
		foreach ($schedules as $schedule) {
			if (($schedule instanceof ObjectEntity) === false) {
				continue;
			}

			$next = $this->engineNextRunOf(schedule: $schedule, engine: $engine);
			if ($next === null) {
				continue;
			}

			if ($this->writeNextRun(schedule: $schedule, next: $next) === true) {
				$moved++;
			}
		}//end foreach

		return $moved;
	}//end syncSchedules()

	/**
	 * Write the engine's next run onto one schedule; a failed write is logged, never thrown.
	 *
	 * @param ObjectEntity      $schedule The schedule.
	 * @param DateTimeInterface $next     The engine's next run.
	 *
	 * @return bool True when the schedule got the new `nextRun`.
	 */
	private function writeNextRun(ObjectEntity $schedule, DateTimeInterface $next): bool {
		try {
			$this->scheduleService->markEngineNextRun(schedule: $schedule, nextRun: $next);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning(
				'[hermiq] Could not write the engine next run onto schedule ' . (string)$schedule->getUuid() . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}
	}//end writeNextRun()

	/**
	 * The engine's next run for one schedule, when it should replace the stored one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param array<string, DateTimeInterface> $engine The engine's next run per flow uuid.
	 *
	 * @return DateTimeInterface|null The engine's next run, or null to leave the schedule alone.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	private function engineNextRunOf(ObjectEntity $schedule, array $engine): ?DateTimeInterface {
		$data = $schedule->getObject();
		$flowId = self::enabledFlowId(data: $data);
		if ($flowId === '' || isset($engine[$flowId]) === false) {
			return null;
		}

		$next = $engine[$flowId];
		if (self::storedEquals(stored: (string)($data['nextRun'] ?? ''), next: $next) === true) {
			return null;
		}

		return $next;
	}//end engineNextRunOf()

	/**
	 * The engine flow an enabled schedule is delegated to, or '' when it is disabled or not delegated.
	 *
	 * @param array<string, mixed> $data The schedule object.
	 *
	 * @return string The flow uuid, or ''.
	 */
	private static function enabledFlowId(array $data): string {
		if (($data['enabled'] ?? false) !== true) {
			return '';
		}

		return trim((string)($data['engineFlowId'] ?? ''));
	}//end enabledFlowId()

	/**
	 * Whether the schedule's stored next run is already the engine's; an empty or unreadable one is not.
	 *
	 * @param string            $stored The stored next run.
	 * @param DateTimeInterface $next   The engine's next run.
	 *
	 * @return bool
	 */
	private static function storedEquals(string $stored, DateTimeInterface $next): bool {
		if ($stored === '') {
			return false;
		}

		try {
			return (new DateTimeImmutable($stored))->getTimestamp() === $next->getTimestamp();
		} catch (Throwable) {
			// An unreadable stored value is replaced by the engine's.
			return false;
		}
	}//end storedEquals()

	/**
	 * Ask OpenRegister's scheduler for every scheduled flow's next run.
	 *
	 * @param DateTimeImmutable $now The moment to read at.
	 *
	 * @return array<string, DateTimeInterface> The next run per flow uuid; empty
	 *                                          when OpenRegister cannot answer.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	private function engineNextRuns(DateTimeImmutable $now): array {
		try {
			$scheduler = $this->container->get(self::FLOW_SCHEDULE_SERVICE);
			if (is_object($scheduler) === false || method_exists($scheduler, 'nextRuns') === false) {
				return [];
			}

			$runs = $scheduler->nextRuns($now);
		} catch (Throwable $e) {
			$this->logger->info('[hermiq] OpenRegister cannot report next runs; schedules keep their own: ' . $e->getMessage());
			return [];
		}

		if (is_array($runs) === false) {
			return [];
		}

		return array_filter(
			array: $runs,
			callback: static fn ($run): bool => $run instanceof DateTimeInterface
		);
	}//end engineNextRuns()
}//end class
