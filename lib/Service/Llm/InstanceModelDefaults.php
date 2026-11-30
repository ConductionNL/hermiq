<?php

/**
 * Hermiq InstanceModelDefaults.
 *
 * The instance's model defaults in `hermiq.llm.modelDefaults`: the fallback
 * chain an organisation without its own falls back to, how often the first
 * provider is tried before a turn moves, whether several models may answer
 * together, the default reference models and the merging model. Each pair
 * names a provider the instance has a connection for.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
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
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

use InvalidArgumentException;

/**
 * Validate and read the instance's model defaults.
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
 */
final class InstanceModelDefaults {

	/**
	 * The key of the block inside `hermiq.llm`.
	 */
	public const KEY = 'modelDefaults';

	/**
	 * The most hops the instance chain names.
	 */
	public const MAX_FALLBACKS = 4;

	/**
	 * The most reference models the instance names.
	 */
	public const MAX_REFERENCES = 3;

	/**
	 * The most times the first provider is tried.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * The refusal of a fallback for a provider without a connection.
	 */
	public const FALLBACK_NOT_CONNECTED = 'A fallback names a provider that is not connected.';

	/**
	 * The refusal of a reference or merging model for a provider without a connection.
	 */
	public const MODEL_NOT_CONNECTED = 'A model names a provider that is not connected.';

	/**
	 * The block when nothing is stored: no chain, one attempt, ensembles allowed.
	 *
	 * @var array{fallbackChain: list<array{provider: string, model: string}>, attemptsBeforeSwitch: int, ensembleAllowed: bool, referenceModels: list<array{provider: string, model: string}>, mergeModel: array{provider: string, model: string}}
	 */
	public const DEFAULTS = [
		'fallbackChain' => [],
		'attemptsBeforeSwitch' => 1,
		'ensembleAllowed' => true,
		'referenceModels' => [],
		'mergeModel' => ['provider' => '', 'model' => ''],
	];

	/**
	 * The stored block of a provider, by provider id.
	 */
	private const BLOCKS = [
		'openai' => 'openaiConfig',
		'anthropic' => 'anthropicConfig',
		'openai-compatible' => 'openaiCompatibleConfig',
		'fireworks' => 'fireworksConfig',
		'ollama' => 'ollamaConfig',
	];

	/**
	 * Validate and normalise a `modelDefaults` patch against the configuration it is saved into.
	 *
	 * @param mixed                $raw    The submitted block.
	 * @param array<string, mixed> $config The llm configuration the block is saved with (stored merged with the patch).
	 *
	 * @return array{fallbackChain: list<array{provider: string, model: string}>, attemptsBeforeSwitch: int, ensembleAllowed: bool, referenceModels: list<array{provider: string, model: string}>, mergeModel: array{provider: string, model: string}} The block.
	 *
	 * @throws InvalidArgumentException When it is malformed or names a provider without a connection.
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 * @spec openspec/changes/admin-settings-tabs/specs/model-ensemble/spec.md#requirement-the-instance-names-default-reference-models-req-mens-006
	 */
	public static function normalise(mixed $raw, array $config): array {
		if (is_array($raw) === false) {
			throw new InvalidArgumentException('modelDefaults must be an object');
		}

		$stored = self::fromConfig(config: $config);

		$block = $stored;
		if (array_key_exists('fallbackChain', $raw) === true) {
			$block['fallbackChain'] = self::pairs(raw: $raw['fallbackChain'], max: self::MAX_FALLBACKS, config: $config, refusal: self::FALLBACK_NOT_CONNECTED, label: 'fallbackChain');
		}

		if (array_key_exists('referenceModels', $raw) === true) {
			$block['referenceModels'] = self::pairs(raw: $raw['referenceModels'], max: self::MAX_REFERENCES, config: $config, refusal: self::MODEL_NOT_CONNECTED, label: 'referenceModels');
		}

		if (array_key_exists('attemptsBeforeSwitch', $raw) === true) {
			$block['attemptsBeforeSwitch'] = self::attempts(raw: $raw['attemptsBeforeSwitch']);
		}

		if (array_key_exists('ensembleAllowed', $raw) === true) {
			if (is_bool($raw['ensembleAllowed']) === false) {
				throw new InvalidArgumentException('ensembleAllowed must be true or false');
			}

			$block['ensembleAllowed'] = $raw['ensembleAllowed'];
		}

		if (array_key_exists('mergeModel', $raw) === true) {
			$block['mergeModel'] = self::mergeModelOf(raw: $raw['mergeModel'], config: $config);
		}

		return $block;
	}//end normalise()

	/**
	 * The stored block, tolerant of anything malformed: a bad field reads as its default.
	 *
	 * @param array<string, mixed> $config The llm configuration.
	 *
	 * @return array{fallbackChain: list<array{provider: string, model: string}>, attemptsBeforeSwitch: int, ensembleAllowed: bool, referenceModels: list<array{provider: string, model: string}>, mergeModel: array{provider: string, model: string}} The block.
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1-6
	 */
	public static function fromConfig(array $config): array {
		$raw = ($config[self::KEY] ?? []);
		if (is_array($raw) === false) {
			return self::DEFAULTS;
		}

		$attempts = ($raw['attemptsBeforeSwitch'] ?? 1);
		if (is_int($attempts) === false || $attempts < 1 || $attempts > self::MAX_ATTEMPTS) {
			$attempts = 1;
		}

		$merge = self::storedPairs(raw: [($raw['mergeModel'] ?? null)]);

		return [
			'fallbackChain' => array_slice(self::storedPairs(raw: ($raw['fallbackChain'] ?? [])), 0, self::MAX_FALLBACKS),
			'attemptsBeforeSwitch' => $attempts,
			'ensembleAllowed' => (($raw['ensembleAllowed'] ?? true) !== false),
			'referenceModels' => array_slice(self::storedPairs(raw: ($raw['referenceModels'] ?? [])), 0, self::MAX_REFERENCES),
			'mergeModel' => ($merge[0] ?? self::DEFAULTS['mergeModel']),
		];
	}//end fromConfig()

	/**
	 * Whether the instance has a connection for a provider: a key, a model or an
	 * address of its own is stored, or it is the chosen chat provider. Ollama's
	 * address has a default, so only a model counts there. Nextcloud AI needs
	 * nothing in Hermiq and is always connected. Mirrors the General tab's
	 * provider rows (`adminProviderRows.js`).
	 *
	 * @param array<string, mixed> $config   The llm configuration.
	 * @param string               $provider The provider id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	public static function isConnected(array $config, string $provider): bool {
		if ($provider === LlmSettingsHandler::DEFAULT_CHAT_PROVIDER) {
			return true;
		}

		if (isset(self::BLOCKS[$provider]) === false) {
			return false;
		}

		if (self::text(value: ($config['chatProvider'] ?? '')) === $provider) {
			return true;
		}

		$block = ($config[self::BLOCKS[$provider]] ?? []);
		if (is_array($block) === false) {
			return false;
		}

		$fields = ['credentialId', 'chatModel', 'baseUrl', 'model'];
		if ($provider === 'ollama') {
			$fields = ['chatModel'];
		}

		if ($provider === 'openai-compatible') {
			$fields = ['baseUrl', 'label'];
		}

		if ($provider === 'fireworks') {
			$fields = ['credentialId', 'chatModel'];
		}

		foreach ($fields as $field) {
			if (self::text(value: ($block[$field] ?? '')) !== '') {
				return true;
			}
		}

		return false;
	}//end isConnected()

	/**
	 * A submitted list of provider and model pairs, each for a connected provider.
	 *
	 * @param mixed                $raw     The submitted list.
	 * @param int                  $max     The most entries.
	 * @param array<string, mixed> $config  The llm configuration.
	 * @param string               $refusal The refusal for a provider without a connection.
	 * @param string               $label   The field name, for the malformed message.
	 *
	 * @return list<array{provider: string, model: string}>
	 *
	 * @throws InvalidArgumentException When malformed, too long or not connected.
	 */
	private static function pairs(mixed $raw, int $max, array $config, string $refusal, string $label): array {
		if ($raw === null) {
			return [];
		}

		if (is_array($raw) === false || array_is_list($raw) === false) {
			throw new InvalidArgumentException($label . ' must be a list of {provider, model} entries');
		}

		if (count($raw) > $max) {
			throw new InvalidArgumentException($label . ' names at most ' . $max . ' entries.');
		}

		$pairs = [];
		foreach ($raw as $entry) {
			$pairs[] = self::pairOf(entry: $entry, config: $config, refusal: $refusal, label: $label);
		}

		return $pairs;
	}//end pairs()

	/**
	 * One submitted pair. The model is required except for Nextcloud AI, which
	 * runs the model set up under Artificial intelligence.
	 *
	 * @param mixed                $entry   The submitted entry.
	 * @param array<string, mixed> $config  The llm configuration.
	 * @param string               $refusal The refusal for a provider without a connection.
	 * @param string               $label   The field name, for the malformed message.
	 *
	 * @return array{provider: string, model: string}
	 *
	 * @throws InvalidArgumentException When malformed or not connected.
	 */
	private static function pairOf(mixed $entry, array $config, string $refusal, string $label): array {
		if (is_array($entry) === false) {
			throw new InvalidArgumentException('Each entry of ' . $label . ' must be an object with provider and model');
		}

		$provider = self::text(value: ($entry['provider'] ?? ''));
		$model = self::text(value: ($entry['model'] ?? ''));
		if ($provider === '' || ($model === '' && $provider !== LlmSettingsHandler::DEFAULT_CHAT_PROVIDER)) {
			throw new InvalidArgumentException('Each entry of ' . $label . ' names a provider and a model');
		}

		if (self::isConnected(config: $config, provider: $provider) === false) {
			throw new InvalidArgumentException($refusal);
		}

		return ['provider' => $provider, 'model' => $model];
	}//end pairOf()

	/**
	 * The submitted merging model; an empty provider clears it.
	 *
	 * @param mixed                $raw    The submitted value.
	 * @param array<string, mixed> $config The llm configuration.
	 *
	 * @return array{provider: string, model: string}
	 *
	 * @throws InvalidArgumentException When malformed or not connected.
	 */
	private static function mergeModelOf(mixed $raw, array $config): array {
		if ($raw === null || (is_array($raw) === true && self::text(value: ($raw['provider'] ?? '')) === '')) {
			return self::DEFAULTS['mergeModel'];
		}

		return self::pairOf(entry: $raw, config: $config, refusal: self::MODEL_NOT_CONNECTED, label: 'mergeModel');
	}//end mergeModelOf()

	/**
	 * The submitted number of attempts.
	 *
	 * @param mixed $raw The submitted value.
	 *
	 * @return int
	 *
	 * @throws InvalidArgumentException When it is not a whole number from 1 to 3.
	 */
	private static function attempts(mixed $raw): int {
		if (is_int($raw) === false || $raw < 1 || $raw > self::MAX_ATTEMPTS) {
			throw new InvalidArgumentException('attemptsBeforeSwitch must be a whole number from 1 to ' . self::MAX_ATTEMPTS . '.');
		}

		return $raw;
	}//end attempts()

	/**
	 * The well-formed pairs of a stored list; anything else is left out.
	 *
	 * @param mixed $raw The stored list.
	 *
	 * @return list<array{provider: string, model: string}>
	 */
	private static function storedPairs(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$pairs = [];
		foreach ($raw as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			$provider = self::text(value: ($entry['provider'] ?? ''));
			if ($provider !== '') {
				$pairs[] = ['provider' => $provider, 'model' => self::text(value: ($entry['model'] ?? ''))];
			}
		}

		return $pairs;
	}//end storedPairs()

	/**
	 * A trimmed string, '' for anything that is not one.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	private static function text(mixed $value): string {
		if (is_string($value) === false) {
			return '';
		}

		return trim($value);
	}//end text()
}//end class
