<?php

/**
 * Hermiq: the model call of one ResponseGenerationHandler turn.
 *
 * Runs the turn on the driver's provider path (Fireworks, Anthropic, Nextcloud AI,
 * OpenAI Responses or an LLPhant chat) and holds what the call learned: the token
 * and latency usage, the model's reasoning and what it was sent. The handler copies
 * those onto its own public properties, which the Engine reads.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Closure;
use LLPhant\Chat\OllamaChat;
use LLPhant\Chat\OpenAIChat;
use OCA\Hermiq\Service\Agent\AgentAvailability;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\Llm\ProviderUnavailableException;
use OCA\Hermiq\Service\Llm\ReasoningOllamaChat;
use Psr\Log\LoggerInterface;

/**
 * One model call of a turn, on the provider path the driver names.
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
 */
class ProviderTurnCall {

	/**
	 * Token and latency usage of the call; null when the call did not report any.
	 *
	 * @var array<string, int|float>|null
	 */
	public ?array $lastUsage = null;

	/**
	 * The model's reasoning; null when the call did not return any.
	 *
	 * @var string|null
	 */
	public ?string $lastReasoning = null;

	/**
	 * What the model was sent: provider, model and the characters of every message; null before the call.
	 *
	 * @var array{provider: string, model: string, promptCharacters: int}|null
	 */
	public ?array $lastPrompt = null;

	/**
	 * Constructor.
	 *
	 * @param ProviderFactory $providerFactory LLM provider resolution.
	 * @param ToolLoop        $toolLoop        Tool resolution via the OR facade.
	 * @param LoggerInterface $logger          Logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ProviderFactory $providerFactory,
		private readonly ToolLoop $toolLoop,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Call the model on the turn's provider path.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	public function call(ResponseTurnRun $run): string {
		$run->progress->llmStartTime = microtime(true);
		$this->lastPrompt = [
			'provider' => $run->progress->driver->provider,
			'model' => $run->progress->driver->model,
			'promptCharacters' => self::promptCharacters(messageHistory: $run->messageHistory),
		];
		return match ($run->progress->driver->provider) {
			'fireworks' => $this->callFireworks(run: $run),
			'anthropic' => $this->callAnthropic(run: $run),
			'nextcloud' => $this->callNextcloud(run: $run),
			default => $this->callOpenAiCompatible(run: $run),
		};
	}//end call()

	/**
	 * OpenAI and OpenAI-compatible providers: the Responses API mode, else LLPhant.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 */
	private function callOpenAiCompatible(ResponseTurnRun $run): string {
		if ($run->progress->driver->apiMode === ProviderFactory::API_MODE_RESPONSES) {
			return $this->callResponses(run: $run);
		}

		return $this->callLlphant(run: $run);
	}//end callOpenAiCompatible()

	/**
	 * The arguments every governed provider call shares: the history, the functions,
	 * the governed tool executor and the agent's tool-call cap.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return array{messageHistory: array<int, mixed>, functions: array<int, mixed>, toolExecutor: callable, maxToolCalls: int|null}
	 */
	private function governedCall(ResponseTurnRun $run): array {
		return [
			'messageHistory' => $run->messageHistory,
			'functions' => $run->progress->functions,
			'toolExecutor' => $this->anthropicToolExecutor(run: $run),
			'maxToolCalls' => (new AgentAvailability())->maxToolCalls(agent: $run->agent),
		];
	}//end governedCall()

	/**
	 * Stop the clock and record whether the call hit the tool-call cap.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 */
	private function finishGovernedCall(ResponseTurnRun $run): void {
		$this->markLlmDone(run: $run);
		$run->trace?->recordStopWhen(stopped: $this->providerFactory->lastCallHitToolCap(), reason: TurnGuard::LIMIT_REACHED);
	}//end finishGovernedCall()

	/**
	 * Nextcloud AI (use-nextcloud-ai-settings): the turn runs as TaskProcessing
	 * tasks through the provider set up under Administration settings > Artificial
	 * intelligence, as the session user (a scheduled run impersonates its acting
	 * user). Tools go through the same governed executor as the Anthropic path;
	 * without a chatwithtools provider a turn with tools fails loudly instead of
	 * running without them. TaskProcessing reports no token usage, so only the
	 * latency is recorded.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-4
	 */
	private function callNextcloud(ResponseTurnRun $run): string {
		$response = $this->providerFactory->callNextcloudChat(...$this->governedCall(run: $run));
		$this->finishGovernedCall(run: $run);

		$this->lastUsage = ['llmSeconds' => round($run->progress->llmTime, 2)];
		return $response;
	}//end callNextcloud()

	/**
	 * OpenAI and OpenAI-compatible in Responses API mode: direct HTTP
	 * (ProviderFactory::callOpenAiResponses), every function call through the
	 * same governed executor the Anthropic path uses (models-provider-connections D4).
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 *
	 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-a-provider-can-run-in-responses-api-mode-with-governed-tools-req-pconn-004
	 */
	private function callResponses(ResponseTurnRun $run): string {
		$response = $this->providerFactory->callOpenAiResponses(...['driver' => $run->progress->driver, ...$this->governedCall(run: $run)]);
		$this->finishGovernedCall(run: $run);
		$this->recordFactoryUsage(run: $run);
		return $response;
	}//end callResponses()

	/**
	 * The characters of every message the model is sent, for an estimated token count.
	 *
	 * @param array<int, mixed> $messageHistory The LLPhant messages of the turn.
	 *
	 * @return int The character count (multibyte-aware).
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	public static function promptCharacters(array $messageHistory): int {
		$characters = 0;
		foreach ($messageHistory as $message) {
			if (is_object($message) === true && is_string($message->content ?? null) === true) {
				$characters += mb_strlen($message->content);
			}
		}

		return $characters;
	}//end promptCharacters()

	/**
	 * Whether the agent's owner switched on "Show the model's reasoning".
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return bool True only for a stored boolean true.
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-the-models-reasoning-is-shown-only-when-the-owner-allows-it-and-the-provider-returns-it-req-atrn-003
	 */
	public static function showsReasoning(ResponseTurnRun $run): bool {
		return ($run->agentData()['showReasoning'] ?? false) === true;
	}//end showsReasoning()

	/**
	 * Fireworks uses direct HTTP (ProviderFactory::callFireworksChat). Function
	 * calling is not supported there; functions are logged + ignored inside the call.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 */
	private function callFireworks(ResponseTurnRun $run): string {
		$response = $this->providerFactory->callFireworksChat(
			credentialId: (string)$run->progress->driver->credentialId,
			model: $run->progress->driver->model,
			baseUrl: (string)$run->progress->driver->baseUrl,
			messageHistory: $run->messageHistory,
			functions: $run->progress->functions
		);
		$this->markLlmDone(run: $run);

		// The tokens Fireworks reported, which a token budget counts (hermiq#985).
		$this->recordFactoryUsage(run: $run);
		return $response;
	}//end callFireworks()

	/**
	 * Anthropic uses direct HTTP through the broker (ProviderFactory::
	 * callAnthropicChat) with the auth headers selected by authMode.
	 *
	 * The per-run token (cli-runner-governed-mcp-and-egress) is bound to the
	 * agent so a tool-requiring `cli` turn is governed via Hermiq's MCP endpoint
	 * rather than refused; null on agent-less chat. Agents-switch-off-and-stop:
	 * the Anthropic loop stops at the agent's cap itself, so the run trace learns
	 * it here.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 */
	private function callAnthropic(ResponseTurnRun $run): string {
		$toolExecutor = $this->anthropicToolExecutor(run: $run);
		if ($run->agent !== null) {
			$run->progress->cliAgentId = (string)$run->agent->getUuid();
		}

		$response = $this->requestAnthropic(run: $run, toolExecutor: $toolExecutor);
		$this->markLlmDone(run: $run);

		$run->trace?->recordStopWhen(stopped: $this->providerFactory->lastCallHitToolCap(), reason: TurnGuard::LIMIT_REACHED);
		$this->lastReasoning = $this->providerFactory->lastCallReasoning();

		// The input and output tokens of every request of the turn, tool loop
		// included, which a token budget counts (hermiq#985).
		$this->recordFactoryUsage(run: $run);
		return $response;
	}//end callAnthropic()

	/**
	 * The Anthropic request of the turn.
	 *
	 * @param ResponseTurnRun $run          The turn.
	 * @param Closure|null    $toolExecutor Runs a requested tool, or null for a text-only turn.
	 *
	 * @return string The response text.
	 */
	private function requestAnthropic(ResponseTurnRun $run, ?Closure $toolExecutor): string {
		return $this->providerFactory->callAnthropicChat(
			credentialId: (string)$run->progress->driver->credentialId,
			model: $run->progress->driver->model,
			baseUrl: (string)$run->progress->driver->baseUrl,
			messageHistory: $run->messageHistory,
			authMode: (string)$run->progress->driver->authMode,
			functions: $run->progress->functions,
			toolExecutor: $toolExecutor,
			executionMode: $run->progress->driver->executionMode,
			agentId: $run->progress->cliAgentId,
			maxTokens: $run->progress->driver->maxTokens,
			conversationId: $run->conversationId,
			maxToolCalls: (new AgentAvailability())->maxToolCalls(agent: $run->agent),
			projectKey: $run->projectKey,
			showReasoning: self::showsReasoning(run: $run)
		);
	}//end requestAnthropic()

	/**
	 * The executor callAnthropicChat and callNextcloudChat run a requested tool with, by (name, input).
	 *
	 * It runs the tool through the SAME governed FunctionInfo objects the LLPhant
	 * path uses (ToolLoop::buildFunctionInfos — one shared FacadeToolInvoker,
	 * agent/guardrails/approval/redaction/trace/dry-run all applied) via
	 * FunctionInfo::callWithArguments(). The tool name Claude receives
	 * (AnthropicMessageFormat::buildAnthropicTools) and the FunctionInfo name both
	 * derive from `$functions['name']`, so they match. Null when there are no
	 * tools → callAnthropicChat runs text-only (the fail-safe: never advertise a
	 * tool Hermiq cannot run).
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return Closure|null
	 */
	private function anthropicToolExecutor(ResponseTurnRun $run): ?Closure {
		if (empty($run->progress->functions) === true) {
			return null;
		}

		$anthropicFnByName = [];
		foreach ($this->functionInfosFor(run: $run) as $functionInfo) {
			$anthropicFnByName[$functionInfo->name] = $functionInfo;
		}

		return static function (string $toolName, array $toolInput) use ($anthropicFnByName): string {
			$functionInfo = ($anthropicFnByName[$toolName] ?? null);
			if ($functionInfo === null) {
				return (string)json_encode(['error' => "Unknown tool: {$toolName}"]);
			}

			return (string)$functionInfo->callWithArguments($toolInput);
		};
	}//end anthropicToolExecutor()

	/**
	 * The governed FunctionInfo objects of the turn's functions.
	 *
	 * Agent-guardrails: $agent (the approval-gate check needs it) and
	 * $organisation (resolved for tenant-model-policy) are threaded so ToolLoop
	 * can resolve the effective GuardrailPolicy's tool classification exactly
	 * once for this turn.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return array<int, \LLPhant\Chat\FunctionInfo\FunctionInfo>
	 */
	private function functionInfosFor(ResponseTurnRun $run): array {
		$surface                 = new ToolSurfaceRun();
		$surface->functions      = $run->progress->functions;
		$surface->channel        = $run->channel;
		$surface->trace          = $run->trace;
		$surface->agent          = $run->agent;
		$surface->organisation   = $run->progress->organisation;
		$surface->dryRun         = $run->dryRun;
		$surface->conversationId = $run->conversationId;
		$surface->runId          = self::approvalRunOf(run: $run);
		$surface->projectKey     = $run->projectKey;

		return $this->toolLoop->buildFunctionInfos(run: $surface);
	}//end functionInfosFor()

	/**
	 * The run a chat turn's computer actions are approved for: its conversation.
	 *
	 * A chat turn has no run token; an action waiting for approval ends the turn
	 * and the next turn of the same conversation retries it, so the conversation
	 * is the run a reviewer's machine pre-authorisation covers, for at most its
	 * fifteen minutes (tools-browser-and-computer-use REQ-COMPUTER-003).
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string `conversation:<id>`, or '' without a conversation.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	private static function approvalRunOf(ResponseTurnRun $run): string {
		if ($run->conversationId === '') {
			return '';
		}

		return 'conversation:' . $run->conversationId;
	}//end approvalRunOf()

	/**
	 * OpenAI / Ollama: the LLPhant chat instance from the driver.
	 *
	 * Expose the LLM token/latency usage for per-run cost recording
	 * (run-analytics) and token budgets. OllamaChat accumulates usage via the
	 * llphant-ollama-usage-capture vendor patch; OpenAIChat keeps a running
	 * total, read as a before/after difference (hermiq#985).
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return string The response text.
	 *
	 * @throws ProviderUnavailableException When the driver carries no chat instance.
	 */
	private function callLlphant(ResponseTurnRun $run): string {
		$chat = $this->toolReadyChat(run: $run);
		// Ollama returns reasoning when asked (`think: true`); OpenAI and Nextcloud are
		// never asked (chat-how-an-answer-came-about D3).
		if (($chat instanceof ReasoningOllamaChat) === true && self::showsReasoning(run: $run) === true) {
			$chat->askForReasoning();
		}

		$call = new LlphantChatCall(chat: $chat, logger: $this->logger);
		$response = $call->generate(run: $run);
		$this->markLlmDone(run: $run);
		if (($chat instanceof ReasoningOllamaChat) === true) {
			$this->lastReasoning = $chat->lastThinking;
		}

		$this->lastUsage = $call->usage();
		$this->lastUsage['llmSeconds'] = round($run->progress->llmTime, 2);
		return $response;
	}//end callLlphant()

	/**
	 * The driver's LLPhant chat instance, with the turn's governed tools set.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return OpenAIChat|OllamaChat
	 *
	 * @throws ProviderUnavailableException When the driver carries no chat instance.
	 */
	private function toolReadyChat(ResponseTurnRun $run): OpenAIChat|OllamaChat {
		$chat = $run->progress->driver->chat;
		if ($chat === null) {
			throw new ProviderUnavailableException(message: "Provider {$run->progress->driver->provider} returned no chat instance");
		}

		if (empty($run->progress->functions) === false) {
			$chat->setTools($this->functionInfosFor(run: $run));
		}

		return $chat;
	}//end toolReadyChat()

	/**
	 * Stop the model-call clock.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 */
	private function markLlmDone(ResponseTurnRun $run): void {
		$run->progress->llmTime = microtime(true) - $run->progress->llmStartTime;
	}//end markLlmDone()

	/**
	 * Expose the usage the provider factory recorded for its last call, with the
	 * model-call seconds beside it.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 */
	private function recordFactoryUsage(ResponseTurnRun $run): void {
		$this->lastUsage = $this->providerFactory->lastCallUsage();
		$this->lastUsage['llmSeconds'] = round($run->progress->llmTime, 2);
	}//end recordFactoryUsage()
}//end class
