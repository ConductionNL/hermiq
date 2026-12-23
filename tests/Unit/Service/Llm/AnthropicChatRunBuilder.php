<?php

/**
 * Hermiq: builds an AnthropicChatRun for tests.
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
 * @spec openspec/specs/anthropic-agent-provider/spec.md#requirement-anthropic-is-a-selectable-chat-provider
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\AnthropicChatRun;

/**
 * Builds the input of ProviderFactory::callAnthropicChat() from named properties.
 *
 * @spec openspec/specs/anthropic-agent-provider/spec.md#requirement-anthropic-is-a-selectable-chat-provider
 */
final class AnthropicChatRunBuilder {

	/**
	 * An AnthropicChatRun for a credential and model, with property overrides.
	 *
	 * @param string               $credentialId The broker credential UUID.
	 * @param string               $model        The model identifier.
	 * @param array<string, mixed> $properties   AnthropicChatRun properties to set, by name.
	 *
	 * @return AnthropicChatRun
	 */
	public static function make(string $credentialId, string $model, array $properties=[]): AnthropicChatRun {
		$run = new AnthropicChatRun(credentialId: $credentialId, model: $model);
		foreach ($properties as $name => $value) {
			$run->$name = $value;
		}

		return $run;
	}//end make()
}//end class
