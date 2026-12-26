<?php

/**
 * Hermiq Nextcloud AI (TaskProcessing) client.
 *
 * Sends hermiq's LLM work to the AI provider an administrator set up for the whole
 * instance, under Administration settings > Artificial intelligence. Hermiq holds no key
 * and calls no model API on this path: every call is an `OCP\TaskProcessing\Task` run as
 * the user hermiq works for, the same pipeline Nextcloud Assistant uses.
 *
 * - chat without tools: `core:text2text:chat`;
 * - agent turns with tools: `core:text2text:chatwithtools`, with hermiq running the tool
 *   loop so every call still goes through its governed executor;
 * - plain generation: `core:text2text`.
 *
 * Sync and async. A synchronous provider (integration_openai's are) runs inline through
 * `IManager::runTask()`. Any other provider is scheduled and waited on with a bound,
 * because `runTask()` polls an asynchronous provider without one. On timeout the task is
 * cancelled and the call fails with a clear error, never with a silent fallback.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs hermiq's LLM calls as Nextcloud TaskProcessing tasks.
 *
 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
 */
class NextcloudTaskClient {

	/**
	 * The admin-facing message when no Nextcloud provider serves a task type hermiq needs.
	 *
	 * @var string
	 */
	public const ADMIN_MESSAGE = 'Configure an AI provider under Administration settings > Artificial intelligence.';

	/**
	 * How long an interactive chat waits for an asynchronous provider, in seconds.
	 *
	 * @var integer
	 */
	public const TIMEOUT_INTERACTIVE = 120;

	/**
	 * How long background work waits for an asynchronous provider, in seconds.
	 *
	 * @var integer
	 */
	public const TIMEOUT_BACKGROUND = 600;

	/**
	 * The task types hermiq consumes, by the name the admin page shows them under.
	 *
	 * @var array<string, string>
	 */
	/**
	 * Plain generation: `core:text2text` (OCP TextToText::ID, NC 30+).
	 *
	 * @var string
	 */
	public const TYPE_TEXT = 'core:text2text';

	/**
	 * Chat without tools: `core:text2text:chat` (OCP TextToTextChat::ID, NC 30+).
	 *
	 * @var string
	 */
	public const TYPE_CHAT = 'core:text2text:chat';

	/**
	 * Chat with tools: `core:text2text:chatwithtools` (OCP TextToTextChatWithTools::ID, NC 31+).
	 *
	 * @var string
	 */
	public const TYPE_CHAT_WITH_TOOLS = 'core:text2text:chatwithtools';

	public const CONSUMED_TASK_TYPES = [
		'chat' => self::TYPE_CHAT,
		'chatWithTools' => self::TYPE_CHAT_WITH_TOOLS,
		'text' => self::TYPE_TEXT,
	];

	/**
	 * Default ceiling on tool calls in one turn, when the agent sets none.
	 *
	 * @var integer
	 */
	private const MAX_TOOL_CALLS = 10;

	/**
	 * Whether the last chat() stopped because the turn used every tool call it may make.
	 *
	 * @var boolean
	 */
	private bool $lastCallHitToolCap = false;

	/**
	 * Maps chat turns onto the task shapes and back.
	 *
	 * @var NextcloudChatMapper
	 */
	private NextcloudChatMapper $mapper;

	/**
	 * Constructor.
	 *
	 * @param IManager $taskManager Nextcloud's TaskProcessing manager.
	 * @param LoggerInterface $logger Logger.
	 * @param ITimeFactory|null $timeFactory Clock for the bounded wait; null uses time().
	 * @param IL10N|null $l10n Translates the admin message; null leaves it in English.
	 * @param string $appName The app id a task is created under.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 */
	public function __construct(
		private readonly IManager $taskManager,
		private readonly LoggerInterface $logger,
		private readonly ?ITimeFactory $timeFactory = null,
		private readonly ?IL10N $l10n = null,
		private readonly string $appName = 'hermiq',
	) {
		$this->mapper = new NextcloudChatMapper();
	}//end __construct()

	/**
	 * The admin-facing message, translated when a translator is available.
	 *
	 * @return string The message.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-3-1
	 */
	public function adminMessage(): string {
		if ($this->l10n === null) {
			return self::ADMIN_MESSAGE;
		}

		return $this->l10n->t('Configure an AI provider under Administration settings > Artificial intelligence.');
	}//end adminMessage()

	/**
	 * Whether a Nextcloud provider serves the task type for this user.
	 *
	 * @param string $taskTypeId The task type id.
	 * @param string|null $userId The user the task would run as.
	 *
	 * @return boolean True when a provider is available.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-3-1
	 */
	public function isAvailable(string $taskTypeId, ?string $userId = null): bool {
		try {
			return in_array($taskTypeId, $this->taskManager->getAvailableTaskTypeIds(false, $userId), true);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[NextcloudTaskClient] Could not list the available task types',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return false;
		}
	}//end isAvailable()

	/**
	 * For each task type hermiq consumes, whether a provider serves it and which one.
	 *
	 * @return array<string, array{taskType: string, available: bool, provider: string}>
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-5-1
	 */
	public function availability(): array {
		$result = [];
		foreach (self::CONSUMED_TASK_TYPES as $key => $taskTypeId) {
			$available = $this->isAvailable(taskTypeId: $taskTypeId);
			$providerName = '';
			if ($available === true) {
				$providerName = $this->preferredProviderName(taskTypeId: $taskTypeId);
			}

			$result[$key] = ['taskType' => $taskTypeId, 'available' => $available, 'provider' => $providerName];
		}

		return $result;
	}//end availability()

	/**
	 * The name of the preferred provider for a task type, '' when it cannot be read.
	 *
	 * @param string $taskTypeId The task type id.
	 *
	 * @return string
	 */
	private function preferredProviderName(string $taskTypeId): string {
		try {
			return (string)$this->taskManager->getPreferredProvider($taskTypeId)->getName();
		} catch (Throwable) {
			return '';
		}
	}//end preferredProviderName()

	/**
	 * Whether the last chat() stopped at the agent's tool-call cap.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	public function lastCallHitToolCap(): bool {
		return $this->lastCallHitToolCap;
	}//end lastCallHitToolCap()

	/**
	 * Generate text from one prompt (`core:text2text`).
	 *
	 * @param string $prompt The prompt.
	 * @param string|null $userId The user hermiq works for.
	 * @param integer $timeoutSeconds How long to wait for an asynchronous provider.
	 * @param string $customId Optional correlation id.
	 *
	 * @return string The generated text.
	 *
	 * @throws ProviderUnavailableException When no provider serves the type, the task fails,
	 *                                      or it returns no output.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-3
	 */
	public function generate(string $prompt, ?string $userId, int $timeoutSeconds = self::TIMEOUT_BACKGROUND, string $customId = ''): string {
		$output = $this->run(
			taskTypeId: self::TYPE_TEXT,
			input: ['input' => $prompt],
			userId: $userId,
			timeoutSeconds: $timeoutSeconds,
			customId: $customId
		);

		$text = $output['output'] ?? null;
		if (is_string($text) === false || $text === '') {
			throw new ProviderUnavailableException('Nextcloud AI returned no output.', 502);
		}

		return $text;
	}//end generate()

	/**
	 * Run one chat turn: `core:text2text:chat`, or `core:text2text:chatwithtools` when
	 * the turn has tools and an executor to run them.
	 *
	 * The history's system turns become `system_prompt`, its last user turn becomes
	 * `input`, and every turn in between becomes a JSON `{role, content}` history entry.
	 *
	 * @param array $messageHistory LLPhant messages, system first and the user turn last.
	 * @param string|null $userId The user hermiq works for.
	 * @param array $functions OpenAI-style function definitions.
	 * @param callable|null $toolExecutor Runs one tool: fn(string $name, array $args): string.
	 * @param integer|null $maxToolCalls The agent's tool-call cap; null uses the default.
	 * @param integer $timeoutSeconds How long to wait for an asynchronous provider.
	 *
	 * @return string The reply.
	 *
	 * @throws ProviderUnavailableException When no provider serves the type, a task fails,
	 *                                      or the wait runs out.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	public function chat(
		array $messageHistory,
		?string $userId,
		array $functions = [],
		?callable $toolExecutor = null,
		?int $maxToolCalls = null,
		int $timeoutSeconds = self::TIMEOUT_INTERACTIVE,
	): string {
		$this->lastCallHitToolCap = false;
		$split = $this->mapper->splitHistory(messageHistory: $messageHistory);

		if ($functions === [] || $toolExecutor === null) {
			return $this->plainChat(split: $split, userId: $userId, timeoutSeconds: $timeoutSeconds);
		}

		$this->assertToolChatAvailable(userId: $userId);

		return $this->chatWithTools(
			split: $split,
			userId: $userId,
			tools: $this->mapper->buildTools(functions: $functions),
			toolExecutor: $toolExecutor,
			cap: ($maxToolCalls ?? self::MAX_TOOL_CALLS),
			timeoutSeconds: $timeoutSeconds
		);
	}//end chat()

	/**
	 * One chat task with no tools.
	 *
	 * @param array{system: string, input: string, history: list<string>} $split The mapped history.
	 * @param string|null $userId         The user hermiq works for.
	 * @param integer     $timeoutSeconds How long to wait for the task.
	 *
	 * @return string The reply.
	 */
	private function plainChat(array $split, ?string $userId, int $timeoutSeconds): string {
		$output = $this->run(
			taskTypeId: self::TYPE_CHAT,
			input: ['system_prompt' => $split['system'], 'input' => $split['input'], 'history' => $split['history']],
			userId: $userId,
			timeoutSeconds: $timeoutSeconds
		);

		return (string)($output['output'] ?? '');
	}//end plainChat()

	/**
	 * Refuse a turn with tools when no chatwithtools provider exists.
	 *
	 * A turn with tools never degrades quietly: without a chatwithtools provider the
	 * agent's tools cannot run, and running it without them would look healthy.
	 *
	 * @param string|null $userId The user hermiq works for.
	 *
	 * @return void
	 *
	 * @throws ProviderUnavailableException When no provider serves chat with tools.
	 */
	private function assertToolChatAvailable(?string $userId): void {
		if ($this->isAvailable(taskTypeId: self::TYPE_CHAT_WITH_TOOLS, userId: $userId) === false) {
			throw new ProviderUnavailableException(
				'Nextcloud AI has no provider for chat with tools, so this agent\'s tools cannot run. ' . $this->adminMessage(),
				503
			);
		}
	}//end assertToolChatAvailable()

	/**
	 * The chatwithtools loop: run the turn, execute each tool call, send the results back,
	 * until the model answers without tool calls or the cap is reached.
	 *
	 * @param array{system: string, input: string, history: list<string>} $split The mapped history.
	 * @param string|null $userId The user hermiq works for.
	 * @param string $tools The tools JSON.
	 * @param callable $toolExecutor Runs one tool.
	 * @param integer $cap The tool-call cap.
	 * @param integer $timeoutSeconds How long to wait per task.
	 *
	 * @return string The reply.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	private function chatWithTools(array $split, ?string $userId, string $tools, callable $toolExecutor, int $cap, int $timeoutSeconds): string {
		$history = $split['history'];
		$input = $split['input'];
		$toolMessages = [];
		$executed = 0;
		$text = '';

		// At most one task per allowed tool call plus the closing one.
		for ($iteration = 0; $iteration <= $cap; $iteration++) {
			$state = ['input' => $input, 'history' => $history, 'tools' => $tools, 'toolMessages' => $toolMessages];
			$output = $this->toolRound(split: $split, state: $state, userId: $userId, timeoutSeconds: $timeoutSeconds);
			$text = (string)($output['output'] ?? '');
			$toolCalls = $this->mapper->parseToolCalls(raw: $output['tool_calls'] ?? '');

			if ($toolCalls === []) {
				break;
			}

			if ($executed >= $cap) {
				$this->lastCallHitToolCap = true;
				break;
			}

			$history = $this->mapper->appendRound(history: $history, input: $input, toolMessages: $toolMessages, text: $text, toolCalls: $toolCalls);
			$input = '';
			$toolMessages = $this->executeToolCalls(toolCalls: $toolCalls, toolExecutor: $toolExecutor, executed: $executed, cap: $cap);
		}//end for

		return $this->withCapNotice(text: $text);
	}//end chatWithTools()

	/**
	 * The reply, or a notice when the tool-call cap ended the turn with no text.
	 *
	 * @param string $text The last reply text.
	 *
	 * @return string
	 */
	private function withCapNotice(string $text): string {
		if ($this->lastCallHitToolCap === true && trim($text) === '') {
			return 'Tool call limit reached for this turn.';
		}

		return $text;
	}//end withCapNotice()

	/**
	 * Run one chat-with-tools task for the current round.
	 *
	 * @param array{system: string, input: string, history: list<string>} $split The mapped history.
	 * @param array{input: string, history: list<string>, tools: string, toolMessages: array} $state The round state.
	 * @param string|null $userId The user hermiq works for.
	 * @param integer $timeoutSeconds How long to wait for the task.
	 *
	 * @return array<string, mixed> The task output.
	 */
	private function toolRound(array $split, array $state, ?string $userId, int $timeoutSeconds): array {
		return $this->run(
			taskTypeId: self::TYPE_CHAT_WITH_TOOLS,
			input: [
				'system_prompt' => $split['system'],
				'input' => $state['input'],
				'history' => $state['history'],
				'tools' => $state['tools'],
				'tool_message' => $this->mapper->encodeList(list: $state['toolMessages']),
			],
			userId: $userId,
			timeoutSeconds: $timeoutSeconds
		);
	}//end toolRound()

	/**
	 * Run each requested tool through the governed executor, up to the cap.
	 *
	 * @param list<array{id: string, name: string, args: array<string, mixed>}> $toolCalls The calls.
	 * @param callable $toolExecutor Runs one tool.
	 * @param integer $executed Tool calls run so far in this turn; increased per run.
	 * @param integer $cap The tool-call cap.
	 *
	 * @return list<array{tool_call_id: string, name: string, content: string}> The results.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	private function executeToolCalls(array $toolCalls, callable $toolExecutor, int &$executed, int $cap): array {
		$results = [];
		foreach ($toolCalls as $toolCall) {
			$result = '{"isError":true,"result":{"error":"Tool call limit reached for this turn"}}';
			if ($executed < $cap) {
				$result = (string)$toolExecutor($toolCall['name'], $toolCall['args']);
				$executed++;
			}

			$results[] = ['tool_call_id' => $toolCall['id'], 'name' => $toolCall['name'], 'content' => $result];
		}

		return $results;
	}//end executeToolCalls()

	/**
	 * Run one task as the given user and return its output.
	 *
	 * @param string $taskTypeId The task type id.
	 * @param array<string, mixed> $input The task input.
	 * @param string|null $userId The user the task runs as.
	 * @param integer $timeoutSeconds How long to wait for an asynchronous provider.
	 * @param string $customId Optional correlation id.
	 *
	 * @return array<string, mixed> The task output.
	 *
	 * @throws ProviderUnavailableException When no provider serves the type, the preferred
	 *                                      provider is hermiq's own, the task fails, or the
	 *                                      wait runs out.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-4-2
	 */
	public function run(string $taskTypeId, array $input, ?string $userId, int $timeoutSeconds, string $customId = ''): array {
		$provider = $this->usableProvider(taskTypeId: $taskTypeId, userId: $userId);
		$task = new Task($taskTypeId, $input, $this->appName, $userId, $customId);
		$task = $this->dispatchGuarded(task: $task, provider: $provider, timeoutSeconds: $timeoutSeconds);

		if ($task->getStatus() !== Task::STATUS_SUCCESSFUL) {
			throw new ProviderUnavailableException('Nextcloud AI task failed: ' . $this->mapper->errorOf(task: $task), 502);
		}

		return ($task->getOutput() ?? []);
	}//end run()

	/**
	 * The preferred provider for a task type, refused when none serves it or it is hermiq itself.
	 *
	 * @param string      $taskTypeId The task type id.
	 * @param string|null $userId     The user the task runs as.
	 *
	 * @return IProvider The provider.
	 *
	 * @throws ProviderUnavailableException When unavailable, unreadable or hermiq's own (which would loop).
	 */
	private function usableProvider(string $taskTypeId, ?string $userId): IProvider {
		if ($this->isAvailable(taskTypeId: $taskTypeId, userId: $userId) === false) {
			throw new ProviderUnavailableException($this->adminMessage(), 503);
		}

		try {
			$provider = $this->taskManager->getPreferredProvider($taskTypeId);
		} catch (Throwable $e) {
			throw new ProviderUnavailableException($this->adminMessage(), 503, $e);
		}

		// Hermiq providing a type it consumes would route its own request back to itself.
		if (str_starts_with((string)$provider->getId(), $this->appName . ':') === true) {
			throw new ProviderUnavailableException(
				"The preferred provider for {$taskTypeId} is hermiq itself, which would loop. " . $this->adminMessage(),
				508
			);
		}

		return $provider;
	}//end usableProvider()

	/**
	 * Dispatch a task, turning any failure other than a ProviderUnavailableException into one.
	 *
	 * @param Task      $task           The task.
	 * @param IProvider $provider       The preferred provider.
	 * @param integer   $timeoutSeconds The bound for an asynchronous provider.
	 *
	 * @return Task The finished task.
	 *
	 * @throws ProviderUnavailableException When the task could not run.
	 */
	private function dispatchGuarded(Task $task, IProvider $provider, int $timeoutSeconds): Task {
		try {
			return $this->dispatch(task: $task, provider: $provider, timeoutSeconds: $timeoutSeconds);
		} catch (ProviderUnavailableException $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[NextcloudTaskClient] Nextcloud AI task could not run',
				context: ['file' => __FILE__, 'line' => __LINE__, 'taskType' => $task->getTaskTypeId(), 'error' => $e->getMessage()]
			);
			throw new ProviderUnavailableException('Nextcloud AI task could not run: ' . $e->getMessage(), 503, $e);
		}
	}//end dispatchGuarded()

	/**
	 * Run a task inline when its provider is synchronous, else schedule it and wait.
	 *
	 * `runTask()` runs a synchronous provider inline, but polls an asynchronous one
	 * without a bound, so that case is scheduled and waited on here instead.
	 *
	 * @param Task $task The task.
	 * @param IProvider $provider The preferred provider.
	 * @param integer $timeoutSeconds The bound for an asynchronous provider.
	 *
	 * @return Task The finished task.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 */
	private function dispatch(Task $task, IProvider $provider, int $timeoutSeconds): Task {
		if ($provider instanceof ISynchronousProvider) {
			return $this->taskManager->runTask($task);
		}

		$this->taskManager->scheduleTask($task);
		return $this->waitFor(task: $task, timeoutSeconds: $timeoutSeconds);
	}//end dispatch()

	/**
	 * Wait for a scheduled task to finish, at most the given time; cancel it on timeout.
	 *
	 * @param Task $task The scheduled task.
	 * @param integer $timeoutSeconds The bound.
	 *
	 * @return Task The finished task.
	 *
	 * @throws ProviderUnavailableException When the bound runs out.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 */
	private function waitFor(Task $task, int $timeoutSeconds): Task {
		$taskId = (int)$task->getId();
		$deadline = $this->now() + $timeoutSeconds;

		while (true) {
			$task = $this->taskManager->getTask($taskId);
			$status = $task->getStatus();
			if ($status !== Task::STATUS_SCHEDULED && $status !== Task::STATUS_RUNNING) {
				return $task;
			}

			if ($this->now() >= $deadline) {
				$this->cancelQuietly(taskId: $taskId);

				throw new ProviderUnavailableException(
					"The AI provider did not answer within {$timeoutSeconds} seconds. " . $this->adminMessage(),
					504
				);
			}

			$this->pause();
		}//end while
	}//end waitFor()

	/**
	 * Cancel a timed-out task; a refusal to cancel is logged, never raised.
	 *
	 * @param int $taskId The task id.
	 *
	 * @return void
	 */
	private function cancelQuietly(int $taskId): void {
		try {
			$this->taskManager->cancelTask($taskId);
		} catch (Throwable $e) {
			$this->logger->info(
				message: '[NextcloudTaskClient] Could not cancel a timed-out task',
				context: ['file' => __FILE__, 'line' => __LINE__, 'taskId' => $taskId, 'error' => $e->getMessage()]
			);
		}
	}//end cancelQuietly()

	/**
	 * The current time in seconds.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 */
	protected function now(): int {
		if ($this->timeFactory === null) {
			return time();
		}

		return $this->timeFactory->getTime();
	}//end now()

	/**
	 * Wait one second between polls. Overridden in tests.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-1
	 */
	protected function pause(): void {
		sleep(1);
	}//end pause()
}//end class
