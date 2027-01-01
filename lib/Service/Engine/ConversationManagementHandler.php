<?php

/**
 * Hermiq Chat Conversation Management Handler.
 *
 * Handler for conversation lifecycle management: title generation, summarisation.
 * Ported from `OCA\OpenRegister\Mcp\Service\Chat\ConversationManagementHandler`,
 * re-pointed at the `Conversation`/`Message` OR objects (agent-engine-schemas) via
 * `ObjectService`, and at `ProviderFactory` instead of OR's inline per-provider
 * LLPhant config building.
 *
 * Ground-truth adaptation (documented per the pause protocol — "document,
 * continue"): the ported original's Fireworks title/summary path invoked
 * `ResponseGenerationHandler::callFireworksChatAPI()` via reflection — a method
 * that does not exist on `ResponseGenerationHandler` at openregister HEAD (only
 * `callFireworksChatAPIWithHistory($apiKey, $model, $baseUrl, $messageHistory,
 * $functions)` does, taking a message-history array, not a single prompt
 * string). That reflection call would throw `ReflectionException` at runtime —
 * a latent, apparently-never-exercised bug in the ground truth. This port
 * calls `ProviderFactory::callFireworksChat()` (the ported
 * `callFireworksChatAPIWithHistory`) with a single-message history
 * (`[Message::user($prompt)]`), which produces an identical Fireworks API
 * request shape and actually works.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use DateTime;
use Exception;
use LLPhant\Chat\Message as LLPhantMessage;
use OCA\Hermiq\Service\Llm\AnthropicChatRun;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Handles conversation title generation, summarisation, and uniqueness.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) carried in with chat-how-an-answer-came-about; splitting it
 * is follow-up work, not part of this merge.
 */
class ConversationManagementHandler {
	use SanitizesForSaveTrait;

	/**
	 * OpenRegister register slug that holds Hermiq agent-engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * Maximum tokens before triggering summarisation.
	 *
	 * @var int
	 */
	private const MAX_TOKENS_BEFORE_SUMMARY = 4000;

	/**
	 * Number of recent messages to keep when summarising.
	 *
	 * @var int
	 */
	private const RECENT_MESSAGES_COUNT = 10;

	/**
	 * Upper bound on how many historical messages a single summarisation pass
	 * will consider (resource guard; not present in the ported original,
	 * which had no cap — see class docblock for the adaptation rationale).
	 *
	 * @var int
	 */
	private const MAX_MESSAGES_FOR_SUMMARY = 1000;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write.
	 * @param ProviderFactory $providerFactory LLM provider resolution.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ProviderFactory $providerFactory,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Generate a conversation title from the first user message.
	 *
	 * Uses the configured LLM; falls back to a truncated-message title when no
	 * provider is configured or generation fails.
	 *
	 * @param string $firstMessage First user message.
	 * @param string|null $organisation The conversation's organisation
	 *                                  (tenant-model-policy); null skips policy
	 *                                  enforcement (backward-compatible default —
	 *                                  see ProviderFactory::createChatDriver()).
	 *
	 * @return string Generated title.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-run-time-enforcement-of-the-effective-model-policy
	 */
	public function generateConversationTitle(string $firstMessage, ?string $organisation = null): string {
		$this->logger->info(
			message: '[ConversationManagementHandler] Generating conversation title',
			context: ['file' => __FILE__, 'line' => __LINE__]
		);

		$prompt = 'Generate a short, descriptive title (max 60 characters) for a conversation ';
		$prompt .= "that starts with this message:\n\n";
		$prompt .= "\"{$firstMessage}\"\n\n";
		$prompt .= 'Title:';

		try {
			$title = $this->generateTextViaConfiguredLlm(prompt: $prompt, organisation: $organisation);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[ConversationManagementHandler] Failed to generate title, using fallback',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'error' => $e->getMessage(),
				]
			);
			return $this->generateFallbackTitle(message: $firstMessage);
		}

		$title = trim($title, "\"'");
		if (strlen($title) > 60) {
			$title = substr($title, 0, 57) . '...';
		}

		return $title;
	}//end generateConversationTitle()

	/**
	 * Ensure a conversation title is unique for a user-agent combination.
	 *
	 * Appends a numeric suffix (`Title (2)`, `Title (3)`, ...) when a
	 * conversation with the same title already exists for this user + agent.
	 *
	 * Adapted from the ported original's `ConversationMapper::findTitlesByUserAgent()`
	 * (a database `LIKE '{baseTitle}%'` query): fetches this user+agent's
	 * conversations via `ObjectService` equality filters, then applies the
	 * prefix match in PHP (`str_starts_with()`), since ObjectService's filter
	 * config is equality-based, not a LIKE query. Functionally equivalent for
	 * the bounded per-user-per-agent conversation set.
	 *
	 * @param string $baseTitle Base title to check.
	 * @param string $userId User id.
	 * @param string $agentId Agent UUID.
	 *
	 * @return string Unique title, with a numeric suffix if needed.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function ensureUniqueTitle(string $baseTitle, string $userId, string $agentId): string {
		$this->logTitleStep(
			message: 'Ensuring unique title',
			context: ['baseTitle' => $baseTitle, 'userId' => $userId, 'agentId' => $agentId]
		);

		$conversations = $this->userAgentConversations(userId: $userId, agentId: $agentId);
		$existingTitles = $this->titlesStartingWith(baseTitle: $baseTitle, conversations: $conversations);
		if (in_array($baseTitle, $existingTitles, true) === false) {
			return $baseTitle;
		}

		$uniqueTitle = $baseTitle . ' (' . ($this->highestTitleSuffix(baseTitle: $baseTitle, titles: $existingTitles) + 1) . ')';
		$this->logTitleStep(
			message: 'Generated unique title',
			context: ['baseTitle' => $baseTitle, 'uniqueTitle' => $uniqueTitle, 'foundTitles' => count($existingTitles)]
		);

		return $uniqueTitle;
	}//end ensureUniqueTitle()

	/**
	 * The conversations of one user with one agent (the bounded set a title is made unique within).
	 *
	 * @param string $userId  User id.
	 * @param string $agentId Agent UUID.
	 *
	 * @return array<int, mixed> The conversations found.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	private function userAgentConversations(string $userId, string $agentId): array {
		return $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::CONVERSATION_SCHEMA)
			->findAll(config: ['filters' => ['userId' => $userId, 'agentId' => $agentId], 'limit' => 500]);
	}//end userAgentConversations()

	/**
	 * Log one step of making a title unique.
	 *
	 * @param string               $message What happened, without the handler prefix.
	 * @param array<string, mixed> $context What it was about.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	private function logTitleStep(string $message, array $context): void {
		$this->logger->info(
			message: '[ConversationManagementHandler] ' . $message,
			context: ['file' => __FILE__] + $context
		);
	}//end logTitleStep()

	/**
	 * The titles of the found conversations that start with the base title.
	 *
	 * @param string            $baseTitle     The base title.
	 * @param array<int, mixed> $conversations The conversations found for the user and agent.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	private function titlesStartingWith(string $baseTitle, array $conversations): array {
		$titles = [];
		foreach ($conversations as $conversation) {
			if (($conversation instanceof ObjectEntity) === false) {
				continue;
			}

			$title = $conversation->getObject()['title'] ?? null;
			if (is_string($title) === true && str_starts_with($title, $baseTitle) === true) {
				$titles[] = $title;
			}
		}

		return $titles;
	}//end titlesStartingWith()

	/**
	 * The highest numeric suffix among `<base> (<n>)` titles, at least 1.
	 *
	 * @param string             $baseTitle The base title.
	 * @param array<int, string> $titles    The titles that start with the base title.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	private function highestTitleSuffix(string $baseTitle, array $titles): int {
		$maxNumber = 1;
		$pattern = '/^' . preg_quote($baseTitle, '/') . ' \((\d+)\)$/';
		foreach ($titles as $title) {
			if (preg_match($pattern, $title, $matches) === 1 && (int)$matches[1] > $maxNumber) {
				$maxNumber = (int)$matches[1];
			}
		}

		return $maxNumber;
	}//end highestTitleSuffix()

	/**
	 * Keep the turn's context usage on the session as `metadata.contextUsage`
	 * (chat-how-an-answer-came-about D4). It never writes `metadata.token_count`:
	 * that key would switch on checkAndSummarize(), which has never run in
	 * production (design D6). Never throws; a failure is logged.
	 *
	 * @param string                                                          $conversationId The session uuid.
	 * @param array{usedTokens: int, windowTokens: int|null, estimated: bool} $contextUsage   The usage.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	public function recordContextUsage(string $conversationId, array $contextUsage): void {
		try {
			$conversation = $this->objectService->find(
				id: $conversationId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);
			if ($conversation === null) {
				return;
			}

			$data = self::withContextUsage(data: $conversation->getObject(), contextUsage: $contextUsage);
			$this->saveConversation(data: $data, conversationId: $conversationId);
		} catch (Throwable $e) {
			$this->logContextUsageFailure(conversationId: $conversationId, error: $e);
		}
	}//end recordContextUsage()

	/**
	 * Save a conversation payload under its uuid.
	 *
	 * @param array<string, mixed> $data           The conversation payload.
	 * @param string               $conversationId The session uuid.
	 *
	 * @return void
	 */
	private function saveConversation(array $data, string $conversationId): void {
		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: $conversationId
			)
		);
	}//end saveConversation()

	/**
	 * The conversation data with the usage under `metadata.contextUsage`.
	 *
	 * @param array<string, mixed> $data         The conversation payload.
	 * @param array<string, mixed> $contextUsage The usage.
	 *
	 * @return array<string, mixed> The payload with the usage set.
	 */
	private static function withContextUsage(array $data, array $contextUsage): array {
		$metadata = ($data['metadata'] ?? []);
		if (is_array($metadata) === false) {
			$metadata = [];
		}

		$metadata['contextUsage'] = $contextUsage;
		$data['metadata'] = $metadata;

		return $data;
	}//end withContextUsage()

	/**
	 * Log that the context usage could not be recorded.
	 *
	 * @param string    $conversationId The session uuid.
	 * @param Throwable $error          What went wrong.
	 *
	 * @return void
	 */
	private function logContextUsageFailure(string $conversationId, Throwable $error): void {
		$this->logger->warning(
			message: '[ConversationManagementHandler] Could not record the context usage',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'conversationId' => $conversationId,
				'error' => $error->getMessage(),
			]
		);
	}//end logContextUsageFailure()

	/**
	 * Check whether a conversation needs summarisation and, if so, create one.
	 *
	 * Triggers when `metadata.token_count` exceeds `MAX_TOKENS_BEFORE_SUMMARY`
	 * and no summary has run in the last hour. Never throws — failures are
	 * logged and the conversation is left unchanged.
	 *
	 * @param ObjectEntity $conversation The Conversation object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-2
	 * @spec openspec/specs/agent-engine-port/spec.md#REQ-SPCOV-009
	 */
	public function checkAndSummarize(ObjectEntity $conversation): void {
		$metadata = ($conversation->getObject()['metadata'] ?? []);
		if (is_array($metadata) === false) {
			$metadata = [];
		}

		if ($this->summaryIsDue(metadata: $metadata) === false) {
			return;
		}

		$this->logger->info(
			message: '[ConversationManagementHandler] Triggering conversation summarisation',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'conversationId' => (string)$conversation->getUuid(),
				'tokenCount' => ($metadata['token_count'] ?? 0),
			]
		);

		try {
			$this->summarize(conversation: $conversation, metadata: $metadata);
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[ConversationManagementHandler] Failed to summarise conversation',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
		}
	}//end checkAndSummarize()

	/**
	 * Summarise every message but the most recent ones into the conversation's
	 * metadata. Nothing happens when there are no older messages.
	 *
	 * @param ObjectEntity         $conversation The conversation.
	 * @param array<string, mixed> $metadata     Its current metadata.
	 *
	 * @return void
	 *
	 * @throws Throwable When fetching, generating or saving fails.
	 */
	private function summarize(ObjectEntity $conversation, array $metadata): void {
		$allMessages = $this->fetchAllMessages(conversationId: (string)$conversation->getUuid());
		$messagesToSummarize = array_slice($allMessages, 0, -self::RECENT_MESSAGES_COUNT);
		if (empty($messagesToSummarize) === true) {
			return;
		}

		// Tenant-model-policy: the Conversation object already carries its
		// organisation (ObjectEntity metadata) — no new lookup needed.
		$organisation = (string)($conversation->getOrganisation() ?? '');
		$metadata['summary'] = $this->generateSummary(messages: $messagesToSummarize, organisation: $organisation);
		$metadata['last_summary_at'] = (new DateTime())->format('c');
		$metadata['summarized_messages'] = count($messagesToSummarize);

		$this->saveSummary(conversation: $conversation, metadata: $metadata);
	}//end summarize()

	/**
	 * Write the conversation back with its new summary metadata.
	 *
	 * @param ObjectEntity         $conversation The conversation.
	 * @param array<string, mixed> $metadata     Its metadata with the new summary.
	 *
	 * @return void
	 */
	private function saveSummary(ObjectEntity $conversation, array $metadata): void {
		$conversationUuid = (string)$conversation->getUuid();
		$data = $conversation->getObject();
		$data['metadata'] = $metadata;

		$target = new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA);
		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(target: $target, uuid: $conversationUuid)
		);

		$this->logger->info(
			message: '[ConversationManagementHandler] Conversation summarised',
			context: ['file' => __FILE__, 'line' => __LINE__, 'conversationId' => $conversationUuid, 'summaryLength' => strlen($metadata['summary'])]
		);
	}//end saveSummary()

	/**
	 * Whether the token count reached the summary bound and no summary ran in
	 * the last hour. A malformed last-summary time counts as no summary.
	 *
	 * @param array<string, mixed> $metadata The conversation's metadata.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-2
	 */
	private function summaryIsDue(array $metadata): bool {
		$tokenCount = $metadata['token_count'] ?? 0;
		if ($tokenCount < self::MAX_TOKENS_BEFORE_SUMMARY) {
			return false;
		}

		$lastSummary = $metadata['last_summary_at'] ?? null;
		if ($lastSummary === null) {
			return true;
		}

		try {
			$lastSummaryTime = new DateTime($lastSummary);
		} catch (Exception) {
			return true;
		}

		return ((time() - $lastSummaryTime->getTimestamp()) / 3600) >= 1;
	}//end summaryIsDue()

	/**
	 * Fetch every Message for a conversation, oldest-first, up to
	 * `MAX_MESSAGES_FOR_SUMMARY`.
	 *
	 * @param string $conversationId Conversation UUID.
	 *
	 * @return array<int, ObjectEntity> The conversation's Message objects, ascending.
	 */
	private function fetchAllMessages(string $conversationId): array {
		// _rbac false: a SessionTurn is readable by its owner only (hermiq#976), and a
		// summary of a shared session must cover every participant's turns. This runs
		// inside the engine turn, after its owner-or-participant check on the session.
		$messages = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema('agentsessionturn')
			->findAll(
				config: [
					'filters' => ['sessionId' => $conversationId],
					'sort' => ['_created' => 'ASC'],
					'limit' => self::MAX_MESSAGES_FOR_SUMMARY,
				],
				_rbac: false
			);

		return array_values(array_filter($messages, static fn ($object): bool => $object instanceof ObjectEntity));
	}//end fetchAllMessages()

	/**
	 * Generate a concise summary of a set of Message objects via the
	 * configured LLM.
	 *
	 * @param array<int, ObjectEntity> $messages Messages to summarise, oldest-first.
	 * @param string|null $organisation The conversation's organisation
	 *                                  (tenant-model-policy); null skips
	 *                                  policy enforcement.
	 *
	 * @return string Summary text.
	 *
	 * @throws \OCA\Hermiq\Service\Llm\ProviderUnavailableException When no chat
	 *                                                              provider is configured or reachable.
	 * @throws \OCA\Hermiq\Service\Llm\ModelPolicyViolationException When `$organisation`
	 *                                                               is given and the resolved pair is outside its effective policy.
	 */
	private function generateSummary(array $messages, ?string $organisation = null): string {
		$conversationText = '';
		foreach ($messages as $message) {
			$data = $message->getObject();
			$role = 'Assistant';
			if (($data['role'] ?? null) === 'user') {
				$role = 'User';
			}

			$conversationText .= "{$role}: " . ($data['content'] ?? '') . "\n\n";
		}

		$prompt = 'Summarize the following conversation concisely. ';
		$prompt .= "Focus on key topics, decisions, and information discussed:\n\n";
		$prompt .= $conversationText;
		$prompt .= "\n\nSummary:";

		return $this->generateTextViaConfiguredLlm(prompt: $prompt, organisation: $organisation);
	}//end generateSummary()

	/**
	 * One completion from the configured model, under the organisation's model policy.
	 *
	 * The same path the conversation title uses, for other one-shot callers (the
	 * knowledge-graph extractor). Throws when no provider is available.
	 *
	 * @param string $prompt The prompt.
	 * @param string|null $organisation The organisation whose model policy applies.
	 *
	 * @return string The model's answer.
	 *
	 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
	 */
	public function generateText(string $prompt, ?string $organisation = null): string {
		return $this->generateTextViaConfiguredLlm(prompt: $prompt, organisation: $organisation);
	}//end generateText()

	/**
	 * Generate free text against whichever chat provider `hermiq.llm` currently
	 * selects. Shared by title generation and summarisation.
	 *
	 * @param string $prompt The prompt text.
	 * @param string|null $organisation The calling organisation (tenant-model-policy);
	 *                                  null skips policy enforcement (background
	 *                                  callers with no organisation context).
	 *
	 * @return string Generated text.
	 *
	 * @throws \OCA\Hermiq\Service\Llm\ProviderUnavailableException When no chat
	 *                                                              provider is configured or reachable.
	 * @throws \OCA\Hermiq\Service\Llm\ModelPolicyViolationException When `$organisation`
	 *                                                               is given and the resolved pair is outside its effective policy.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) LLPhant's Message::user() factory is the
	 * library's public API — there is no injectable seam.
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-run-time-enforcement-of-the-effective-model-policy
	 */
	private function generateTextViaConfiguredLlm(string $prompt, ?string $organisation = null): string {
		$llmConfig = $this->providerFactory->getLlmConfig();
		$driver = $this->providerFactory->createChatDriver(llmConfig: $llmConfig, organisation: $organisation);

		if ($driver->provider === 'fireworks') {
			return $this->providerFactory->callFireworksChat(
				credentialId: (string)$driver->credentialId,
				model: $driver->model,
				baseUrl: (string)$driver->baseUrl,
				messageHistory: [LLPhantMessage::user($prompt)]
			);
		}

		if ($driver->provider === 'anthropic') {
			$anthropicRun = new AnthropicChatRun(credentialId: (string)$driver->credentialId, model: $driver->model);
			$anthropicRun->baseUrl = (string)$driver->baseUrl;
			$anthropicRun->messageHistory = [LLPhantMessage::user($prompt)];
			$anthropicRun->authMode = (string)$driver->authMode;
			$anthropicRun->executionMode = $driver->executionMode;
			return $this->providerFactory->callAnthropicChat(run: $anthropicRun);
		}

		if ($driver->provider === 'nextcloud') {
			return $this->providerFactory->generateViaNextcloud(prompt: $prompt);
		}

		// OpenAI and OpenAI-compatible in Responses API mode (models-provider-connections D4).
		if ($driver->apiMode === ProviderFactory::API_MODE_RESPONSES) {
			return $this->providerFactory->callOpenAiResponses(driver: $driver, messageHistory: [LLPhantMessage::user($prompt)]);
		}

		// OpenAI / Ollama: driver->chat is a ready LLPhant chat instance.
		return $driver->chat->generateText($prompt);
	}//end generateTextViaConfiguredLlm()

	/**
	 * Generate a fallback title by truncating the message to ~60 characters,
	 * breaking on a word boundary when possible.
	 *
	 * @param string $message Message text.
	 *
	 * @return string Fallback title.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	private function generateFallbackTitle(string $message): string {
		$title = substr($message, 0, 60);

		if (strlen($message) > 60) {
			$lastSpace = strrpos($title, ' ');
			if ($lastSpace !== false && $lastSpace > 30) {
				$title = substr($title, 0, $lastSpace);
			}

			$title .= '...';
		}

		return $title;
	}//end generateFallbackTitle()
}//end class
