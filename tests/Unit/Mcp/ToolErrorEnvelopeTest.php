<?php

/**
 * Hermiq ToolErrorEnvelope unit tests (the structured error result of the MCP tools).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\ToolErrorEnvelope;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ToolErrorEnvelope.
 */
class ToolErrorEnvelopeTest extends TestCase {

	/**
	 * The envelope holds exactly the given code and message under a single error key.
	 *
	 * @return void
	 */
	public function testBuildWrapsCodeAndMessage(): void {
		$envelope = (new ToolErrorEnvelope())->build(code: 'not_found', message: 'No such agent.');

		$this->assertSame(['error' => ['code' => 'not_found', 'message' => 'No such agent.']], $envelope);
	}//end testBuildWrapsCodeAndMessage()

	/**
	 * Two different errors never share state: each build returns its own values.
	 *
	 * @return void
	 */
	public function testBuildDoesNotLeakBetweenCalls(): void {
		$builder = new ToolErrorEnvelope();
		$first   = $builder->build('a', 'first');
		$second  = $builder->build('b', 'second');

		$this->assertSame('a', $first['error']['code']);
		$this->assertSame('second', $second['error']['message']);
	}//end testBuildDoesNotLeakBetweenCalls()

	/**
	 * A tool called without an agent context gets the no_agent_context code and a message saying so.
	 *
	 * @return void
	 */
	public function testNoAgentContextNamesTheMissingContext(): void {
		$envelope = (new ToolErrorEnvelope())->noAgentContext();

		$this->assertSame('no_agent_context', $envelope['error']['code']);
		$this->assertSame(
			'This tool requires an agent context and cannot be called outside an agent run.',
			$envelope['error']['message']
		);
		$this->assertSame(['error'], array_keys($envelope));
	}//end testNoAgentContextNamesTheMissingContext()
}//end class
