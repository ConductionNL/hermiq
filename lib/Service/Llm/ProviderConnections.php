<?php

/**
 * Hermiq ProviderConnections.
 *
 * Which chat providers the instance has a connection for, read from the stored
 * `hermiq.llm` configuration: a key, a model or an address of its own, or the
 * chosen chat provider. Mirrors the General tab's provider rows
 * (`adminProviderRows.js`), so the model defaults name only providers the card lists.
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
 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

/**
 * Whether a provider is connected on this instance.
 *
 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
 */
final class ProviderConnections {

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
	 * The stored fields that show a connection, per provider. Ollama's address has
	 * a default, so only a model counts there.
	 */
	private const CONNECTING_FIELDS = [
		'ollama' => ['chatModel'],
		'openai-compatible' => ['baseUrl', 'label'],
		'fireworks' => ['credentialId', 'chatModel'],
		'default' => ['credentialId', 'chatModel', 'baseUrl', 'model'],
	];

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
	public function isConnected(array $config, string $provider): bool {
		if ($provider === LlmSettingsHandler::DEFAULT_CHAT_PROVIDER) {
			return true;
		}

		$key = (self::BLOCKS[$provider] ?? null);
		if ($key === null) {
			return false;
		}

		if ($this->isChosen(config: $config, provider: $provider) === true) {
			return true;
		}

		return $this->hasConnectingField(block: ($config[$key] ?? []), provider: $provider);
	}//end isConnected()

	/**
	 * Whether the provider is the instance's chosen chat provider.
	 *
	 * @param array<string, mixed> $config   The llm configuration.
	 * @param string               $provider The provider id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	private function isChosen(array $config, string $provider): bool {
		return $this->text(value: ($config['chatProvider'] ?? '')) === $provider;
	}//end isChosen()

	/**
	 * Whether a provider's stored block holds a field that shows a connection.
	 *
	 * @param mixed  $block    The stored block.
	 * @param string $provider The provider id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
	 */
	private function hasConnectingField(mixed $block, string $provider): bool {
		if (is_array($block) === false) {
			return false;
		}

		foreach ((self::CONNECTING_FIELDS[$provider] ?? self::CONNECTING_FIELDS['default']) as $field) {
			if ($this->text(value: ($block[$field] ?? '')) !== '') {
				return true;
			}
		}

		return false;
	}//end hasConnectingField()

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
