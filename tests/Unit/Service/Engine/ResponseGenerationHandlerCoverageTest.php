<?php

/**
 * Hermiq ResponseGenerationHandler: the Responses API path, a cooling first
 * provider, the provider disclosure and the LLPhant chat edges.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-a-failing-provider-cools-down-per-organisation-req-mfail-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use Exception;
use LLPhant\Chat\FunctionInfo\FunctionInfo;
use LLPhant\Chat\OpenAIChat;
use OCA\Hermiq\Service\AiFeature\FeatureProviderResolver;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\Engine\RunProviderRecord;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderCooldown;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Llm\ProviderUnavailableException;
use OCA\Hermiq\Service\Llm\ReasoningOllamaChat;
use OCA\Hermiq\Tests\Support\ResponseTurnArgs;
use OCA\Hermiq\Tests\Support\ToolSurfaceArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Hermiq\Service\Engine\ResponseGenerationHandler::class)]
#[UsesClass(\OCA\Hermiq\Mcp\ComputerToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentAvailability::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ChatDriverInputs::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\LlphantChatCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\PromptVariableResolver::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ProviderFallbackLoop::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ReferenceAnswerRound::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnPerformanceLog::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnSystemPrompt::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ProviderCallFailedException::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ReasoningOllamaChat::class)]
#[UsesClass(\OCA\Hermiq\Service\RetrievalScope\ValidatedMode::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ProviderTurnCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnSetup::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriverRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\AnthropicChatRun::class)]
final class ResponseGenerationHandlerCoverageTest extends TestCase {

	/**
	 * A provider factory resolving the given driver first.
	 *
	 * @param ChatDriver $driver The first driver.
	 *
	 * @return ProviderFactory&MockObject
	 */
	private function factory(ChatDriver $driver): ProviderFactory {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => $driver->provider]);
		$factory->method('createChatDriver')->willReturn($driver);
		$factory->method('lastCallUsage')->willReturn(['promptTokens' => 7, 'completionTokens' => 3]);
		$factory->method('instanceModelDefaults')->willReturn([]);
		return $factory;
	}//end factory()

	/**
	 * A tool loop offering one function and building the given infos.
	 *
	 * @param list<array<string, mixed>> $functions What the agent may call.
	 * @param array<int, FunctionInfo>   $infos     The governed infos.
	 * @param list<string>               $runIds    Collects the approval run of each build.
	 *
	 * @return ToolLoop
	 */
	private function loop(array $functions, array $infos=[], array &$runIds=[]): ToolLoop {
		$loop = $this->createMock(ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn($functions);
		$loop->method('buildFunctionInfos')->willReturnCallback(ToolSurfaceArgs::spread(
			static function (...$arguments) use ($infos, &$runIds): array {
				$runIds[] = $arguments[7];
				return $infos;
			}
		));
		return $loop;
	}//end loop()

	/**
	 * Run one plain turn.
	 *
	 * @param ResponseGenerationHandler $handler        The handler.
	 * @param ObjectEntity|null         $agent          The agent.
	 * @param RunTraceCollector|null    $trace          The trace.
	 * @param string                    $conversationId The conversation.
	 *
	 * @return string
	 */
	private static function turn(ResponseGenerationHandler $handler, ?ObjectEntity $agent=null, ?RunTraceCollector $trace=null, string $conversationId=''): string {
		return $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hoi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: $agent,
			trace: $trace,
			conversationId: $conversationId
		));
	}//end turn()

	/**
	 * A Responses-mode driver answers through callOpenAiResponses with governed tools,
	 * and the trace gets the disclosure and the tool-cap stop.
	 *
	 * @return void
	 */
	public function testAResponsesModeTurnRunsThroughTheResponsesCall(): void {
		$driver = new ChatDriver(provider: 'openai', chat: null, model: 'gpt-5', credentialId: 'c', baseUrl: 'https://api.openai.test', apiMode: ProviderFactory::API_MODE_RESPONSES);
		$factory = $this->factory(driver: $driver);
		$factory->method('lastCallHitToolCap')->willReturn(true);
		$factory->expects($this->once())->method('callOpenAiResponses')->willReturnCallback(
			function (...$arguments) use ($driver): string {
				$this->assertSame($driver, $arguments[0]);
				$this->assertNotNull($arguments[3]);
				$this->assertSame('{"error":"Unknown tool: nope"}', ($arguments[3])('nope', []));
				return 'Via responses.';
			}
		);

		$resolver = $this->createMock(FeatureProviderResolver::class);
		$resolver->expects($this->atLeastOnce())->method('disclosureFor')->with('', 'openai', 'gpt-5')->willReturn(['provider' => 'openai']);
		$record = $this->createMock(RunProviderRecord::class);
		$record->expects($this->atLeastOnce())->method('recordDisclosure')->with(['provider' => 'openai']);
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->method('providerRecord')->willReturn($record);
		$trace->expects($this->once())->method('recordStopWhen')->with(true, $this->anything());

		$runIds = [];
		$handler = new ResponseGenerationHandler(
			providerFactory: $factory,
			toolLoop: $this->loop(functions: [['name' => 'lookup']], runIds: $runIds),
			logger: new NullLogger(),
			featureResolver: $resolver
		);

		$this->assertSame('Via responses.', self::turn(handler: $handler, trace: $trace));
		$this->assertSame(7, $handler->lastUsage['promptTokens']);
		$this->assertArrayHasKey('llmSeconds', $handler->lastUsage);
		$this->assertSame([''], $runIds, 'A turn without a conversation has no approval run.');
	}//end testAResponsesModeTurnRunsThroughTheResponsesCall()

	/**
	 * A first provider that is cooling down is skipped and the hop answers.
	 *
	 * @return void
	 */
	public function testACoolingFirstProviderIsSkipped(): void {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('instanceModelDefaults')->willReturn([]);
		$factory->method('fallbackChainFor')->willReturn([['provider' => 'anthropic', 'model' => 'claude-small']]);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(provider: 'fireworks', chat: null, model: 'llama', credentialId: 'c', baseUrl: 'https://f')
		);
		$factory->method('createChatDriverForRequest')->willReturn(
			new ChatDriver(provider: 'anthropic', chat: null, model: 'claude-small', credentialId: 'c', baseUrl: 'https://a')
		);
		$factory->expects($this->never())->method('callFireworksChat');
		$factory->method('callAnthropicChat')->willReturn('From the hop.');
		$factory->method('lastCallUsage')->willReturn([]);

		$cooldown = $this->createMock(ProviderCooldown::class);
		$cooldown->method('isCooling')->willReturnCallback(static fn (string $organisation, string $provider): bool => $provider === 'fireworks');

		$handler = new ResponseGenerationHandler(
			providerFactory: $factory,
			toolLoop: $this->loop(functions: []),
			logger: new NullLogger(),
			cooldown: $cooldown
		);

		$this->assertSame('From the hop.', self::turn(handler: $handler));
	}//end testACoolingFirstProviderIsSkipped()

	/**
	 * An Ollama chat of an agent that shows reasoning is asked for it, and its reasoning is kept;
	 * the governed tools are set on the chat, approved for the conversation.
	 *
	 * @return void
	 */
	public function testAnOllamaChatIsAskedForReasoningAndGetsTheTools(): void {
		$info = $this->createMock(FunctionInfo::class);
		$chat = $this->getMockBuilder(ReasoningOllamaChat::class)->disableOriginalConstructor()->onlyMethods(['generateChat', 'setTools', 'setModelOption'])->getMock();
		$chat->expects($this->once())->method('setTools')->with([$info]);
		$chat->expects($this->once())->method('setModelOption')->with('think', true);
		$chat->method('generateChat')->willReturnCallback(
			static function () use ($chat): string {
				$chat->lastThinking = 'Eerst nadenken.';
				return 'Ollama answer.';
			}
		);

		$agent = new ObjectEntity();
		$agent->setObject(['showReasoning' => true]);
		$runIds = [];
		$handler = new ResponseGenerationHandler(
			providerFactory: $this->factory(driver: new ChatDriver(provider: 'ollama', chat: $chat, model: 'qwen3', credentialId: 'c', baseUrl: 'http://ollama')),
			toolLoop: $this->loop(functions: [['name' => 'lookup']], infos: [$info], runIds: $runIds),
			logger: new NullLogger()
		);

		$this->assertSame('Ollama answer.', self::turn(handler: $handler, agent: $agent, conversationId: 'conv-9'));
		$this->assertTrue($chat->asksForReasoning);
		$this->assertSame('Eerst nadenken.', $handler->lastReasoning);
		$this->assertSame(['conversation:conv-9'], $runIds);
	}//end testAnOllamaChatIsAskedForReasoningAndGetsTheTools()

	/**
	 * A driver without a chat instance fails the turn as unavailable.
	 *
	 * @return void
	 */
	public function testADriverWithoutAChatFailsTheTurn(): void {
		$factory = $this->factory(driver: new ChatDriver(provider: 'openai', chat: null, model: 'gpt-5', credentialId: 'c', baseUrl: 'https://o'));
		$factory->method('fallbackChainFor')->willReturn([]);
		$handler = new ResponseGenerationHandler(providerFactory: $factory, toolLoop: $this->loop(functions: []), logger: new NullLogger());

		try {
			self::turn(handler: $handler);
			$this->fail('The turn should fail.');
		} catch (Exception $e) {
			$this->assertInstanceOf(ProviderUnavailableException::class, $e->getPrevious());
			$this->assertStringContainsString('Provider openai returned no chat instance', $e->getMessage());
		}
	}//end testADriverWithoutAChatFailsTheTurn()
}//end class
