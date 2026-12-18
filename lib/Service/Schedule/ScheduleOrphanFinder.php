<?php

/**
 * Hermiq ScheduleOrphanFinder.
 *
 * Finds mirror flows whose schedule no longer exists.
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use OCA\OpenRegister\Db\Flow\FlowSelection;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Lists the mirror flows no schedule points at any more.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */
final class ScheduleOrphanFinder {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface       $container  Lazy FlowMapper resolution.
	 * @param ScheduleMirrorDefinition $definition The mirror flow's shape.
	 * @param LoggerInterface          $logger     Diagnostics.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ScheduleMirrorDefinition $definition,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The mirror flows whose schedule is gone.
	 *
	 * A full page of schedules may be partial, so nothing is an orphan then.
	 *
	 * @param array<int, mixed> $schedules Every loaded schedule.
	 *
	 * @return array<int, Flow> The orphaned mirror flows.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function orphans(array $schedules): array {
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
			if ($scheduleId !== '' && isset($live[$scheduleId]) === false) {
				$orphans[] = $flow;
			}
		}

		return $orphans;
	}//end orphans()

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
