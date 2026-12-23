<?php

/**
 * Hermiq: the inputs and progress of one ResponseGenerationHandler turn.
 *
 * `ResponseGenerationHandler::generateResponse()` takes the turn's inputs one by
 * one; they travel together, with what the turn learns on the way (the agent's
 * functions, the resolved driver, the timings), through the turn's steps.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Closure;
use OCA\Hermiq\Service\Llm\AnthropicChatRun;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * One response-generation turn. Built and read only inside ResponseGenerationHandler.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 *
 * @SuppressWarnings(PHPMD.TooManyFields) a parameter object for one turn: every field is a turn input, which
 * is what it is for.
 */
final class ResponseTurnRun {

	/**
	 * The LLPhant messages of the turn: the earlier turns, then the system
	 * prompt in front and the current user turn at the end once built.
	 *
	 * @var array<int, mixed>
	 */
	public array $messageHistory = [];

	/**
	 * The agent, or null for agent-less chat.
	 *
	 * @var ObjectEntity|null
	 */
	public ?ObjectEntity $agent = null;

	/**
	 * Tools selected for this request.
	 *
	 * @var array<int, mixed>
	 */
	public array $selectedTools = [];

	/**
	 * The streaming channel, or null for a blocking turn.
	 *
	 * @var StreamYieldChannel|null
	 */
	public ?StreamYieldChannel $channel = null;

	/**
	 * The AI Chat Companion context snapshot.
	 *
	 * @var array<string, mixed>
	 */
	public array $cnAiContext = [];

	/**
	 * The assembled Context preamble.
	 *
	 * @var string
	 */
	public string $contextPreamble = '';

	/**
	 * The run-trace collector, or null.
	 *
	 * @var RunTraceCollector|null
	 */
	public ?RunTraceCollector $trace = null;

	/**
	 * Whether this turn is a dry-run preview.
	 *
	 * @var bool
	 */
	public bool $dryRun = false;

	/**
	 * The conversation this turn belongs to.
	 *
	 * @var string
	 */
	public string $conversationId = '';

	/**
	 * The session's project (memory-project-scopes); '' outside a project.
	 *
	 * @var string
	 */
	public string $projectKey = '';

	/**
	 * Placeholder values for the agent's instructions.
	 *
	 * @var array<string, string>
	 */
	public array $promptVariables = [];

	/**
	 * The turn's resolved attachments.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $attachments = [];

	/**
	 * The reference models' answers the agent's own model merges, in an
	 * ensemble turn (models-several-models-per-turn); empty otherwise.
	 *
	 * @var array<int, array{provider: string, model: string, text: string}>
	 */
	public array $referenceAnswers = [];

	/**
	 * Whether this turn skips the answer cache, read and write: the person asked
	 * the model again (models-prompt-and-answer-cache).
	 *
	 * @var bool
	 */
	public bool $answerCacheBypass = false;

	/**
	 * The uid the attachments were resolved for.
	 *
	 * @var string
	 */
	public string $speaker = '';

	/**
	 * What the turn has learned so far.
	 *
	 * @var TurnProgress
	 */
	public TurnProgress $progress;

	/**
	 * Constructor.
	 *
	 * @param string               $userMessage The user's message text.
	 * @param array<string, mixed> $context     RAG context with 'text' and 'sources' keys.
	 */
	public function __construct(
		public readonly string $userMessage,
		public readonly array $context,
	) {
		$this->progress = new TurnProgress();
	}//end __construct()

	/**
	 * Take the Engine turn's inputs: tools, channel, context, trace, dry-run, conversation,
	 * prompt variables, attachments with their speaker, project and answer-cache bypass.
	 *
	 * @param array<string, mixed>  $turn            The Engine's prepared turn.
	 * @param array<string, string> $promptVariables The placeholder values for this turn.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function applyTurn(array $turn, array $promptVariables): void {
		$this->selectedTools     = $turn['selectedTools'];
		$this->channel           = $turn['channel'];
		$this->cnAiContext       = $turn['cnAiContext'];
		$this->contextPreamble   = $turn['contextPreamble'];
		$this->trace             = $turn['trace'];
		$this->dryRun            = $turn['dryRun'];
		$this->conversationId    = $turn['conversationId'];
		$this->promptVariables   = $promptVariables;
		$this->attachments       = $turn['resolvedAttachments'];
		$this->speaker           = ($turn['authorId'] ?? $turn['userId']);
		$this->projectKey        = (string)($turn['conversationData']['projectKey'] ?? '');
		$this->answerCacheBypass = ($turn['answerCacheBypass'] ?? false);
	}//end applyTurn()

	/**
	 * The agent's object data, or [] without an agent.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function agentData(): array {
		if ($this->agent === null) {
			return [];
		}

		return $this->agent->getObject();
	}//end agentData()

	/**
	 * The tool surface the turn's functions are built for.
	 *
	 * @param string $approvalRunId The run a computer action's approval is scoped to; '' offers none.
	 *
	 * @return ToolSurfaceRun
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
	 */
	public function toolSurface(string $approvalRunId): ToolSurfaceRun {
		$surface = new ToolSurfaceRun();
		$surface->functions      = $this->progress->functions;
		$surface->channel        = $this->channel;
		$surface->trace          = $this->trace;
		$surface->agent          = $this->agent;
		$surface->organisation   = $this->progress->organisation;
		$surface->dryRun         = $this->dryRun;
		$surface->conversationId = $this->conversationId;
		$surface->runId          = $approvalRunId;
		$surface->projectKey     = $this->projectKey;

		return $surface;
	}//end toolSurface()

	/**
	 * The Anthropic request of the turn, over the resolved driver.
	 *
	 * @param Closure|null $toolExecutor  Runs a requested tool, or null for a text-only turn.
	 * @param int|null     $maxToolCalls  The agent's tool-call limit, or null for the default.
	 * @param bool         $showReasoning Whether the agent's owner asked for the model's reasoning.
	 *
	 * @return AnthropicChatRun
	 *
	 * @spec openspec/specs/anthropic-agent-provider/spec.md#requirement-anthropic-is-a-selectable-chat-provider
	 */
	public function anthropicRun(?Closure $toolExecutor, ?int $maxToolCalls, bool $showReasoning): AnthropicChatRun {
		$driver = $this->progress->driver;
		$call   = new AnthropicChatRun(credentialId: (string)$driver->credentialId, model: $driver->model);
		$call->baseUrl         = (string)$driver->baseUrl;
		$call->messageHistory  = $this->messageHistory;
		$call->authMode        = (string)$driver->authMode;
		$call->functions       = $this->progress->functions;
		$call->toolExecutor    = $toolExecutor;
		$call->executionMode   = $driver->executionMode;
		$call->agentId         = $this->progress->cliAgentId;
		$call->maxTokens       = $driver->maxTokens;
		$call->conversationId  = $this->conversationId;
		$call->maxToolCalls    = $maxToolCalls;
		$call->projectKey      = $this->projectKey;
		$call->showReasoning   = $showReasoning;

		return $call;
	}//end anthropicRun()
}//end class
