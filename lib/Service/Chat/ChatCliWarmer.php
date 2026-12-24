<?php

/**
 * Hermiq: Pre-warming of an agent's pooled CLI process when a chat opens.
 *
 * Split out of ChatController, which keeps the route and the order of its checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-failed-warm-up-is-invisible-to-the-chat
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\ProviderFactoryInterface;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Starts the pooled CLI process of an agent ahead of its first turn.
 *
 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-failed-warm-up-is-invisible-to-the-chat
 */
class ChatCliWarmer {

	/**
	 * Constructor.
	 *
	 * @param ObjectService            $objectService   OpenRegister object read.
	 * @param ProviderFactoryInterface $providerFactory Pre-warms an agent's pooled CLI process.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ProviderFactoryInterface $providerFactory,
	) {
	}//end __construct()

	/**
	 * Warm the agent's CLI process for a conversation, when the agent runs on the CLI transport.
	 *
	 * @param string $agentUuid        The agent UUID.
	 * @param string $conversationUuid The conversation UUID.
	 *
	 * @return array{warmed: bool, reason?: string} Whether a process was warmed.
	 *
	 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-failed-warm-up-is-invisible-to-the-chat
	 */
	public function warm(string $agentUuid, string $conversationUuid): array {
		$agent = $this->objectService->find(
			id: $agentUuid,
			options: new ObjectFindOptions(register: 'hermiq', schema: 'agent')
		);
		if ($agent === null) {
			return ['warmed' => false];
		}

		$agentData = $agent->getObject();

		// Only the `cli` transport has a process to warm. Every other
		// provider is a plain HTTP call with nothing to pre-start.
		$driver = $this->driverFor(agentData: $agentData);
		if ($driver->provider !== 'anthropic' || $driver->executionMode !== 'cli') {
			return ['warmed' => false, 'reason' => 'not a cli agent'];
		}

		// Governed matches whether the agent actually holds tools, so the
		// warmed process carries the same argv the first turn will need.
		$tools = ($agentData['tools'] ?? []);
		$governed = (is_array($tools) === true && $tools !== []);

		$warmed = $this->providerFactory->warmAnthropicCli(
			credentialId: (string)$driver->credentialId,
			model: (string)$driver->model,
			agentId: $agentUuid,
			conversationId: $conversationUuid,
			governed: $governed
		);

		return ['warmed' => $warmed];
	}//end warm()

	/**
	 * The chat driver the agent's model resolves to.
	 *
	 * @param array<string, mixed> $agentData The agent payload.
	 *
	 * @return ChatDriver
	 *
	 * @spec openspec/changes/warm-start-and-cli-step-visibility/specs/warm-start-and-cli-step-visibility/spec.md#requirement-a-failed-warm-up-is-invisible-to-the-chat
	 */
	private function driverFor(array $agentData): ChatDriver {
		$llmConfig = $this->providerFactory->getLlmConfig();
		$model = $agentData['model'] ?? null;
		if (is_string($model) === false) {
			$model = null;
		}

		return $this->providerFactory->createChatDriver(
			llmConfig: $llmConfig,
			agentModel: $model,
			organisation: null
		);
	}//end driverFor()
}//end class
