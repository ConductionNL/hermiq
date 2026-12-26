<?php

/**
 * Unit tests for AgentEntryIds.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\AnswerCache
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\AnswerCache;

use OCA\Hermiq\Service\AnswerCache\AgentEntryIds;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Picking one agent's entries from a page.
 */
#[CoversClass(AgentEntryIds::class)]
class AgentEntryIdsTest extends TestCase {

	/**
	 * Only entries of the agent are returned; non-entries are skipped.
	 *
	 * @return void
	 */
	public function testKeepsOnlyTheAgentsEntries(): void {
		$mine  = $this->entry(uuid: 'u1', agentId: 'agent-1');
		$other = $this->entry(uuid: 'u2', agentId: 'agent-2');
		$mine2 = $this->entry(uuid: 'u3', agentId: 'agent-1');

		$ids = (new AgentEntryIds())->onPage(page: [$mine, $other, 'junk', $mine2], agentId: 'agent-1');

		$this->assertSame(['u1', 'u3'], $ids);
	}//end testKeepsOnlyTheAgentsEntries()

	/**
	 * A fake entry.
	 *
	 * @param string $uuid    The uuid.
	 * @param string $agentId The agent.
	 *
	 * @return ObjectEntity
	 */
	private function entry(string $uuid, string $agentId): ObjectEntity {
		$entry = $this->createMock(ObjectEntity::class);
		$entry->method('getObject')->willReturn(['agentId' => $agentId]);
		$entry->method('getUuid')->willReturn($uuid);

		return $entry;
	}//end entry()
}//end class
