<?php

/**
 * Tests for AgentSerializer.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Agent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Agent;

use DateTime;
use OCA\Hermiq\Service\Agent\AgentSerializer;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Agent\AgentSerializer
 */
#[CoversClass(AgentSerializer::class)]
class AgentSerializerTest extends TestCase {
	/**
	 * The entity's identity and ownership win over a same-named payload key, and the payload is kept.
	 *
	 * @return void
	 */
	public function testSerializeMergesPayloadWithEntityMetadata(): void {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['name' => 'Scribe', 'id' => 'payload-id']);
		$entity->method('getUuid')->willReturn('uuid-1');
		$entity->method('getOwner')->willReturn('alice');
		$entity->method('getOrganisation')->willReturn('org-1');
		$entity->method('getCreated')->willReturn(new DateTime('2026-12-19T10:00:00+00:00'));
		$entity->method('getUpdated')->willReturn(null);

		$result = (new AgentSerializer())->serialize(agent: $entity);

		$this->assertSame('Scribe', $result['name']);
		$this->assertSame('uuid-1', $result['id']);
		$this->assertSame('uuid-1', $result['uuid']);
		$this->assertSame('alice', $result['owner']);
		$this->assertSame('org-1', $result['organisation']);
		$this->assertSame('2026-12-19T10:00:00+00:00', $result['created']);
		$this->assertNull($result['updated']);
	}//end testSerializeMergesPayloadWithEntityMetadata()
}//end class
