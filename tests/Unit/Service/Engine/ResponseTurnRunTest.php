<?php

/**
 * Tests for ResponseTurnRun::anthropicRun().
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Llm\ChatDriver;
use PHPUnit\Framework\TestCase;

/**
 * The Anthropic call carries the turn's driver and inputs.
 *
 * @spec openspec/changes/changes/cli-runner-text-turn-dispatch/specs/cli-execution-mode/spec.md#requirement-execution-mode-selects-the-anthropic-transport-and-defaults-to-http
 */
class ResponseTurnRunTest extends TestCase {

	/**
	 * The call takes the credential, model, transport and limits from the driver and the rest from the turn.
	 *
	 * @return void
	 */
	public function testTheAnthropicCallCarriesTheDriverAndTheTurn(): void {
		$run = new ResponseTurnRun(userMessage: 'Wanneer?', context: []);
		$run->messageHistory = ['history'];
		$run->conversationId = 'conv-1';
		$run->projectKey = 'omgevingsvisie-2040';
		$run->progress->driver = new ChatDriver(provider: 'anthropic', chat: null, model: 'claude-x', credentialId: 'cred-1', baseUrl: 'https://api.example', authMode: 'oauth', executionMode: 'cli', maxTokens: 512);
		$run->progress->functions = [['name' => 'lookup']];
		$run->progress->cliAgentId = 'agent-1';
		$executor = static fn (): string => 'done';

		$call = $run->anthropicRun(toolExecutor: $executor, maxToolCalls: 4, showReasoning: true);

		$this->assertSame(['cred-1', 'claude-x', 'https://api.example', 'oauth', 512, 'cli'], [$call->credentialId, $call->model, $call->baseUrl, $call->authMode, $call->maxTokens, $call->executionMode]);
		$this->assertSame(['history'], $call->messageHistory);
		$this->assertSame([['name' => 'lookup']], $call->functions);
		$this->assertSame($executor, $call->toolExecutor);
		$this->assertSame(['agent-1', 'conv-1', 4, 'omgevingsvisie-2040', true], [$call->agentId, $call->conversationId, $call->maxToolCalls, $call->projectKey, $call->showReasoning]);

	}//end testTheAnthropicCallCarriesTheDriverAndTheTurn()
}//end class
