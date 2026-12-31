<?php

/**
 * Unit tests for AgentFieldChanges.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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
 * @spec openspec/specs/agent-management-ui/spec.md#REQ-SPCOV-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Kernel\Contracts\AgentObjectMatcherInterface;
use OCA\Hermiq\Listener\AgentFieldChanges;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use PHPUnit\Framework\TestCase;

/**
 * The change a pending write makes to an agent field, and the refusal that stops it.
 *
 * @covers \OCA\Hermiq\Listener\AgentFieldChanges
 *
 * @spec openspec/specs/agent-management-ui/spec.md#REQ-SPCOV-002
 */
final class AgentFieldChangesTest extends TestCase {

	/**
	 * The reader over a matcher that takes schema `agent` for an agent.
	 *
	 * @return AgentFieldChanges
	 */
	private function changes(): AgentFieldChanges {
		$agents = $this->createMock(AgentObjectMatcherInterface::class);
		$agents->method('isAgent')->willReturnCallback(static fn (ObjectEntity $o): bool => (string)$o->getSchema() === 'agent');
		return new AgentFieldChanges($agents);
	}//end changes()

	/**
	 * An object of a schema with this data.
	 *
	 * @param array<string, mixed> $data   The data.
	 * @param string               $schema The schema.
	 *
	 * @return ObjectEntity
	 */
	private static function object(array $data, string $schema='agent'): ObjectEntity {
		$object = new ObjectEntity();
		$object->setSchema($schema);
		$object->setObject($data);
		$object->setUuid('agent-1');
		return $object;
	}//end object()

	/**
	 * An update that moves a field from one value to another changes it.
	 *
	 * @return void
	 */
	public function testAnUpdateThatChangesTheFieldReportsTheNewValue(): void {
		$event = new ObjectUpdatingEvent(self::object(['department' => 'b']), self::object(['department' => 'a']));

		$this->assertSame(
			['agentUuid' => 'agent-1', 'value' => 'b'],
			$this->changes()->changedValue($event, 'department')
		);
	}

	/**
	 * An unchanged value, a missing field, a non-agent and another event are not a change.
	 *
	 * @return void
	 */
	public function testNothingIsReportedWhenThereIsNothingToJudge(): void {
		$same = new ObjectUpdatingEvent(self::object(['department' => 'a']), self::object(['department' => 'a']));
		$this->assertNull($this->changes()->changedValue($same, 'department'));

		$missing = new ObjectUpdatingEvent(self::object(['name' => 'x']), self::object(['name' => 'x']));
		$this->assertNull($this->changes()->changedValue($missing, 'department'));

		$other = new ObjectUpdatingEvent(self::object(['department' => 'b'], 'task'), self::object(['department' => 'a'], 'task'));
		$this->assertNull($this->changes()->changedValue($other, 'department'));

		$created = new ObjectCreatedEvent(self::object(['department' => 'b']));
		$this->assertNull($this->changes()->changedValue($created, 'department'));
	}

	/**
	 * A create reports the written value, compared with nothing.
	 *
	 * @return void
	 */
	public function testACreateReportsTheWrittenValue(): void {
		$event = new ObjectCreatingEvent(self::object(['department' => 'b']));

		$this->assertSame(
			['agentUuid' => 'agent-1', 'value' => 'b'],
			$this->changes()->changedValue($event, 'department')
		);
	}

	/**
	 * A write an earlier guard already refused is not judged again.
	 *
	 * @return void
	 */
	public function testAWriteAnEarlierGuardRefusedIsNotJudgedAgain(): void {
		$event = new ObjectCreatingEvent(self::object(['department' => 'b']));
		$event->stopPropagation();

		$this->assertNull($this->changes()->changedValue($event, 'department'));
	}

	/**
	 * Refusing a write sets the field's message and stops it; another event is left alone.
	 *
	 * @return void
	 */
	public function testRefuseSetsTheMessageAndStopsTheWrite(): void {
		$event = new ObjectCreatingEvent(self::object(['department' => 'b']));
		$this->changes()->refuse($event, 'department', 'Not allowed');

		$this->assertTrue($event->isPropagationStopped());
		$this->assertSame(['department' => 'Not allowed'], $event->getErrors());

		$created = new ObjectCreatedEvent(self::object(['department' => 'b']));
		$this->changes()->refuse($created, 'department', 'Not allowed');
		$this->assertFalse($created->isPropagationStopped());
	}
}
