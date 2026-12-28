<?php

/**
 * Tests for the migrated agent row parameter object.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair\Migration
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
 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/specs/agent-data-migration/spec.md#integer-foreign-keys-are-resolved-to-uuid-references-during-migration
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Migration;

use OCA\Hermiq\Repair\Migration\MigratedAgentRow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A migrated row keeps the schema, uuid, payload and source row it was built with.
 *
 *
 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/specs/agent-data-migration/spec.md#integer-foreign-keys-are-resolved-to-uuid-references-during-migration
 */
#[CoversClass(\OCA\Hermiq\Repair\Migration\MigratedAgentRow::class)]
class MigratedAgentRowTest extends TestCase {

	/**
	 * The constructor arguments are exposed unchanged.
	 *
	 * @return void
	 */
	public function testExposesWhatItWasBuiltWith(): void {
		$row = new MigratedAgentRow(
			schema: 'agent',
			uuid: 'u-1',
			data: ['name' => 'Alpha'],
			row: ['id' => 7, 'owner' => 'admin'],
		);

		$this->assertSame('agent', $row->schema);
		$this->assertSame('u-1', $row->uuid);
		$this->assertSame(['name' => 'Alpha'], $row->data);
		$this->assertSame(['id' => 7, 'owner' => 'admin'], $row->row);
	}//end testExposesWhatItWasBuiltWith()
}//end class
