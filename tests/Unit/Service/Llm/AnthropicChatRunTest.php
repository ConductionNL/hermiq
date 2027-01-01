<?php

/**
 * Hermiq AnthropicChatRun unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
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
 * @spec openspec/specs/anthropic-agent-provider/spec.md#requirement-anthropic-is-a-selectable-chat-provider
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\AnthropicChatRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the defaults and the mutable settings of one Anthropic chat turn.
 */
#[CoversClass(\OCA\Hermiq\Service\Llm\AnthropicChatRun::class)]
class AnthropicChatRunTest extends TestCase {

	/**
	 * A new turn keeps the credential id and model it was built with.
	 *
	 * @return void
	 */
	public function testConstructorKeepsCredentialAndModel(): void {
		$run = new AnthropicChatRun('cred-uuid', 'claude-sonnet-5-5');

		self::assertSame('cred-uuid', $run->credentialId);
		self::assertSame('claude-sonnet-5-5', $run->model);
	}//end testConstructorKeepsCredentialAndModel()

	/**
	 * A new turn calls the Messages API over http with an API key and no limits.
	 *
	 * @return void
	 */
	public function testDefaultsAreAPlainHttpApiKeyTurn(): void {
		$run = new AnthropicChatRun('c', 'm');

		self::assertSame('http', $run->executionMode);
		self::assertSame('api_key', $run->authMode);
		self::assertNull($run->maxTokens);
		self::assertNull($run->maxToolCalls);
		self::assertNull($run->toolExecutor);
		self::assertNull($run->agentId);
		self::assertFalse($run->showReasoning);
		self::assertSame('', $run->baseUrl);
		self::assertSame('', $run->conversationId);
		self::assertSame('', $run->projectKey);
		self::assertSame([], $run->messageHistory);
		self::assertSame([], $run->functions);
	}//end testDefaultsAreAPlainHttpApiKeyTurn()

	/**
	 * The turn settings can be changed, and the tool executor stays callable.
	 *
	 * @return void
	 */
	public function testSettingsCanBeChanged(): void {
		$run = new AnthropicChatRun('c', 'm');
		$run->executionMode = 'cli';
		$run->authMode = 'oauth';
		$run->maxTokens = 2048;
		$run->maxToolCalls = 3;
		$run->showReasoning = true;
		$run->toolExecutor = static fn (string $name, array $input): string => $name . ':' . count($input);

		self::assertSame('cli', $run->executionMode);
		self::assertSame('oauth', $run->authMode);
		self::assertSame(2048, $run->maxTokens);
		self::assertSame(3, $run->maxToolCalls);
		self::assertTrue($run->showReasoning);
		self::assertSame('search:2', ($run->toolExecutor)('search', ['a' => 1, 'b' => 2]));
	}//end testSettingsCanBeChanged()

	/**
	 * The credential id and model are read-only once the turn is built.
	 *
	 * @return void
	 */
	public function testCredentialAndModelAreReadOnly(): void {
		$run = new AnthropicChatRun('c', 'm');

		$this->expectException(\Error::class);
		// @phpstan-ignore-next-line assigning a readonly property is the point of this test.
		$run->model = 'other';
	}//end testCredentialAndModelAreReadOnly()
}//end class
