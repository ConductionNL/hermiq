<?php

/**
 * Hermiq AgentRowValues unit tests (legacy agent rows converted for OpenRegister).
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
 * @spec openspec/specs/agent-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair\Migration;

use OCA\Hermiq\Repair\Migration\AgentRowValues;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentRowValues.
 */
class AgentRowValuesTest extends TestCase {

	/**
	 * Column values convert to their declared type; null stays null.
	 *
	 * @return void
	 */
	public function testConvertValueByType(): void {
		$values = new AgentRowValues();

		self::assertSame(7, $values->convertValue('7', 'int'));
		self::assertSame(0.5, $values->convertValue('0.5', 'float'));
		self::assertTrue($values->convertValue('1', 'bool'));
		self::assertFalse($values->convertValue('0', 'bool'));
		self::assertSame(['a' => 1], $values->convertValue('{"a":1}', 'json'));
		self::assertSame('12', $values->convertValue(12, 'string'));
		self::assertNull($values->convertValue(null, 'int'));
	}//end testConvertValueByType()

	/**
	 * JSON columns accept arrays as-is and turn empty, non-string or broken JSON into null.
	 *
	 * @return void
	 */
	public function testDecodeJsonIsForgiving(): void {
		$values = new AgentRowValues();

		self::assertSame(['x'], $values->decodeJson(['x']));
		self::assertNull($values->decodeJson(''));
		self::assertNull($values->decodeJson(42));
		self::assertNull($values->decodeJson('{broken'));
		self::assertSame([1, 2], $values->decodeJson('[1,2]'));
	}//end testDecodeJsonIsForgiving()

	/**
	 * Empty strings and nulls read as absent.
	 *
	 * @return void
	 */
	public function testNullableReaders(): void {
		$values = new AgentRowValues();

		self::assertSame('u-1', $values->rowUuid(['uuid' => 'u-1']));
		self::assertNull($values->rowUuid(['uuid' => '']));
		self::assertNull($values->rowUuid([]));
		self::assertSame('0', $values->stringOrNull(0));
		self::assertNull($values->intOrNull(''));
		self::assertNull($values->intOrNull(null));
		self::assertSame(0, $values->intOrNull('0'));
	}//end testNullableReaders()

	/**
	 * Snake-case column names become camelCase property names.
	 *
	 * @return void
	 */
	public function testCamelCase(): void {
		$values = new AgentRowValues();

		self::assertSame('systemPrompt', $values->camelCase('system_prompt'));
		self::assertSame('maxToolCallsPerRun', $values->camelCase('max_tool_calls_per_run'));
		self::assertSame('name', $values->camelCase('name'));
	}//end testCamelCase()
}//end class
