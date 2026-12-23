<?php

/**
 * Unit tests for ResponseGenerationHandler (agent-engine-port).
 *
 * Covers the orchestration around the LLM call without network: system-prompt
 * assembly (agent prompt, CnAiContext bullets, RAG context block) captured via the
 * Fireworks direct-HTTP path, agent model/temperature forwarding into the
 * provider factory, per-run usage exposure (`lastUsage`), the nextcloud-driver
 * chat scope guard, and error wrapping.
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
 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
 * @spec openspec/changes/agent-engine-port/tasks.md#task-2-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use Exception;
use LLPhant\Chat\Enums\ChatRole;
use LLPhant\Chat\OpenAIChat;
use OCA\Hermiq\Service\Engine\ProviderTurnCall;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Llm\AgentModelChoice;
use OCA\Hermiq\Service\Llm\AnthropicChatRun;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ChatDriverRequest;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Llm\ProviderUnavailableException;
use OCA\OpenRegister\Db\ObjectEntity;
use OpenAI\Responses\Chat\CreateResponse;
use OpenAI\Responses\Meta\MetaInformation;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for the response generation orchestration.
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
 */
class ResponseGenerationHandlerTest extends TestCase {
	/**
	 * An Agent ObjectEntity.
	 *
	 * @param array<string, mixed> $payload Agent fields.
	 *
	 * @return ObjectEntity
	 */
	private function agent(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('agent-1');
		$entity->setObject($payload);
		return $entity;
	}//end agent()

	/**
	 * A ToolLoop mock returning no functions.
	 *
	 * @return ToolLoop
	 */
	private function toollessLoop(): ToolLoop {
		$loop = $this->createMock(ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn([]);
		return $loop;
	}//end toollessLoop()

	/**
	 * The Fireworks path assembles the system prompt (agent prompt + CnAiContext
	 * bullets + RAG context) as the FIRST message and the user message LAST, and
	 * forwards agent model/temperature into the provider factory.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
	 */
	public function testFireworksPathAssemblesPromptAndForwardsOverrides(): void {
		$capturedHistory = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->expects($this->once())
			->method('createChatDriver')
			->with(
				['chatProvider' => 'fireworks'],
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->callback(static fn (AgentModelChoice $agent): bool => $agent->model === 'llama-custom' && $agent->temperature === 0.2)
			)
			->willReturn(
				new ChatDriver(
					provider: 'fireworks',
					chat: null,
					model: 'llama-custom',
					credentialId: 'cred-uuid-fireworks',
					baseUrl: 'https://api.fireworks.ai/inference/v1'
				)
			);
		$factory->method('callFireworksChat')->willReturnCallback(
			function (string $credentialId, string $model, string $baseUrl, array $messageHistory) use (&$capturedHistory): string {
				$capturedHistory = $messageHistory;
				return 'The answer.';
			}
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());

		$response = $handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'What now?', context: [
				'text' => 'Doc excerpt.',
				'sources' => [],
			], properties: ['messageHistory' => [], 'agent' => $this->agent(
				[
					'prompt' => 'You are the meeting assistant.',
					'model' => 'llama-custom',
					'temperature' => 0.2,
				]
			), 'cnAiContext' => ['app' => 'decidesk', 'view' => 'meetings']]));

		$this->assertSame('The answer.', $response);

		$this->assertNotNull($capturedHistory);
		$system = $capturedHistory[0];
		$this->assertSame(ChatRole::System, $system->role);
		$this->assertSame('You are the meeting assistant.', $system->content);
		// The app context and the retrieved context are the per-turn system block.
		$perTurn = $capturedHistory[1];
		$this->assertSame(ChatRole::System, $perTurn->role);
		$this->assertStringContainsString('CURRENT APP CONTEXT', $perTurn->content);
		$this->assertStringContainsString('- app: decidesk', $perTurn->content);
		$this->assertStringContainsString("CONTEXT:\nDoc excerpt.", $perTurn->content);

		$last = $capturedHistory[count($capturedHistory) - 1];
		$this->assertSame(ChatRole::User, $last->role);
		$this->assertSame('What now?', $last->content);

		// llmSeconds is recorded next to whatever usage Fireworks reported (none here).
		$this->assertArrayHasKey('llmSeconds', $handler->lastUsage);

	}//end testFireworksPathAssemblesPromptAndForwardsOverrides()

	/**
	 * The Anthropic path wires a `toolExecutor` into callAnthropicChat when the
	 * agent has tools: the executor runs a requested tool by (name, input)
	 * through the SAME governed FunctionInfo the LLPhant path uses, and returns
	 * a clear error for an unknown tool name.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/anthropic-agent-provider/specs/anthropic-agent-provider/spec.md#requirement-anthropic-is-a-selectable-chat-provider
	 */
	public function testAnthropicPathWiresGovernedToolExecutor(): void {
		$capturedExecutor = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'anthropic']);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(
				provider: 'anthropic',
				chat: null,
				model: 'claude-opus-4-8',
				credentialId: 'cred-anthropic',
				baseUrl: 'https://api.anthropic.com/v1',
				authMode: 'api_key'
			)
		);
		$factory->method('callAnthropicChat')->willReturnCallback(
			function (AnthropicChatRun $run) use (&$capturedExecutor): string {
				$capturedExecutor = $run->toolExecutor;
				return 'done.';
			}
		);

		// A tool instance whose method-call (via __call, since the named tool
		// method is not declared) echoes its input — mirroring how LLPhant's
		// FunctionInfo::callWithArguments() dispatches into FacadeToolInvoker.
		$toolInstance = new class {
			/**
			 * @param string $name Tool name.
			 * @param array<string, mixed> $args Named arguments.
			 *
			 * @return string
			 */
			public function __call(string $name, array $args): string {
				return 'weather:' . ((string)($args['city'] ?? '?'));
			}//end __call()
		};
		$functionInfo = new \LLPhant\Chat\FunctionInfo\FunctionInfo('get_weather', $toolInstance, 'Get weather', []);

		$loop = $this->createMock(ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn(
			[['name' => 'get_weather', 'description' => 'Get weather', 'parameters' => ['type' => 'object', 'properties' => []]]]
		);
		$loop->method('buildFunctionInfos')->willReturn([$functionInfo]);

		$handler = new ResponseGenerationHandler($factory, $loop, new NullLogger());
		$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'weather in Paris?', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent(['prompt' => 'You are helpful.']), 'cnAiContext' => []]));

		$this->assertIsCallable($capturedExecutor, 'A toolExecutor must be passed when the agent has tools.');
		$this->assertSame('weather:Paris', $capturedExecutor(toolName: 'get_weather', toolInput: ['city' => 'Paris']));
		$this->assertSame('{"error":"Unknown tool: nope"}', $capturedExecutor(toolName: 'nope', toolInput: []));

	}//end testAnthropicPathWiresGovernedToolExecutor()

	/**
	 * The agent's "Show the model's reasoning" reaches the Anthropic call only when it
	 * is a stored true, and the reasoning and the size of the prompt are exposed after it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-the-models-reasoning-is-shown-only-when-the-owner-allows-it-and-the-provider-returns-it-req-atrn-003
	 */
	public function testTheReasoningSwitchReachesAnthropicAndTheReasoningIsExposed(): void {
		foreach ([[true, true], ['yes', false], [null, false]] as [$stored, $expected]) {
			$asked = null;
			$factory = $this->createMock(ProviderFactory::class);
			$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'anthropic']);
			$factory->method('createChatDriver')->willReturn(
				new ChatDriver(provider: 'anthropic', chat: null, model: 'claude-x', credentialId: 'cred', baseUrl: 'https://api.anthropic.com/v1', authMode: 'api_key')
			);
			$factory->method('callAnthropicChat')->willReturnCallback(
				function (AnthropicChatRun $run) use (&$asked): string {
					$asked = $run->showReasoning;
					return 'answer.';
				}
			);
			$factory->method('lastCallReasoning')->willReturn('thought');
			$factory->method('lastCallUsage')->willReturn([]);

			$agentData = ['prompt' => 'Be brief.'];
			if ($stored !== null) {
				$agentData['showReasoning'] = $stored;
			}

			$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
			$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Compare A and B', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent($agentData), 'cnAiContext' => []]));

			$this->assertSame($expected, $asked, 'stored ' . json_encode($stored));
			$this->assertSame('thought', $handler->lastReasoning);
			$this->assertSame('anthropic', $handler->lastPrompt['provider']);
			$this->assertSame('claude-x', $handler->lastPrompt['model']);
			$this->assertGreaterThan(mb_strlen('Compare A and B'), $handler->lastPrompt['promptCharacters']);
		}//end foreach
	}//end testTheReasoningSwitchReachesAnthropicAndTheReasoningIsExposed()

	/**
	 * The prompt size counts the characters of every message, multibyte-aware.
	 *
	 * @return void
	 */
	public function testThePromptCharactersCountEveryMessage(): void {
		$this->assertSame(
			8,
			ProviderTurnCall::promptCharacters(
				messageHistory: [\LLPhant\Chat\Message::system('ééé'), \LLPhant\Chat\Message::user('hello'), 'not a message']
			)
		);
	}//end testThePromptCharactersCountEveryMessage()

	/**
	 * Nextcloud AI runs chat and agent turns (use-nextcloud-ai-settings): the turn goes
	 * to callNextcloudChat with the full history, the agent's functions and a governed
	 * tool executor, and its reply is the answer. On the old code this driver was
	 * refused with "background work only".
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-4
	 */
	public function testNextcloudDriverRunsChatWithGovernedTools(): void {
		$captured = [];
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => null]);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(provider: 'nextcloud', chat: null, model: 'core:text2text')
		);
		$factory->expects($this->once())->method('callNextcloudChat')->willReturnCallback(
			function (array $messageHistory, array $functions, ?callable $toolExecutor, ?int $maxToolCalls) use (&$captured): string {
				$captured = ['history' => $messageHistory, 'functions' => $functions, 'executor' => $toolExecutor];
				return 'Nextcloud AI answer';
			}
		);

		$toolInstance = new class {
			/**
			 * @param string $name Tool name.
			 * @param array<string, mixed> $args Named arguments.
			 *
			 * @return string
			 */
			public function __call(string $name, array $args): string {
				return 'weather:' . ((string)($args['city'] ?? '?'));
			}//end __call()
		};
		$functionInfo = new \LLPhant\Chat\FunctionInfo\FunctionInfo('get_weather', $toolInstance, 'Get weather', []);

		$loop = $this->createMock(ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn(
			[['name' => 'get_weather', 'description' => 'Get weather', 'parameters' => ['type' => 'object', 'properties' => []]]]
		);
		$loop->method('buildFunctionInfos')->willReturn([$functionInfo]);

		$handler = new ResponseGenerationHandler($factory, $loop, new NullLogger());
		$reply = $handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'weather in Paris?', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent(['prompt' => 'You are helpful.'])]));

		$this->assertSame('Nextcloud AI answer', $reply);
		$this->assertSame(ChatRole::System, $captured['history'][0]->role);
		$this->assertSame('weather in Paris?', end($captured['history'])->content);
		$this->assertSame('get_weather', $captured['functions'][0]['name']);
		$this->assertIsCallable($captured['executor']);
		$this->assertSame('weather:Paris', ($captured['executor'])('get_weather', ['city' => 'Paris']));

	}//end testNextcloudDriverRunsChatWithGovernedTools()

	/**
	 * Provider unavailability surfaces as a wrapped, catchable Exception (the
	 * ported "Failed to generate response" contract).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-2-1
	 */
	public function testProviderUnavailableIsWrapped(): void {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => null]);
		$factory->method('createChatDriver')->willThrowException(
			new ProviderUnavailableException('Chat provider is not configured', 503)
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Failed to generate response: Chat provider is not configured');
		$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => null]));

	}//end testProviderUnavailableIsWrapped()

	/**
	 * The agent's pinned credentials reach the provider factory, and a refusal there
	 * stops the turn before any model is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-a-pinned-credential-goes-first-and-is-never-bypassed-req-agcred-002
	 */
	public function testTheAgentsPinsReachTheFactoryAndARefusalStopsTheTurn(): void {
		$seen = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('createChatDriver')->willReturnCallback(
			function (...$args) use (&$seen): ChatDriver {
				$seen = $args;
				throw new \OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException(provider: 'fireworks');
			}
		);
		$factory->expects($this->never())->method('callFireworksChat');

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());

		try {
			$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent(['credentialIds' => ['fireworks' => 'cred-fw', 'openai' => '', 'bad' => 7]])]));
			$this->fail('A refused pin must stop the turn.');
		} catch (Exception $e) {
			$this->assertInstanceOf(\OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException::class, $e->getPrevious());
		}

		// The agent's credentialIds are passed as stored; the resolver
		// reads only non-empty string pins (CredentialScopeResolverTest).
		$this->assertSame(['fireworks' => 'cred-fw', 'openai' => '', 'bad' => 7], $seen[5]->credentialIds ?? null);

	}//end testTheAgentsPinsReachTheFactoryAndARefusalStopsTheTurn()

	/**
	 * The turn's attachments reach the provider factory as file ids, so each one is
	 * checked by the feature's gates before any model is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-an-attachment-is-read-as-the-person-who-sent-it-req-catt-003
	 */
	public function testTheTurnsAttachmentsReachTheFactory(): void {
		$seen = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('createChatDriver')->willReturnCallback(
			function (...$args) use (&$seen): ChatDriver {
				$seen = $args;
				throw new \RuntimeException('stop before the model');
			}
		);
		$factory->expects($this->never())->method('callFireworksChat');

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());

		try {
			$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Vat samen', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent([]), 'attachments' => [
					['fileId' => 48213, 'name' => 'offerte.pdf', 'mimeType' => 'application/pdf', 'size' => 1, 'origin' => 'files'],
					['fileId' => 501, 'name' => 'dak.jpg', 'mimeType' => 'image/jpeg', 'size' => 1, 'origin' => 'upload'],
				]]));
			$this->fail('The sentinel did not stop the turn.');
		} catch (Exception) {
			// Expected: the factory double stops the turn.
		}

		// The fifth argument is attachmentReferences.
		$this->assertSame(['48213', '501'], $seen[4] ?? null);

	}//end testTheTurnsAttachmentsReachTheFactory()

	/**
	 * Characterisation of the driver inputs: the agent's model, temperature,
	 * positive output ceiling, organisation and AI feature, and the first
	 * non-empty document reference of the context snapshot, in that order.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
	 */
	public function testTheAgentsSettingsAndTheDocumentReachTheFactory(): void {
		$seen = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('createChatDriver')->willReturnCallback(
			function (...$args) use (&$seen): ChatDriver {
				$seen = $args;
				throw new \RuntimeException('stop before the model');
			}
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
		$agent = $this->agent(['model' => 'm-1', 'temperature' => '0.5', 'maxTokens' => '900', 'aiFeature' => 'summarise']);
		$agent->setOrganisation('org-7');

		try {
			$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $agent, 'cnAiContext' => ['fileId' => '  ', 'documentId' => ' doc-9 ', 'objectId' => 'obj-1']]));
			$this->fail('The sentinel did not stop the turn.');
		} catch (Exception $e) {
			$this->assertSame('Failed to generate response: stop before the model', $e->getMessage());
		}

		$this->assertSame(['chatProvider' => 'fireworks'], $seen[0]);
		$this->assertSame('org-7', $seen[1]);
		$this->assertSame('summarise', $seen[2]);
		$this->assertSame('doc-9', $seen[3]);
		$this->assertSame([], $seen[4]);
		$this->assertSame('m-1', $seen[5]->model);
		$this->assertSame(0.5, $seen[5]->temperature);
		$this->assertSame(900, $seen[5]->maxTokens);
		$this->assertSame([], $seen[5]->credentialIds);

	}//end testTheAgentsSettingsAndTheDocumentReachTheFactory()

	/**
	 * Characterisation of the unset driver inputs: a non-string model, a
	 * non-numeric temperature, a non-positive ceiling and a blank AI feature are
	 * all null, and an agent-less turn has no organisation.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
	 */
	public function testUnsetAgentSettingsReachTheFactoryAsNull(): void {
		$seen = [];
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn([]);
		$factory->method('createChatDriver')->willReturnCallback(
			function (...$args) use (&$seen): ChatDriver {
				$seen[] = $args;
				throw new \RuntimeException('stop before the model');
			}
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
		$agents = [
			$this->agent(['model' => 7, 'temperature' => 'warm', 'maxTokens' => 0, 'aiFeature' => '  ']),
			null,
		];
		foreach ($agents as $agent) {
			try {
				$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $agent, 'cnAiContext' => ['objectId' => ['not' => 'scalar']]]));
			} catch (Exception) {
				// Expected: the factory double stops the turn.
			}
		}

		$this->assertEquals([[], '', null, null, [], new AgentModelChoice(credentialIds: [])], $seen[0]);
		$this->assertEquals([[], null, null, null, [], new AgentModelChoice(credentialIds: [])], $seen[1]);

	}//end testUnsetAgentSettingsReachTheFactoryAsNull()

	/**
	 * Characterisation of the stopped turn: a TurnStoppedException raised during
	 * the model call ends the turn with its message and a full stop, unwrapped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-a-run-in-progress-stops-when-its-agent-is-switched-off-req-agoff-003
	 */
	public function testAStoppedTurnEndsWithItsMessage(): void {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn([]);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(provider: 'fireworks', chat: null, model: 'llama', credentialId: 'c', baseUrl: 'https://x')
		);
		$factory->method('callFireworksChat')->willThrowException(
			new \OCA\Hermiq\Service\Engine\TurnStoppedException('The agent was switched off')
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());

		$this->assertSame(
			'The agent was switched off.',
			$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => null]))
		);

	}//end testAStoppedTurnEndsWithItsMessage()

	/**
	 * Characterisation of the system prompt blocks: the context preamble follows
	 * the agent prompt, scalar snapshot fields render as text and others as JSON,
	 * and the earlier turns sit between the system prompt and the user turn.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
	 */
	public function testThePreambleAndSnapshotFieldsJoinTheSystemPrompt(): void {
		$captured = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn([]);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(provider: 'fireworks', chat: null, model: 'llama', credentialId: 'c', baseUrl: 'https://x')
		);
		$factory->method('callFireworksChat')->willReturnCallback(
			function (string $credentialId, string $model, string $baseUrl, array $messageHistory) use (&$captured): string {
				$captured = $messageHistory;
				return 'ok';
			}
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
		$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Now?', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [\LLPhant\Chat\Message::user('Before'), \LLPhant\Chat\Message::assistant('Reply')], 'agent' => $this->agent(['prompt' => 'Base.']), 'cnAiContext' => ['app' => 'decidesk', 'filters' => ['a' => '/b']], 'contextPreamble' => 'PREAMBLE']));

		$this->assertCount(5, $captured);
		$this->assertSame("Base.\n\nPREAMBLE", $captured[0]->content);
		$this->assertSame(
			"CURRENT APP CONTEXT (this is where the user is RIGHT NOW — prefer tools that match this app):\n"
			. "- app: decidesk\n- filters: {\"a\":\"/b\"}\n",
			$captured[1]->content
		);
		$this->assertSame('Before', $captured[2]->content);
		$this->assertSame('Reply', $captured[3]->content);
		$this->assertSame('Now?', $captured[4]->content);

	}//end testThePreambleAndSnapshotFieldsJoinTheSystemPrompt()

	/**
	 * When the agent defines no prompt, the default system prompt is used and
	 * no APP CONTEXT block appears without a CnAiContext snapshot.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-1-1
	 */
	public function testDefaultPromptWithoutAgentOrContext(): void {
		$capturedHistory = null;
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(
				provider: 'fireworks',
				chat: null,
				model: 'm',
				credentialId: 'cred-uuid-fireworks',
				baseUrl: 'https://api.fireworks.ai/inference/v1'
			)
		);
		$factory->method('callFireworksChat')->willReturnCallback(
			function (string $apiKey, string $model, string $baseUrl, array $messageHistory) use (&$capturedHistory): string {
				$capturedHistory = $messageHistory;
				return 'ok';
			}
		);

		$handler = new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
		$handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => null]));

		$system = $capturedHistory[0];
		$this->assertStringContainsString('helpful AI assistant', $system->content);
		$this->assertStringNotContainsString('CURRENT APP CONTEXT', $system->content);
		$this->assertStringNotContainsString('CONTEXT:', $system->content);

	}//end testDefaultPromptWithoutAgentOrContext()
	/**
	 * A handler over a factory that resolves one driver and reports $usage.
	 *
	 * @param ChatDriver $driver The resolved driver.
	 * @param array<string, int> $usage What ProviderFactory::lastCallUsage() reports.
	 *
	 * @return ResponseGenerationHandler
	 */
	private function handlerFor(ChatDriver $driver, array $usage = []): ResponseGenerationHandler {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => $driver->provider]);
		$factory->method('createChatDriver')->willReturn($driver);
		$factory->method('callFireworksChat')->willReturn('Fireworks answer.');
		$factory->method('callAnthropicChat')->willReturn('Anthropic answer.');
		if ($usage !== []) {
			$factory->method('lastCallUsage')->willReturn($usage);
		}

		return new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger());
	}//end handlerFor()

	/**
	 * Run one turn through a handler.
	 *
	 * @param ResponseGenerationHandler $handler The handler.
	 *
	 * @return string The answer.
	 */
	private function turn(ResponseGenerationHandler $handler): string {
		return $handler->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'What is due?', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => $this->agent(['prompt' => 'You are helpful.']), 'cnAiContext' => []]));
	}//end turn()

	/**
	 * A Fireworks or Anthropic turn records the tokens the provider reported,
	 * which is what a token budget counts (hermiq#985).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-models-several-models-per-turn/tasks.md#task-7-the-ensemble-turn-and-its-budget
	 */
	public function testHostedTurnsRecordTheirTokens(): void {
		$drivers = [
			new ChatDriver(provider: 'fireworks', chat: null, model: 'llama', credentialId: 'cred-f', baseUrl: 'https://api.fireworks.ai/inference/v1'),
			new ChatDriver(provider: 'anthropic', chat: null, model: 'claude-opus-4-8', credentialId: 'cred-a', baseUrl: 'https://api.anthropic.com/v1', authMode: 'api_key'),
		];

		foreach ($drivers as $driver) {
			$handler = $this->handlerFor(driver: $driver, usage: ['promptTokens' => 900, 'completionTokens' => 80]);
			$this->turn(handler: $handler);

			$this->assertSame(900, ($handler->lastUsage['promptTokens'] ?? null), $driver->provider . ' turn recorded no prompt tokens.');
			$this->assertSame(80, ($handler->lastUsage['completionTokens'] ?? null), $driver->provider . ' turn recorded no completion tokens.');
			$this->assertArrayHasKey('llmSeconds', $handler->lastUsage);
		}
	}//end testHostedTurnsRecordTheirTokens()

	/**
	 * An OpenAI turn records the tokens LLPhant counted during the call.
	 *
	 * LLPhant keeps a running total and the prompt/completion split of the last
	 * request only. Tokens from earlier requests of a tool loop are counted as
	 * prompt tokens, so the sum a budget reads is exact.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-models-several-models-per-turn/tasks.md#task-7-the-ensemble-turn-and-its-budget
	 */
	public function testAnOpenAiTurnRecordsTheTokensOfTheCall(): void {
		$last = CreateResponse::from(
			[
				'id' => 'chatcmpl-1',
				'object' => 'chat.completion',
				'created' => 1759000000,
				'model' => 'gpt-5',
				'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OpenAI answer.'], 'finish_reason' => 'stop']],
				'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 50, 'total_tokens' => 350],
			],
			MetaInformation::from([])
		);

		$chat = $this->createMock(OpenAIChat::class);
		$chat->method('generateChat')->willReturn('OpenAI answer.');
		$chat->method('getLastResponse')->willReturn($last);
		// 1000 tokens were already on this instance; the turn used 500, of which
		// the last request was 300 + 50 and an earlier tool round 150.
		$chat->method('getTotalTokens')->willReturnOnConsecutiveCalls(1000, 1500);

		$handler = $this->handlerFor(
			driver: new ChatDriver(provider: 'openai', chat: $chat, model: 'gpt-5', credentialId: 'cred-o', baseUrl: 'https://api.openai.com/v1')
		);

		$this->assertSame('OpenAI answer.', $this->turn(handler: $handler));
		$this->assertSame(450, ($handler->lastUsage['promptTokens'] ?? null));
		$this->assertSame(50, ($handler->lastUsage['completionTokens'] ?? null));
		$this->assertArrayHasKey('llmSeconds', $handler->lastUsage);
	}//end testAnOpenAiTurnRecordsTheTokensOfTheCall()

	/**
	 * A rate-limited first provider: the handler resolves the chain's hop through
	 * createChatDriver with the hop as override, answers from it, and records both attempts.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-models-several-models-per-turn/tasks.md#task-3-the-fallback-loop-with-the-same-gates-per-hop
	 */
	public function testARateLimitedTurnIsAnsweredByTheNextHop(): void {
		$overrides = [];
		$factory = $this->createMock(ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('fallbackChainFor')->willReturn([['provider' => 'fireworks', 'model' => 'llama-small']]);
		$factory->method('createChatDriver')->willReturnCallback(
			function () use (&$overrides): ChatDriver {
				$overrides[] = [null, null];
				return new ChatDriver(provider: 'fireworks', chat: null, model: 'llama-big', credentialId: 'c', baseUrl: 'https://x');
			}
		);
		$factory->method('createChatDriverForRequest')->willReturnCallback(
			function (ChatDriverRequest $request) use (&$overrides): ChatDriver {
				$overrides[] = [$request->providerOverride, $request->modelOverride];
				return new ChatDriver(provider: 'fireworks', chat: null, model: (string)($request->modelOverride ?? 'llama-big'), credentialId: 'c', baseUrl: 'https://x');
			}
		);
		$factory->method('callFireworksChat')->willReturnCallback(
			static function (string $credentialId, string $model): string {
				if ($model === 'llama-big') {
					throw \OCA\Hermiq\Service\Llm\ProviderCallFailedException::fromHttpStatus(status: 429, message: 'Too many requests');
				}

				return 'Answer from '.$model;
			}
		);
		$trace = new \OCA\Hermiq\Service\Engine\RunTraceCollector();

		$response = (new ResponseGenerationHandler($factory, $this->toollessLoop(), new NullLogger()))->generateResponse(run: ResponseTurnRunBuilder::make(userMessage: 'Hi', context: ['text' => '', 'sources' => []], properties: ['messageHistory' => [], 'agent' => null, 'trace' => $trace]));

		$this->assertSame('Answer from llama-small', $response);
		$this->assertSame([[null, null], ['fireworks', 'llama-small']], $overrides);
		$this->assertSame(['failed', 'answered'], array_column($trace->providerRecord()->attempts(), 'outcome'));
		$this->assertSame('Fireworks was rate limited. Answered by fireworks llama-small.', $trace->toArray()[0]['name']);
	}//end testARateLimitedTurnIsAnsweredByTheNextHop()
}//end class
