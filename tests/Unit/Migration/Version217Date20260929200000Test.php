<?php

/**
 * Tests for the migration that creates the run-token table.
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Migration
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://www.conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Migration;

use OCA\Hermiq\Migration\Version217Date20260929200000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 *
 * @covers \OCA\Hermiq\Migration\Version217Date20260929200000
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-the-runner-to-hermiq-call-is-authenticated-by-a-short-lived-run-scoped-token
 */
final class Version217Date20260929200000Test extends TestCase {

	/**
	 * An existing table is left alone.
	 *
	 * @return void
	 */
	public function testAnExistingTableIsNotCreatedAgain(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('hermiq_run_tokens')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('info');

		$result = (new Version217Date20260929200000())->changeSchema($output, fn() => $schema, []);

		$this->assertSame($schema, $result);

	}//end testAnExistingTableIsNotCreatedAgain()

	/**
	 * A missing table is created with the columns, key and index the token store reads.
	 *
	 * @return void
	 */
	public function testAMissingTableIsCreatedWithItsColumnsKeyAndIndex(): void {
		$columns = [];
		$table   = $this->createMock(ITable::class);
		$table->method('addColumn')->willReturnCallback(
			function (string $name, string $type, array $options) use (&$columns) {
				$columns[$name] = [$type, $options];
				return $this->createMock(IColumn::class);
			}
		);
		$table->expects($this->once())->method('setPrimaryKey')->with(['token_hash']);
		$table->expects($this->once())->method('addIndex')->with(['retain_until'], 'hermiq_runtok_retain');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('hermiq_run_tokens')->willReturn(false);
		$schema->expects($this->once())->method('createTable')->with('hermiq_run_tokens')->willReturn($table);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Created hermiq_run_tokens');

		$result = (new Version217Date20260929200000())->changeSchema($output, fn() => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame(['token_hash', 'record', 'expires_at', 'retain_until', 'consumed'], array_keys($columns));
		$this->assertSame([Types::STRING, ['notnull' => true, 'length' => 64]], $columns['token_hash']);
		$this->assertSame(Types::TEXT, $columns['record'][0]);
		$this->assertSame(Types::BIGINT, $columns['expires_at'][0]);
		$this->assertSame(Types::BIGINT, $columns['retain_until'][0]);
		$this->assertSame(0, $columns['consumed'][1]['default']);

	}//end testAMissingTableIsCreatedWithItsColumnsKeyAndIndex()
}//end class
