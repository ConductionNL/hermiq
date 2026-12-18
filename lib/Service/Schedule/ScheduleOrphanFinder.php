<?php

/**
 * Finds mirror flows whose schedule no longer exists.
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
 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-3-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\Flow\FlowSelection;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Lists the uuids of mirror flows that no live schedule dispatches.
 *
 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-3-1
 */
class ScheduleOrphanFinder {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Lazy FlowMapper resolution.
	 * @param ScheduleMirrorDefinition $definition The mirror flow's shape.
	 * @param LoggerInterface $logger Listing diagnostics.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ScheduleMirrorDefinition $definition,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The uuids of mirror flows whose schedule is gone.
	 *
	 * Empty when the pass did not read every schedule: a partial list cannot
	 * prove that a schedule is gone.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass loaded.
	 *
	 * @return array<int, string> The orphaned flow uuids.
	 */
	public function orphanFlowIds(array $schedules): array {
		if (count($schedules) >= ScheduleFlowBridge::LOAD_LIMIT) {
			return [];
		}

		$live = [];
		foreach ($schedules as $schedule) {
			if (($schedule instanceof ObjectEntity) === true) {
				$live[(string)$schedule->getUuid()] = true;
			}
		}

		$orphans = [];
		foreach ($this->mirrorFlows() as $flow) {
			$scheduleId = $this->definition->dispatchedScheduleId(nodes: $flow->getNodes());
			if ($scheduleId === '' || isset($live[$scheduleId]) === true) {
				continue;
			}

			$orphans[] = (string)$flow->getUuid();
		}

		return $orphans;
	}//end orphanFlowIds()

	/**
	 * Every mirror flow hermiq made, or none (logged) when they cannot be listed.
	 *
	 * @return array<int, Flow>
	 */
	private function mirrorFlows(): array {
		try {
			return $this->container->get(FlowMapper::class)->findAllFlows(
				selection: new FlowSelection(app: AppIdentity::APP_ID, applicationSlug: ScheduleFlowBridge::APPLICATION_SLUG),
				query: new ListQuery(limit: ScheduleFlowBridge::LOAD_LIMIT, offset: 0)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[hermiq] Schedule flow sync could not list mirror flows; no orphans swept: ' . $e->getMessage(),
				['exception' => $e]
			);
			return [];
		}
	}//end mirrorFlows()
}//end class
