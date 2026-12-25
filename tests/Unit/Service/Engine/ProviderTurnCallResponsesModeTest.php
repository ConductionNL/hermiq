<?php

/**
 * Unit tests for the Responses API mode of ProviderTurnCall.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-a-provider-can-run-in-responses-api-mode-with-governed-tools-req-pconn-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Tests\Support\ResponseTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An OpenAI-compatible provider in Responses API mode answers a turn through
 * callOpenAiResponses with the driver, the full history, the agent's functions
 * and the governed tool executor; it never goes through LLPhant.
 */
final class ProviderTurnCallResponsesModeTest extends TestCase {

	/**
	 * The Responses API driver gets the turn with its governed tools.
	 *
	 * @return void
	 */
	public function testResponsesModeRunsTheTurnWithGovernedTools(): void {
		$driver = new ChatDriver(provider: 'openai', chat: null, model: 'gpt-5', apiMode: ProviderFactory::API_MODE_RESPONSES);
		$captured = [];
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => null]);
		$factory->method('createChatDriver')->willReturn($driver);
		$factory->expects($this->never())->method('callNextcloudChat');
		$factory->expects($this->once())->method('callOpenAiResponses')->willReturnCallback(
			function (ChatDriver $driver, array $messageHistory, array $functions, ?callable $toolExecutor, ?int $maxToolCalls) use (&$captured): string {
				$captured = ['driver' => $driver, 'history' => $messageHistory, 'functions' => $functions, 'executor' => $toolExecutor];
				return 'Responses answer';
			}
		);

		$loop = $this->createMock(ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn(
			[['name' => 'get_weather', 'description' => 'Get weather', 'parameters' => ['type' => 'object', 'properties' => []]]]
		);

		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['prompt' => 'You are helpful.']);

		$handler = new ResponseGenerationHandler($factory, $loop, new NullLogger());
		$reply = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'weather in Paris?',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: $agent
		));

		$this->assertSame('Responses answer', $reply);
		$this->assertSame($driver, $captured['driver']);
		$this->assertSame('weather in Paris?', end($captured['history'])->content);
		$this->assertSame('get_weather', $captured['functions'][0]['name']);
		$this->assertIsCallable($captured['executor']);
	}//end testResponsesModeRunsTheTurnWithGovernedTools()
}//end class
