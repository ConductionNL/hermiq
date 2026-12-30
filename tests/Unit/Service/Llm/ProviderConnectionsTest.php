<?php

/**
 * Whether a provider counts as connected on this instance.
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
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\LlmSettingsHandler;
use OCA\Hermiq\Service\Llm\ProviderConnections;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Nextcloud AI is always connected, an unknown provider never is, and the
 * others are connected by the chosen provider or by a stored field of their own.
 */
#[CoversClass(ProviderConnections::class)]
final class ProviderConnectionsTest extends TestCase {

	/**
	 * Configurations and the answer each gives.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}>
	 */
	public static function connections(): array {
		return [
			'nextcloud ai needs nothing'               => [[], LlmSettingsHandler::DEFAULT_CHAT_PROVIDER, true],
			'unknown provider is never connected'      => [['chatProvider' => 'mystery'], 'mystery', false],
			'nothing stored'                           => [[], 'openai', false],
			'chosen provider is connected'             => [['chatProvider' => ' anthropic '], 'anthropic', true],
			'openai with a credential'                 => [['openaiConfig' => ['credentialId' => 'c1']], 'openai', true],
			'openai with a model'                      => [['openaiConfig' => ['chatModel' => 'gpt']], 'openai', true],
			'openai with a base url'                   => [['openaiConfig' => ['baseUrl' => 'https://x']], 'openai', true],
			'openai with blank fields'                 => [['openaiConfig' => ['credentialId' => '  ', 'chatModel' => '']], 'openai', false],
			'ollama address alone does not count'      => [['ollamaConfig' => ['baseUrl' => 'http://localhost']], 'ollama', false],
			'ollama with a model'                      => [['ollamaConfig' => ['chatModel' => 'llama']], 'ollama', true],
			'compatible with a base url'               => [['openaiCompatibleConfig' => ['baseUrl' => 'https://x']], 'openai-compatible', true],
			'compatible with a credential only'        => [['openaiCompatibleConfig' => ['credentialId' => 'c1']], 'openai-compatible', false],
			'fireworks with a model'                   => [['fireworksConfig' => ['chatModel' => 'm']], 'fireworks', true],
			'fireworks with a base url only'           => [['fireworksConfig' => ['baseUrl' => 'https://x']], 'fireworks', false],
			'block that is not an array'               => [['openaiConfig' => 'oops'], 'openai', false],
			'non-string field'                         => [['openaiConfig' => ['credentialId' => 5]], 'openai', false],
		];
	}

	/**
	 * Each configuration gives its expected answer.
	 *
	 * @param array<string, mixed> $config   The llm configuration.
	 * @param string               $provider The provider id.
	 * @param bool                 $expected Whether it counts as connected.
	 *
	 * @return void
	 */
	#[DataProvider('connections')]
	public function testIsConnected(array $config, string $provider, bool $expected): void {
		self::assertSame(
			expected: $expected,
			actual: (new ProviderConnections())->isConnected(config: $config, provider: $provider)
		);
	}
}
