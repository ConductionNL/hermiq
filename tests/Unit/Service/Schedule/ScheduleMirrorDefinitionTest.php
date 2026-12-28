<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Schedule
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use OCA\Hermiq\Service\Schedule\ScheduleMirrorDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Reading a stored mirror flow's nodes back.
 */
#[CoversClass(\OCA\Hermiq\Service\Schedule\ScheduleMirrorDefinition::class)]
class ScheduleMirrorDefinitionTest extends TestCase {

	/**
	 * Nodes that are not a list, or hold no trigger / dispatch node, answer ''.
	 *
	 * @return void
	 */
	public function testNodesWithoutTheNodeAnswerEmpty(): void {
		$definition = new ScheduleMirrorDefinition();
		$other = [['type' => 'openregister.http', 'config' => ['runAs' => 'bob', 'scheduleId' => 's-1']]];

		$this->assertSame('', $definition->triggerRunAs(nodes: 'not nodes'));
		$this->assertSame('', $definition->triggerTimezone(nodes: $other));
		$this->assertSame('', $definition->dispatchedScheduleId(nodes: null));
		$this->assertSame('', $definition->dispatchedScheduleId(nodes: $other));

		$nodes = $definition->nodes(scheduleUuid: 's-1', cron: '0 9 * * *', runAs: 'bob', timezone: 'Europe/Amsterdam');
		$this->assertSame('bob', $definition->triggerRunAs(nodes: $nodes));
		$this->assertSame('Europe/Amsterdam', $definition->triggerTimezone(nodes: $nodes));
		$this->assertSame('s-1', $definition->dispatchedScheduleId(nodes: $nodes));

		// A dispatch node whose config is not an object is skipped, not read as ''.
		$broken = [['type' => 'hermiq.schedule-dispatch', 'config' => 'oops'], 'not a node', ...$nodes];
		$this->assertSame('s-1', $definition->dispatchedScheduleId(nodes: $broken));
	}//end testNodesWithoutTheNodeAnswerEmpty()

	/**
	 * The mirror graph runs trigger to dispatch to done, each edge titled for what it does.
	 *
	 * @return void
	 */
	public function testTheEdgesRunFromTriggerThroughDispatchToDone(): void {
		$this->assertSame(
			[
				['id' => 'trigger-dispatch', 'from' => 'trigger', 'to' => 'dispatch', 'title' => 'due'],
				['id' => 'dispatch-done', 'from' => 'dispatch', 'to' => 'done', 'title' => 'dispatched'],
			],
			(new ScheduleMirrorDefinition())->edges()
		);
	}
}
