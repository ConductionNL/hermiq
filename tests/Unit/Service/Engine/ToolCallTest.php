<?php

/**
 * Tests for ToolCall: the confirm-classified call's correlation id.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/agent-guardrails/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ToolCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The correlation id is stable across argument order and distinct per agent, tool and arguments.
 */
#[CoversClass(ToolCall::class)]
final class ToolCallTest extends TestCase {

	/**
	 * The same arguments in another key order give the same id, a sha256 of agent, tool and sorted arguments.
	 *
	 * @return void
	 */
	public function testArgumentOrderDoesNotChangeTheId(): void {
		$first  = new ToolCall(toolId: 'files.write', arguments: ['path' => '/a', 'body' => 'x']);
		$second = new ToolCall(toolId: 'files.write', arguments: ['body' => 'x', 'path' => '/a']);

		$encoded  = json_encode(value: ['agent-1', 'files.write', ['body' => 'x', 'path' => '/a']], flags: JSON_UNESCAPED_SLASHES);
		$expected = hash('sha256', (string)$encoded);
		self::assertSame(expected: $expected, actual: $first->correlationId(agentId: 'agent-1'));
		self::assertSame(expected: $expected, actual: $second->correlationId(agentId: 'agent-1'));
	}//end testArgumentOrderDoesNotChangeTheId()

	/**
	 * Another agent, tool or argument value gives another id.
	 *
	 * @return void
	 */
	public function testAgentToolAndArgumentsEachChangeTheId(): void {
		$base = (new ToolCall(toolId: 'files.write', arguments: ['path' => '/a']))->correlationId(agentId: 'agent-1');

		self::assertNotSame(expected: $base, actual: (new ToolCall(toolId: 'files.write', arguments: ['path' => '/a']))->correlationId(agentId: 'agent-2'));
		self::assertNotSame(expected: $base, actual: (new ToolCall(toolId: 'files.read', arguments: ['path' => '/a']))->correlationId(agentId: 'agent-1'));
		self::assertNotSame(expected: $base, actual: (new ToolCall(toolId: 'files.write', arguments: ['path' => '/b']))->correlationId(agentId: 'agent-1'));
	}//end testAgentToolAndArgumentsEachChangeTheId()
}//end class
