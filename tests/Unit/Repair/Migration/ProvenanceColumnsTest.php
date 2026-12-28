<?php

/**
 * Unit tests for ProvenanceColumns.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Migration;

use OCA\Hermiq\Repair\Migration\ProvenanceColumns;
use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The source row's provenance is read once and written onto the copy as is.
 */
#[CoversClass(ProvenanceColumns::class)]
final class ProvenanceColumnsTest extends TestCase {

	/**
	 * What the query builder was asked for.
	 *
	 * @var \stdClass
	 */
	private \stdClass $state;

	/**
	 * A connection whose query builder records its table, columns and uuid.
	 *
	 * @param array<string, mixed>|false $row The row a read returns.
	 *
	 * @return IDBConnection
	 */
	private function db(array|false $row = false): IDBConnection {
		$this->state = new \stdClass();
		$this->state->table = '';
		$this->state->uuid = '';
		$this->state->set = [];
		$this->state->executed = 0;
		$state = $this->state;

		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(
			static function (mixed $column, mixed $value) use ($state): string {
				$state->uuid = $value;
				return 'eq';
			}
		);

		$qb = $this->createStub(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$record = static function (string $table) use ($qb, $state): IQueryBuilder {
			$state->table = $table;
			return $qb;
		};
		$qb->method('from')->willReturnCallback($record);
		$qb->method('update')->willReturnCallback($record);
		$qb->method('set')->willReturnCallback(
			static function (string $column, mixed $value) use ($qb, $state): IQueryBuilder {
				$state->set[$column] = $value;
				return $qb;
			}
		);
		$result = $this->createStub(IResult::class);
		$result->method('fetch')->willReturn($row);
		$qb->method('executeQuery')->willReturn($result);
		$qb->method('executeStatement')->willReturnCallback(
			static function () use ($state): int {
				$state->executed++;
				return 1;
			}
		);

		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return $db;
	}//end db()

	/**
	 * The columns helper, without OpenRegister's mappers.
	 *
	 * @param IDBConnection $db The connection.
	 *
	 * @return ProvenanceColumns
	 */
	private function columns(IDBConnection $db): ProvenanceColumns {
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('openregister is not installed'));

		return new ProvenanceColumns(container: $container, schemas: $this->createStub(RegisterScopedSchema::class), db: $db);
	}//end columns()

	/**
	 * The source row comes back as read.
	 *
	 * @return void
	 */
	public function testReadReturnsTheSourceRow(): void {
		$row = ['_owner' => 'alice', '_organisation' => 'org-1', '_created' => '2026-03-01', '_updated' => '2026-03-02', '_deleted' => null];

		$this->assertSame($row, $this->columns($this->db($row))->read(sourceTable: 'or_conversation', uuid: 'c-1'));
		$this->assertSame('or_conversation', $this->state->table);
		$this->assertSame('c-1', $this->state->uuid);
	}//end testReadReturnsTheSourceRow()

	/**
	 * A source row that disappeared fails loud.
	 *
	 * @return void
	 */
	public function testReadRefusesAMissingRow(): void {
		$this->expectException(RuntimeException::class);

		$this->columns($this->db(false))->read(sourceTable: 'or_conversation', uuid: 'gone');
	}//end testReadRefusesAMissingRow()

	/**
	 * All five columns are written onto the copy, the archive marker included.
	 *
	 * @return void
	 */
	public function testWriteCarriesAllFiveColumns(): void {
		$row = ['_owner' => 'alice', '_organisation' => 'org-1', '_created' => '2026-03-01', '_updated' => '2026-03-02', '_deleted' => '{"deleted":"2026-04-01"}'];

		$this->columns($this->db())->write(targetTable: 'or_agentsession', uuid: 'c-1', row: $row);

		$this->assertSame('or_agentsession', $this->state->table);
		$this->assertSame('c-1', $this->state->uuid);
		$this->assertSame($row, $this->state->set);
		$this->assertSame(1, $this->state->executed);
	}//end testWriteCarriesAllFiveColumns()

	/**
	 * Without OpenRegister's mappers no table resolves.
	 *
	 * @return void
	 */
	public function testTableForIsNullWhenOpenRegisterIsMissing(): void {
		$this->assertNull($this->columns($this->db())->tableFor(schemaSlug: 'conversation'));
	}//end testTableForIsNullWhenOpenRegisterIsMissing()
}//end class
