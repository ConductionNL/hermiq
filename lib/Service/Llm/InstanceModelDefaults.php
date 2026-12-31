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
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1-6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

use InvalidArgumentException;

/**
 * Validate and read the instance's model defaults.
 *
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1-6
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
	 * @var array<string, mixed>
	 */
	public const DEFAULTS = [
		'fallbackChain' => [],
		'attemptsBeforeSwitch' => 1,
		'ensembleAllowed' => true,
		'referenceModels' => [],
		'mergeModel' => ['provider' => '', 'model' => ''],
	];

	/**
	 * Validate and normalise a `modelDefaults` patch against the configuration it is saved into.
	 *
	 * @param mixed                $raw    The submitted block.
	 * @param array<string, mixed> $config The llm configuration the block is saved with (stored merged with the patch).
	 *
	 * @return array<string, mixed> The block.
	 *
	 * @throws InvalidArgumentException When it is malformed or names a provider without a connection.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-the-instance-names-default-reference-models-req-mens-006
	 */
	public function normalise(mixed $raw, array $config): array {
		if (is_array($raw) === false) {
			throw new InvalidArgumentException('modelDefaults must be an object');
		}

		$stored = $this->fromConfig(config: $config);

		$block = $this->withPairs(block: $stored, raw: $raw, config: $config);

		if (array_key_exists('attemptsBeforeSwitch', $raw) === true) {
			$block['attemptsBeforeSwitch'] = $this->attempts(raw: $raw['attemptsBeforeSwitch']);
		}

		if (array_key_exists('ensembleAllowed', $raw) === true) {
			$block['ensembleAllowed'] = $this->flagOf(raw: $raw['ensembleAllowed']);
		}

		if (array_key_exists('mergeModel', $raw) === true) {
			$block['mergeModel'] = $this->mergeModelOf(raw: $raw['mergeModel'], config: $config);
		}

		return $block;
	}//end normalise()

	/**
	 * The stored block with the fallback chain and reference models the request names.
	 *
	 * @param array $block  The block so far.
	 * @param array $raw    The request's `modelDefaults` object.
	 * @param array $config The instance's connection configuration.
	 *
	 * @return array The block with the named lists replaced.
	 *
	 * @throws InvalidArgumentException When a named list is malformed.
	 */
	private function withPairs(array $block, array $raw, array $config): array {
		if (array_key_exists('fallbackChain', $raw) === true) {
			$block['fallbackChain'] = $this->pairs(raw: $raw['fallbackChain'], max: self::MAX_FALLBACKS, config: $config, label: 'fallbackChain');
		}

		if (array_key_exists('referenceModels', $raw) === true) {
			$block['referenceModels'] = $this->pairs(raw: $raw['referenceModels'], max: self::MAX_REFERENCES, config: $config, label: 'referenceModels');
		}

		return $block;
	}//end withPairs()

	/**
	 * A true-or-false setting.
	 *
	 * @param mixed $raw The raw value.
	 *
	 * @return bool The value.
	 *
	 * @throws InvalidArgumentException When it is not a boolean.
	 */
	private function flagOf(mixed $raw): bool {
		if (is_bool($raw) === false) {
			throw new InvalidArgumentException('ensembleAllowed must be true or false');
		}

		return $raw;
	}//end flagOf()

	/**
	 * The stored block, tolerant of anything malformed: a bad field reads as its default.
	 *
	 * @param array<string, mixed> $config The llm configuration.
	 *
	 * @return array<string, mixed> The block.
	 *
	 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1-6
	 */
	public function fromConfig(array $config): array {
		$raw = ($config[self::KEY] ?? []);
		if (is_array($raw) === false) {
			return self::DEFAULTS;
		}

		$attempts = ($raw['attemptsBeforeSwitch'] ?? 1);
		if (is_int($attempts) === false || $attempts < 1 || $attempts > self::MAX_ATTEMPTS) {
			$attempts = 1;
		}

		$merge = $this->storedPairs(raw: [($raw['mergeModel'] ?? null)]);

		return [
			'fallbackChain' => array_slice($this->storedPairs(raw: ($raw['fallbackChain'] ?? [])), 0, self::MAX_FALLBACKS),
			'attemptsBeforeSwitch' => $attempts,
			'ensembleAllowed' => (($raw['ensembleAllowed'] ?? true) !== false),
			'referenceModels' => array_slice($this->storedPairs(raw: ($raw['referenceModels'] ?? [])), 0, self::MAX_REFERENCES),
			'mergeModel' => ($merge[0] ?? self::DEFAULTS['mergeModel']),
		];
	}//end fromConfig()

	/**
	 * A submitted list of provider and model pairs, each for a connected provider.
	 *
	 * @param mixed                $raw     The submitted list.
	 * @param int                  $max     The most entries.
	 * @param array<string, mixed> $config  The llm configuration.
	 * @param string               $label   The field name, for the messages.
	 *
	 * @return list<array{provider: string, model: string}>
	 *
	 * @throws InvalidArgumentException When malformed, too long or not connected.
	 */
	private function pairs(mixed $raw, int $max, array $config, string $label): array {
		if ($raw === null) {
			return [];
		}

		$list = $this->listOf(raw: $raw, max: $max, label: $label);

		$pairs = [];
		foreach ($list as $entry) {
			$pairs[] = $this->pairOf(entry: $entry, config: $config, label: $label);
		}

		return $pairs;
	}//end pairs()

	/**
	 * A submitted list, checked for shape and length.
	 *
	 * @param mixed  $raw   The submitted value.
	 * @param int    $max   The most entries.
	 * @param string $label The field name, for the messages.
	 *
	 * @return list<mixed> The entries.
	 *
	 * @throws InvalidArgumentException When it is not a list or is too long.
	 */
	private function listOf(mixed $raw, int $max, string $label): array {
		if (is_array($raw) === false || array_is_list($raw) === false) {
			throw new InvalidArgumentException($label . ' must be a list of {provider, model} entries');
		}

		if (count($raw) > $max) {
			throw new InvalidArgumentException($label . ' names at most ' . $max . ' entries.');
		}

		return $raw;
	}//end listOf()

	/**
	 * One submitted pair. The model is required except for Nextcloud AI, which
	 * runs the model set up under Artificial intelligence.
	 *
	 * @param mixed                $entry   The submitted entry.
	 * @param array<string, mixed> $config  The llm configuration.
	 * @param string               $label   The field name, for the messages.
	 *
	 * @return array{provider: string, model: string}
	 *
	 * @throws InvalidArgumentException When malformed or not connected.
	 */
	private function pairOf(mixed $entry, array $config, string $label): array {
		if (is_array($entry) === false) {
			throw new InvalidArgumentException('Each entry of ' . $label . ' must be an object with provider and model');
		}

		$provider = $this->text(value: ($entry['provider'] ?? ''));
		$model = $this->text(value: ($entry['model'] ?? ''));
		if ($this->isIncomplete(provider: $provider, model: $model) === true) {
			throw new InvalidArgumentException('Each entry of ' . $label . ' names a provider and a model');
		}

		if ((new ProviderConnections())->isConnected(config: $config, provider: $provider) === false) {
			throw new InvalidArgumentException($this->notConnectedRefusal(label: $label));
		}

		return ['provider' => $provider, 'model' => $model];
	}//end pairOf()

	/**
	 * Whether an entry lacks a provider, or a model where the provider needs one.
	 *
	 * @param string $provider The provider key.
	 * @param string $model    The model id.
	 *
	 * @return bool
	 */
	private function isIncomplete(string $provider, string $model): bool {
		return $provider === '' || ($model === '' && $provider !== LlmSettingsHandler::DEFAULT_CHAT_PROVIDER);
	}//end isIncomplete()

	/**
	 * The refusal for a provider that is not connected, by the list it was named in.
	 *
	 * @param string $label The list label.
	 *
	 * @return string
	 */
	private function notConnectedRefusal(string $label): string {
		if ($label === 'fallbackChain') {
			return self::FALLBACK_NOT_CONNECTED;
		}

		return self::MODEL_NOT_CONNECTED;
	}//end notConnectedRefusal()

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
	private function mergeModelOf(mixed $raw, array $config): array {
		if ($raw === null || (is_array($raw) === true && $this->text(value: ($raw['provider'] ?? '')) === '')) {
			return self::DEFAULTS['mergeModel'];
		}

		return $this->pairOf(entry: $raw, config: $config, label: 'mergeModel');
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
	private function attempts(mixed $raw): int {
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
	private function storedPairs(mixed $raw): array {
		if (is_array($raw) === false) {
			return [];
		}

		$pairs = [];
		foreach ($raw as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			$provider = $this->text(value: ($entry['provider'] ?? ''));
			if ($provider !== '') {
				$pairs[] = ['provider' => $provider, 'model' => $this->text(value: ($entry['model'] ?? ''))];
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
	private function text(mixed $value): string {
		if (is_string($value) === false) {
			return '';
		}

		return trim($value);
	}//end text()
}//end class
