<?php

/**
 * Unit tests for InstanceModelDefaults (admin-settings-tabs 1.6).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use InvalidArgumentException;
use OCA\Hermiq\Service\Llm\InstanceModelDefaults;
use PHPUnit\Framework\TestCase;

class InstanceModelDefaultsTest extends TestCase {

	/**
	 * An instance with Anthropic as its chat provider and a local Ollama model.
	 */
	private const CONFIG = [
		'chatProvider' => 'anthropic',
		'ollamaConfig' => ['url' => 'http://localhost:11434', 'chatModel' => 'qwen2.5'],
		'openaiConfig' => ['credentialId' => '', 'chatModel' => null, 'baseUrl' => ''],
		'fireworksConfig' => ['credentialId' => '', 'chatModel' => null, 'baseUrl' => 'https://api.fireworks.ai/inference/v1'],
		'openaiCompatibleConfig' => ['label' => 'Lab', 'baseUrl' => ''],
	];

	/**
	 * A whole block is normalised; Nextcloud AI needs no model.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	public function testAWholeBlockIsNormalised(): void {
		$block = (new InstanceModelDefaults())->normalise(
			raw: [
				'fallbackChain' => [['provider' => ' ollama ', 'model' => 'qwen2.5'], ['provider' => 'nextcloud', 'model' => '']],
				'attemptsBeforeSwitch' => 3,
				'ensembleAllowed' => false,
				'referenceModels' => [['provider' => 'anthropic', 'model' => 'claude-opus-4-8'], ['provider' => 'openai-compatible', 'model' => 'mistral']],
				'mergeModel' => ['provider' => 'anthropic', 'model' => 'claude-opus-4-8'],
			],
			config: self::CONFIG
		);

		$this->assertSame(
			expected: [
				'fallbackChain' => [['provider' => 'ollama', 'model' => 'qwen2.5'], ['provider' => 'nextcloud', 'model' => '']],
				'attemptsBeforeSwitch' => 3,
				'ensembleAllowed' => false,
				'referenceModels' => [['provider' => 'anthropic', 'model' => 'claude-opus-4-8'], ['provider' => 'openai-compatible', 'model' => 'mistral']],
				'mergeModel' => ['provider' => 'anthropic', 'model' => 'claude-opus-4-8'],
			],
			actual: $block
		);
	}//end testAWholeBlockIsNormalised()

	/**
	 * A partial patch keeps the stored fields; a null list and an empty merging provider clear.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
	 */
	public function testAPatchKeepsTheStoredFields(): void {
		$config = self::CONFIG + [
			'modelDefaults' => [
				'fallbackChain' => [['provider' => 'ollama', 'model' => 'qwen2.5']],
				'attemptsBeforeSwitch' => 2,
				'ensembleAllowed' => true,
				'referenceModels' => [['provider' => 'ollama', 'model' => 'qwen2.5']],
				'mergeModel' => ['provider' => 'ollama', 'model' => 'qwen2.5'],
			],
		];

		$block = (new InstanceModelDefaults())->normalise(raw: ['referenceModels' => null, 'mergeModel' => ['provider' => '']], config: $config);

		$this->assertSame(expected: [['provider' => 'ollama', 'model' => 'qwen2.5']], actual: $block['fallbackChain']);
		$this->assertSame(expected: 2, actual: $block['attemptsBeforeSwitch']);
		$this->assertSame(expected: [], actual: $block['referenceModels']);
		$this->assertSame(expected: ['provider' => '', 'model' => ''], actual: $block['mergeModel']);
	}//end testAPatchKeepsTheStoredFields()

	/**
	 * Each malformed or unconnected value is refused with its own message.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#scenario-a-hop-for-a-provider-that-is-not-connected-is-refused-on-save
	 * @spec openspec/changes/admin-settings-tabs/specs/model-ensemble/spec.md#scenario-a-reference-model-for-a-provider-that-is-not-connected-is-refused-on-save
	 */
	public function testRefusals(): void {
		$cases = [
			[['fallbackChain' => [['provider' => 'fireworks', 'model' => 'llama']]], InstanceModelDefaults::FALLBACK_NOT_CONNECTED],
			[['referenceModels' => [['provider' => 'openai', 'model' => 'gpt-4o']]], InstanceModelDefaults::MODEL_NOT_CONNECTED],
			[['mergeModel' => ['provider' => 'unknown', 'model' => 'x']], InstanceModelDefaults::MODEL_NOT_CONNECTED],
			[['fallbackChain' => array_fill(0, 5, ['provider' => 'ollama', 'model' => 'qwen2.5'])], 'fallbackChain names at most 4 entries.'],
			[['referenceModels' => array_fill(0, 4, ['provider' => 'ollama', 'model' => 'qwen2.5'])], 'referenceModels names at most 3 entries.'],
			[['fallbackChain' => ['a' => ['provider' => 'ollama']]], 'fallbackChain must be a list of {provider, model} entries'],
			[['fallbackChain' => ['x']], 'Each entry of fallbackChain must be an object with provider and model'],
			[['fallbackChain' => [['provider' => 'ollama', 'model' => '']]], 'Each entry of fallbackChain names a provider and a model'],
			[['attemptsBeforeSwitch' => 4], 'attemptsBeforeSwitch must be a whole number from 1 to 3.'],
			[['attemptsBeforeSwitch' => '2'], 'attemptsBeforeSwitch must be a whole number from 1 to 3.'],
			[['ensembleAllowed' => 'yes'], 'ensembleAllowed must be true or false'],
			['not-an-object', 'modelDefaults must be an object'],
		];
		foreach ($cases as [$raw, $message]) {
			try {
				(new InstanceModelDefaults())->normalise(raw: $raw, config: self::CONFIG);
				$this->fail(message: 'Refused: '.$message);
			} catch (InvalidArgumentException $e) {
				$this->assertSame(expected: $message, actual: $e->getMessage());
			}
		}
	}//end testRefusals()

	/**
	 * A stored block is read tolerantly: a bad field reads as its default.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
	 */
	public function testAStoredBlockIsReadTolerantly(): void {
		$this->assertSame(expected: InstanceModelDefaults::DEFAULTS, actual: (new InstanceModelDefaults())->fromConfig(config: []));
		$this->assertSame(expected: InstanceModelDefaults::DEFAULTS, actual: (new InstanceModelDefaults())->fromConfig(config: ['modelDefaults' => 'x']));

		$read = (new InstanceModelDefaults())->fromConfig(
			config: [
				'modelDefaults' => [
					'fallbackChain' => [['provider' => 'ollama', 'model' => 'a'], 'x', ['model' => 'b'], ['provider' => 'p2', 'model' => 'c'], ['provider' => 'p3'], ['provider' => 'p4'], ['provider' => 'p5']],
					'attemptsBeforeSwitch' => 9,
					'ensembleAllowed' => false,
					'referenceModels' => 'x',
					'mergeModel' => 'x',
				],
			]
		);

		$this->assertCount(expectedCount: 4, haystack: $read['fallbackChain']);
		$this->assertSame(expected: ['provider' => 'p3', 'model' => ''], actual: $read['fallbackChain'][2]);
		$this->assertSame(expected: 1, actual: $read['attemptsBeforeSwitch']);
		$this->assertFalse(condition: $read['ensembleAllowed']);
		$this->assertSame(expected: [], actual: $read['referenceModels']);
		$this->assertSame(expected: ['provider' => '', 'model' => ''], actual: $read['mergeModel']);
	}//end testAStoredBlockIsReadTolerantly()

	/**
	 * Which providers count as connected.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	public function testConnectedProviders(): void {
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: [], provider: 'nextcloud'));
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'anthropic'));
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'ollama'));
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'openai-compatible'));
		$this->assertFalse(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'openai'));
		$this->assertFalse(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'fireworks'));
		$this->assertFalse(condition: (new InstanceModelDefaults())->isConnected(config: ['ollamaConfig' => ['url' => 'http://localhost:11434']], provider: 'ollama'));
		$this->assertFalse(condition: (new InstanceModelDefaults())->isConnected(config: ['openaiConfig' => 'x'], provider: 'openai'));
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: ['fireworksConfig' => ['credentialId' => 'c-1']], provider: 'fireworks'));
		$this->assertTrue(condition: (new InstanceModelDefaults())->isConnected(config: ['openaiConfig' => ['baseUrl' => 'https://llm.example']], provider: 'openai'));
		$this->assertFalse(condition: (new InstanceModelDefaults())->isConnected(config: self::CONFIG, provider: 'unknown'));
	}//end testConnectedProviders()
}//end class
