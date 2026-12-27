<?php

/**
 * An ensemble turn through ResponseGenerationHandler: references first without
 * tools, then the agent's own model merges with its tools.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/model-ensemble/spec.md#requirement-reference-models-answer-without-tools-and-the-agents-own-model-merges-req-mens-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\Engine\ReferenceAnswerRound;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ChatDriverRequest;
use OCA\Hermiq\Service\Llm\ModelPolicyViolationException;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Tests\Support\ResponseTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The ensemble turn end to end, with stubbed drivers.
 */
#[CoversClass(\OCA\Hermiq\Service\Engine\ResponseGenerationHandler::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ReferenceAnswerRound::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EnsembleUsage::class)]
#[UsesClass(\OCA\Hermiq\Mcp\ComputerToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ChatDriverInputs::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\PromptVariableResolver::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunTraceCollector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunProviderRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnPerformanceLog::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnSystemPrompt::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriver::class)]
#[UsesClass(\OCA\Hermiq\Service\RetrievalScope\ValidatedMode::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ProviderTurnCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnSetup::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ChatDriverRequest::class)]
final class ResponseGenerationEnsembleTest extends TestCase {

	/**
	 * Each Fireworks call: its model, how many functions it was offered, and its system prompt.
	 *
	 * @var array<int, array{model: string, functions: int, system: string}>
	 */
	private array $calls = [];

	/**
	 * The model of the last call, for the usage it reports.
	 *
	 * @var string
	 */
	private string $lastModel = '';

	/**
	 * A provider factory whose every driver is Fireworks, named by the override model.
	 *
	 * @param array<string, mixed> $instance The instance's model defaults.
	 *
	 * @return ProviderFactory
	 */
	private function factory(array $instance = []): ProviderFactory {
		$factory = $this->createMock(originalClassName: ProviderFactory::class);
		$factory->method('getLlmConfig')->willReturn(['chatProvider' => 'fireworks']);
		$factory->method('instanceModelDefaults')->willReturn($instance);
		$factory->method('fallbackChainFor')->willReturn([]);
		$factory->method('createChatDriver')->willReturn(
			new ChatDriver(provider: 'fireworks', chat: null, model: 'llama-agent', credentialId: 'c', baseUrl: 'https://x')
		);
		$factory->method('createChatDriverForRequest')->willReturnCallback(
			static function (ChatDriverRequest $request): ChatDriver {
				if ($request->modelOverride === 'blocked') {
					throw new ModelPolicyViolationException(message: 'Refused', code: 422);
				}

				return new ChatDriver(provider: 'fireworks', chat: null, model: (string)($request->modelOverride ?? 'llama-agent'), credentialId: 'c', baseUrl: 'https://x');
			}
		);
		$factory->method('callFireworksChat')->willReturnCallback(
			function (string $credentialId, string $model, string $baseUrl, array $messageHistory, array $functions = []): string {
				$this->lastModel = $model;
				$this->calls[] = ['model' => $model, 'functions' => count($functions), 'system' => implode("\n\n", array_map(static fn ($message): string => (string)$message->content, array_filter($messageHistory, static fn ($message): bool => (string)$message->role->value === 'system')))];
				return 'Answer from ' . $model;
			}
		);
		$factory->method('lastCallUsage')->willReturnCallback(
			fn (): array => ['promptTokens' => ($this->lastModel === 'llama-agent' ? 500 : 100), 'completionTokens' => 10]
		);
		return $factory;
	}//end factory()

	/**
	 * A tool loop offering one tool.
	 *
	 * @return ToolLoop
	 */
	private function loopWithATool(): ToolLoop {
		$loop = $this->createMock(originalClassName: ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn([['name' => 'hermiq.searchTools', 'description' => 'Find tools', 'parameters' => []]]);
		return $loop;
	}//end loopWithATool()

	/**
	 * An agent with this ensemble.
	 *
	 * @param array<string, mixed> $ensemble The ensemble.
	 *
	 * @return ObjectEntity
	 */
	private static function agent(array $ensemble): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['prompt' => 'You advise on policy.', 'ensemble' => $ensemble]);
		return $agent;
	}//end agent()

	/**
	 * Two references answer without tools; the agent's own model merges with its
	 * tools and the drafts in its prompt; the usage is the sum of all three calls.
	 *
	 * @return void
	 */
	public function testReferencesAnswerWithoutToolsAndTheAgentsModelMerges(): void {
		$handler = new ResponseGenerationHandler($this->factory(), $this->loopWithATool(), new NullLogger());
		$trace = new RunTraceCollector();

		$response = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Welke regels gelden voor een terrasvergunning?',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => [['provider' => 'fireworks', 'model' => 'ref-a'], ['provider' => 'fireworks', 'model' => 'ref-b']]]),
			trace: $trace
		));

		self::assertSame('Answer from llama-agent', $response);
		self::assertSame(['ref-a', 'ref-b', 'llama-agent'], array_column($this->calls, 'model'));
		self::assertSame([0, 0, 1], array_column($this->calls, 'functions'), 'Only the merging call is offered tools.');
		self::assertStringNotContainsString('DRAFT ANSWERS', $this->calls[0]['system']);
		self::assertStringContainsString('DRAFT ANSWERS FROM OTHER MODELS', $this->calls[2]['system']);
		self::assertStringContainsString("--- Draft 1 (fireworks ref-a) ---\nAnswer from ref-a", $this->calls[2]['system']);
		self::assertStringContainsString("--- Draft 2 (fireworks ref-b) ---\nAnswer from ref-b", $this->calls[2]['system']);

		self::assertSame(700, $handler->lastUsage['promptTokens']);
		self::assertSame(30, $handler->lastUsage['completionTokens']);
		self::assertSame(['ref-a', 'ref-b', 'llama-agent'], array_column($handler->lastUsage['usageByModel'], 'model'));

		self::assertSame('Asked 2 models', $trace->toArray()[0]['name']);
		self::assertSame(['Answer from ref-a', 'Answer from ref-b'], array_column($trace->providerRecord()->referenceAnswers(), 'text'));
	}//end testReferencesAnswerWithoutToolsAndTheAgentsModelMerges()

	/**
	 * A budget at its cap calls no reference; the agent answers alone and the steps say why.
	 *
	 * @return void
	 */
	public function testABudgetAtItsCapCallsNoReference(): void {
		$budget = $this->createMock(originalClassName: BudgetService::class);
		$budget->method('isBlocked')->willReturn(true);
		$handler = new ResponseGenerationHandler($this->factory(), $this->loopWithATool(), new NullLogger(), null, null, null, $budget);
		$trace = new RunTraceCollector();

		$response = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => [['provider' => 'fireworks', 'model' => 'ref-a'], ['provider' => 'fireworks', 'model' => 'ref-b']]]),
			trace: $trace
		));

		self::assertSame('Answer from llama-agent', $response);
		self::assertSame(['llama-agent'], array_column($this->calls, 'model'));
		self::assertStringNotContainsString('DRAFT ANSWERS', $this->calls[0]['system']);
		self::assertSame('Budget reached: answered from 0 models', $trace->toArray()[0]['name']);
		self::assertSame(500, $handler->lastUsage['promptTokens'], 'Only the agent\'s own call counted.');
		self::assertArrayNotHasKey('usageByModel', $handler->lastUsage);
	}//end testABudgetAtItsCapCallsNoReference()

	/**
	 * An agent without an enabled ensemble runs exactly one call, as before.
	 *
	 * @return void
	 */
	public function testAnAgentWithoutAnEnsembleRunsOneCall(): void {
		$handler = new ResponseGenerationHandler($this->factory(), $this->loopWithATool(), new NullLogger());

		$handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => false, 'referenceModels' => [['provider' => 'fireworks', 'model' => 'ref-a'], ['provider' => 'fireworks', 'model' => 'ref-b']]])
		));

		self::assertSame(['llama-agent'], array_column($this->calls, 'model'));
		self::assertArrayNotHasKey('usageByModel', $handler->lastUsage);
	}//end testAnAgentWithoutAnEnsembleRunsOneCall()
	/**
	 * While the instance switched ensembles off, the agent's own model answers alone
	 * and the steps say so; with the switch on, an ensemble without picks asks the
	 * instance's reference models.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/model-ensemble/spec.md#scenario-the-instance-switch-is-off
	 * @spec openspec/specs/model-ensemble/spec.md#scenario-an-agent-uses-the-instances-reference-models
	 */
	public function testTheInstanceSwitchAndDefaultReferences(): void {
		$references = [['provider' => 'fireworks', 'model' => 'ref-a'], ['provider' => 'fireworks', 'model' => 'ref-b']];
		$handler = new ResponseGenerationHandler(
			providerFactory: $this->factory(instance: ['ensembleAllowed' => false, 'referenceModels' => []]),
			toolLoop: $this->loopWithATool(),
			logger: new NullLogger()
		);
		$trace = new RunTraceCollector();

		$response = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => $references]),
			trace: $trace
		));

		self::assertSame(expected: 'Answer from llama-agent', actual: $response);
		self::assertSame(expected: ['llama-agent'], actual: array_column($this->calls, 'model'));
		self::assertSame(expected: 'Several models are switched off for this instance.', actual: $trace->toArray()[0]['name']);

		$this->calls = [];
		$handler = new ResponseGenerationHandler(
			providerFactory: $this->factory(instance: ['ensembleAllowed' => true, 'referenceModels' => $references]),
			toolLoop: $this->loopWithATool(),
			logger: new NullLogger()
		);
		$handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => []])
		));

		self::assertSame(expected: ['ref-a', 'ref-b', 'llama-agent'], actual: array_column($this->calls, 'model'));
	}//end testTheInstanceSwitchAndDefaultReferences()
	/**
	 * The instance's merging model merges an ensemble turn; when the policy refuses
	 * it, the agent's own model merges and the steps say why.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-the-instance-names-a-merging-model-req-mens-007
	 * @spec openspec/specs/model-ensemble/spec.md#scenario-the-merging-model-is-outside-the-organisations-policy
	 */
	public function testTheInstanceMergingModelMerges(): void {
		$references = [['provider' => 'fireworks', 'model' => 'ref-a'], ['provider' => 'fireworks', 'model' => 'ref-b']];
		$handler = new ResponseGenerationHandler(
			providerFactory: $this->factory(instance: ['mergeModel' => ['provider' => 'fireworks', 'model' => 'merge-x']]),
			toolLoop: $this->loopWithATool(),
			logger: new NullLogger()
		);

		$response = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => $references])
		));

		self::assertSame(expected: 'Answer from merge-x', actual: $response);
		self::assertSame(expected: ['ref-a', 'ref-b', 'merge-x'], actual: array_column($this->calls, 'model'));
		self::assertSame(expected: [0, 0, 1], actual: array_column($this->calls, 'functions'));

		$this->calls = [];
		$trace = new RunTraceCollector();
		$handler = new ResponseGenerationHandler(
			providerFactory: $this->factory(instance: ['mergeModel' => ['provider' => 'fireworks', 'model' => 'blocked']]),
			toolLoop: $this->loopWithATool(),
			logger: new NullLogger()
		);
		$response = $handler->generateResponse(run: ResponseTurnArgs::request(
			userMessage: 'Hi',
			context: ['text' => '', 'sources' => []],
			messageHistory: [],
			agent: self::agent(ensemble: ['enabled' => true, 'referenceModels' => $references]),
			trace: $trace
		));

		self::assertSame(expected: 'Answer from llama-agent', actual: $response);
		self::assertSame(expected: ['ref-a', 'ref-b', 'llama-agent'], actual: array_column($this->calls, 'model'));
		self::assertContains(needle: ReferenceAnswerRound::MERGE_NOT_ALLOWED, haystack: array_column($trace->toArray(), 'name'));
	}//end testTheInstanceMergingModelMerges()
}//end class
