<?php

/**
 * Unit tests for Version217Date20260929200000.
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Migration
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Migration;

use OCA\Hermiq\Migration\Version217Date20260929200000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The migration leaves an existing hermiq_run_tokens table alone.
 *
 * The create path needs doctrine/dbal, which the unit sandbox does not ship, so it is not covered here.
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-the-runner-to-hermiq-call-is-authenticated-by-a-short-lived-run-scoped-token
 */
final class Version217Date20260929200000SliceTest extends TestCase {

	/**
	 * A database that already has the table is returned unchanged and nothing is reported.
	 *
	 * @return void
	 */
	public function testItLeavesAnExistingTableAlone(): void {
		$schema = $this->createMock(originalClassName: ISchemaWrapper::class);
		$schema->method('hasTable')->with('hermiq_run_tokens')->willReturn(true);
		$schema->expects($this->never())->method('createTable');
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->never())->method('info');

		$result = (new Version217Date20260929200000())->changeSchema(output: $output, schemaClosure: static fn () => $schema, options: []);

		$this->assertSame(expected: $schema, actual: $result);
	}//end testItLeavesAnExistingTableAlone()
}//end class
