<?php

/**
 * Unit tests for SseDataLine.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller\Support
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller\Support;

use OCA\Hermiq\Controller\Support\SseDataLine;
use PHPUnit\Framework\TestCase;

/**
 * A payload becomes one `data:` line closed by a blank line, with JSON the client can read back.
 *
 * @covers \OCA\Hermiq\Controller\Support\SseDataLine
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-2
 */
final class SseDataLineTest extends TestCase {

	/**
	 * The line starts with `data: ` and ends the event with a blank line.
	 *
	 * @return void
	 */
	public function testEncodeWrapsPayloadAsDataLineEndingWithBlankLine(): void {
		$line = SseDataLine::encode(['type' => 'token', 'text' => 'hi']);

		$this->assertSame("data: {\"type\":\"token\",\"text\":\"hi\"}\n\n", $line);
	}//end testEncodeWrapsPayloadAsDataLineEndingWithBlankLine()

	/**
	 * The JSON after the prefix decodes back to the payload.
	 *
	 * @return void
	 */
	public function testEncodeRoundTripsThroughJson(): void {
		$payload = ['a' => 1, 'nested' => ['b' => true, 'c' => null]];

		$line = SseDataLine::encode($payload);

		$this->assertStringStartsWith('data: ', $line);
		$this->assertSame($payload, json_decode(trim(substr($line, 6)), true));
	}//end testEncodeRoundTripsThroughJson()

	/**
	 * Slashes and unicode stay readable, and a newline inside a value is escaped so it cannot split the event.
	 *
	 * @return void
	 */
	public function testEncodeKeepsSlashesAndUnicodeAndEscapesNewlines(): void {
		$line = SseDataLine::encode(['url' => 'a/b', 'word' => 'café', 'multi' => "one\ntwo"]);

		$this->assertStringContainsString('"url":"a/b"', $line);
		$this->assertStringContainsString('"word":"café"', $line);
		$this->assertStringContainsString('"multi":"one\ntwo"', $line);
		$this->assertSame(1, substr_count(rtrim($line, "\n"), 'data: '));
		$this->assertStringNotContainsString("\n", rtrim($line, "\n"));
	}//end testEncodeKeepsSlashesAndUnicodeAndEscapesNewlines()

	/**
	 * An empty payload still yields a well-formed line.
	 *
	 * @return void
	 */
	public function testEncodeEmptyPayload(): void {
		$this->assertSame("data: []\n\n", SseDataLine::encode([]));
	}//end testEncodeEmptyPayload()
}//end class
