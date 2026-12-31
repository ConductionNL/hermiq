<?php

/**
 * Coverage tests for McpInputSchema: a missing schema becomes an empty object
 * schema, a schema without a type is typed as an object, and an object schema
 * always carries a properties object.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\McpInputSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Normalising a tool's input schema for the MCP transport.
 */
#[CoversClass(\OCA\Hermiq\Controller\McpInputSchema::class)]
class McpInputSchemaCoverageTest extends TestCase {

	public function testAMissingSchemaBecomesAnEmptyObjectSchema(): void {
		$schema = (new McpInputSchema())->normalise(null);

		$this->assertSame('object', $schema['type']);
		$this->assertEquals(new stdClass(), $schema['properties']);
		$this->assertInstanceOf(stdClass::class, $schema['properties']);
	}//end testAMissingSchemaBecomesAnEmptyObjectSchema()

	public function testATypelessSchemaIsTypedAsAnObjectAndKeepsItsProperties(): void {
		$schema = (new McpInputSchema())->normalise(['properties' => ['q' => ['type' => 'string']]]);

		$this->assertSame(['properties' => ['q' => ['type' => 'string']], 'type' => 'object'], $schema);
	}//end testATypelessSchemaIsTypedAsAnObjectAndKeepsItsProperties()

	public function testANonObjectSchemaGetsNoProperties(): void {
		$schema = (new McpInputSchema())->normalise(['type' => 'string']);

		$this->assertSame(['type' => 'string'], $schema);
	}//end testANonObjectSchemaGetsNoProperties()
}//end class
