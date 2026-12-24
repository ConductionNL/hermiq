<?php

/**
 * The shape of a schedule's mirror flow.
 *
 * One place owns what a mirror LOOKS like: the three nodes
 * (`openregister.trigger-schedule` -> `hermiq.schedule-dispatch` ->
 * `openregister.end`), the two edges between them, the uuid a fresh mirror
 * row gets, and how to read the declared runAs back out of a stored node
 * list. The ScheduleFlowBridge decides WHEN a mirror exists; this class says
 * what it contains.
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTime;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Builds and reads the mirror flow's node and edge lists.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */
class ScheduleMirrorDefinition {

	/**
	 * The OpenRegister application the mirror flows belong to.
	 */
	public const APPLICATION_SLUG = 'hermiq-schedules';

	/**
	 * The schedule trigger's config key naming the zone its cron is read in
	 * (OpenRegister's `TriggerScheduleNode::CONFIG_TIMEZONE`).
	 */
	public const TRIGGER_TIMEZONE = 'timezone';

	/**
	 * The mirror flow's three nodes.
	 *
	 * @param string $scheduleUuid The schedule uuid the dispatch node fires.
	 * @param string $cron The 5-field cron expression.
	 * @param string $runAs The declared acting identity.
	 * @param string $timezone The zone the engine reads the cron in, or '' for the server's.
	 *
	 * @return array<int,array<string,mixed>> The nodes.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	public function nodes(string $scheduleUuid, string $cron, string $runAs, string $timezone = ''): array {
		return [
			$this->triggerNode(cron: $cron, runAs: $runAs, timezone: $timezone),
			[
				'id' => 'dispatch',
				'position' => ['x' => 260, 'y' => 0],
				'type' => 'hermiq.schedule-dispatch',
				'config' => ['scheduleId' => $scheduleUuid],
			],
			[
				'id' => 'done',
				'position' => ['x' => 520, 'y' => 0],
				'type' => 'openregister.end',
				'config' => [],
			],
		];
	}//end nodes()

	/**
	 * The schedule trigger node.
	 *
	 * @param string $cron     The cron expression.
	 * @param string $runAs    The user the flow runs as.
	 * @param string $timezone The IANA timezone, '' for the instance default.
	 *
	 * @return array<string,mixed> The node.
	 */
	private function triggerNode(string $cron, string $runAs, string $timezone): array {
		$trigger = ['cron' => $cron, 'runAs' => $runAs];
		if ($timezone !== '') {
			$trigger[self::TRIGGER_TIMEZONE] = $timezone;
		}

		return [
			'id' => 'trigger',
			'position' => ['x' => 0, 'y' => 0],
			'type' => 'openregister.trigger-schedule',
			'config' => $trigger,
		];
	}//end triggerNode()

	/**
	 * The mirror flow's two edges.
	 *
	 * @return array<int,array<string,string>> The edges.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function edges(): array {
		return [
			$this->edge(ends: ['trigger', 'dispatch', 'due']),
			$this->edge(ends: ['dispatch', 'done', 'dispatched']),
		];
	}//end edges()

	/**
	 * One edge of the mirror graph.
	 *
	 * @param array<int, string> $ends The source node, the target node and the edge title.
	 *
	 * @return array<string, string> The edge.
	 */
	private function edge(array $ends): array {
		return [
			'id' => $ends[0] . '-' . $ends[1],
			'from' => $ends[0],
			'to' => $ends[1],
			'title' => $ends[2],
		];

	}//end edge()

	/**
	 * The trigger node's declared runAs in a stored node list.
	 *
	 * @param mixed $nodes The stored nodes.
	 *
	 * @return string The declared runAs, or ''.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	public function triggerRunAs(mixed $nodes): string {
		return $this->triggerValue(nodes: $nodes, key: 'runAs');
	}//end triggerRunAs()

	/**
	 * The trigger node's declared timezone in a stored node list.
	 *
	 * @param mixed $nodes The stored nodes.
	 *
	 * @return string The declared timezone, or '' when the trigger names none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	public function triggerTimezone(mixed $nodes): string {
		return $this->triggerValue(nodes: $nodes, key: self::TRIGGER_TIMEZONE);
	}//end triggerTimezone()

	/**
	 * One config value of the schedule trigger node in a stored node list.
	 *
	 * @param mixed  $nodes The stored nodes.
	 * @param string $key   The config key.
	 *
	 * @return string The trimmed value, or ''.
	 *
	 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	private function triggerValue(mixed $nodes, string $key): string {
		return trim((string)(self::nodeConfig(nodes: $nodes, type: 'openregister.trigger-schedule')[$key] ?? ''));
	}//end triggerValue()

	/**
	 * The schedule a stored mirror's dispatch node fires.
	 *
	 * @param mixed $nodes The stored nodes.
	 *
	 * @return string The schedule uuid, or '' when the flow has no dispatch node naming one.
	 *
	 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-3-1
	 */
	public function dispatchedScheduleId(mixed $nodes): string {
		return trim((string)(self::nodeConfig(nodes: $nodes, type: 'hermiq.schedule-dispatch')['scheduleId'] ?? ''));
	}//end dispatchedScheduleId()

	/**
	 * The config of the first stored node of a type whose config is an object, or [] when there is none.
	 *
	 * @param mixed  $nodes The stored nodes.
	 * @param string $type  The node type.
	 *
	 * @return array<string, mixed> The node's config.
	 */
	private static function nodeConfig(mixed $nodes, string $type): array {
		if (is_array($nodes) === false) {
			return [];
		}

		foreach ($nodes as $node) {
			if (self::isNodeOfType(node: $node, type: $type) === true && is_array(($node['config'] ?? [])) === true) {
				return ($node['config'] ?? []);
			}
		}

		return [];
	}//end nodeConfig()

	/**
	 * Whether a stored node is of the given type.
	 *
	 * @param mixed  $node The stored node.
	 * @param string $type The node type.
	 *
	 * @return bool True for a node of that type.
	 *
	 * @psalm-assert-if-true array $node
	 */
	private static function isNodeOfType(mixed $node, string $type): bool {
		return (is_array($node) === true && ($node['type'] ?? null) === $type);
	}//end isNodeOfType()

	/**
	 * A fresh v4 uuid for a mirror flow row.
	 *
	 * @return string The uuid.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function newUuid(): string {
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}//end newUuid()

	/**
	 * A new, unsaved mirror flow row for a schedule: its identity, name, schedule
	 * trigger, limits and ownership. Its clock and nodes come from apply().
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string       $uuid     The new flow's uuid.
	 *
	 * @return Flow The flow.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function fresh(ObjectEntity $schedule, string $uuid): Flow {
		$flow = new Flow();
		$flow->setUuid($uuid);
		$flow->setApp(AppIdentity::APP_ID);
		self::describe(flow: $flow, schedule: $schedule);
		$flow->setLimits(['maxNodes' => 5, 'maxIterations' => 5]);
		$flow->setApplicationSlug(self::APPLICATION_SLUG);
		$flow->setOwner((string)($schedule->getOwner() ?? ''));
		$flow->setOrganisation((string)$schedule->getOrganisation());
		$flow->setCreated(new DateTime());
		$flow->setUpdated(new DateTime());

		return $flow;
	}//end fresh()

	/**
	 * Put a wanted mirror on a flow: its cron, dispatch nodes, edges and enabled state.
	 *
	 * @param Flow                                                                                     $flow   The flow.
	 * @param array{cron: string, runAs: string, timezone: string, enabled: bool, scheduleUuid: string} $mirror The wanted mirror.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	public function apply(Flow $flow, array $mirror): void {
		$flow->setCron($mirror['cron']);
		$flow->setNodes(
			$this->nodes(
				scheduleUuid: $mirror['scheduleUuid'],
				cron: $mirror['cron'],
				runAs: $mirror['runAs'],
				timezone: $mirror['timezone']
			)
		);
		$flow->setEdges($this->edges());
		$flow->setEnabled($mirror['enabled']);
	}//end apply()

	/**
	 * The name, description and schedule trigger of a mirror flow.
	 *
	 * @param Flow         $flow     The flow.
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return void
	 */
	private static function describe(Flow $flow, ObjectEntity $schedule): void {
		$flow->setName('Schedule mirror: ' . (string)($schedule->getObject()['name'] ?? (string)$schedule->getUuid()));
		$flow->setDescription(
			'Mirror of hermiq schedule ' . (string)$schedule->getUuid()
			. ' (schedules-onto-engine-triggers). The engine owns the clock; the dispatch node'
			. ' re-enters the governed run path. Managed by the ScheduleFlowBridge: edits here'
			. ' are overwritten on its next sync pass.'
		);
		$flow->setTrigger('schedule');
		$flow->setTriggerRegister(null);
		$flow->setTriggerSchema(null);
	}//end describe()
}//end class
