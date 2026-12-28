<?php

/**
 * Hermiq case-assistant conversational surface.
 *
 * Orchestrates one turn of the minimal `POST /api/assistant/converse`
 * endpoint (case-assistant-surface): a deliberately narrower sibling of
 * `Engine::processMessage()` that skips OR-wide RAG search
 * (`ContextRetrievalHandler`) and the agent-context-system preamble
 * (`ContextAssembler`) — this surface's grounding is the caller-supplied
 * `context.contextData` — and, critically, guarantees zero tool execution
 * BY CONSTRUCTION rather than by configuration. See
 * openspec/changes/case-assistant-surface/design.md Decision 1 for why an
 * empty `Agent.tools`/`selectedTools` pair does NOT achieve that (it
 * resolves to "every discovered tool is allowed" in `ToolLoop`).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Assistant
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/tasks.md#task-1-1
 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Assistant;

use Exception;
use OCA\Hermiq\Kernel\Contracts\AssistantServiceInterface;
use OCA\Hermiq\Service\Agent\AgentAvailability;
use OCA\Hermiq\Service\Engine\MessageHistoryHandler;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\Hermiq\Service\GuardrailBlockedException;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\Hermiq\Service\Literacy\LiteracyRequirement;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SaveActor;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;

/**
 * AssistantService orchestrates a single tool-free, context-grounded chat turn.
 *
 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/tasks.md#task-1-1
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Composes the same handler set
 * Engine::processMessage() does, minus the two RAG-specific handlers this
 * surface deliberately skips (design.md Decision 2).
 * @SuppressWarnings(PHPMD.LongVariable)           `$guardrailPolicyService` is a promoted
 * constructor collaborator named after its class (GuardrailPolicyService) —
 * shortening it would obscure which service is injected.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) The count went over the threshold when the unit-size slices
 *   split long methods into private helpers; moving those helpers into a collaborator is follow-up.
 */
class AssistantService implements AssistantServiceInterface {
	use SanitizesForSaveTrait;

	/**
	 * OpenRegister register slug that holds Hermiq agent-engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for agent objects.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * Sentinel tool-whitelist entry meaning "this agent is intentionally
	 * tool-less" — it matches no real tool id, so a whitelist containing only it
	 * deterministically resolves to zero functions (design.md Decision 1).
	 *
	 * Aliased to `ToolGrantResolver::NO_TOOLS_SENTINEL` rather than re-spelled:
	 * the resolver now recognises the value to tell a deliberate no-tools agent
	 * apart from one whose grants resolve to zero by accident (which raises
	 * `ToolGrantResolutionException`). Two independent copies of the string would
	 * mean a rename here silently turns these agents into "broken grants".
	 *
	 * @var string
	 */
	private const NO_TOOLS_SENTINEL = ToolGrantResolver::NO_TOOLS_SENTINEL;

	/**
	 * Marker written to `Conversation.metadata.surface` for conversations
	 * created by this endpoint (informational only — does not gate access).
	 *
	 * @var string
	 */
	private const SURFACE_MARKER = 'assistant-converse';

	/**
	 * Maximum accepted `message` length (characters).
	 *
	 * @var int
	 */
	private const MAX_MESSAGE_LENGTH = 8000;

	/**
	 * Maximum accepted JSON-encoded `context.contextData` length (characters).
	 *
	 * @var int
	 */
	private const MAX_CONTEXT_DATA_LENGTH = 20000;

	/**
	 * Maximum accepted `text` length for `detectPii()` (characters).
	 *
	 * @var int
	 *
	 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/tasks.md#task-1-1
	 */
	private const MAX_DETECT_TEXT_LENGTH = 12000;

	/**
	 * Detector-agent display name template (`sprintf` with the calling app id).
	 *
	 * @var string
	 */
	private const DETECTOR_AGENT_NAME_TEMPLATE = 'PII Span Detector (%s)';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write.
	 * @param MessageHistoryHandler $historyHandler Message storage/history (shared with Engine).
	 * @param ResponseGenerationHandler $responseHandler LLM call orchestration (shared with Engine).
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param IAppManager $appManager Decides whether `context.app` names an installed, enabled app.
	 * @param GuardrailPolicyService|null $guardrailPolicyService Resolves + applies the effective
	 *                                                            GuardrailPolicy's input/output
	 *                                                            filters. Nullable purely so a
	 *                                                            hypothetical install predating
	 *                                                            agent-guardrails sees a fully-open
	 *                                                            fallback (mirrors
	 *                                                            `Engine::resolveGuardrailPolicy()`);
	 *                                                            real DI always provides it.
	 * @param LiteracyRequirement|null $literacy The course requirement (compliance-ai-literacy).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/tasks.md#task-1-1
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly MessageHistoryHandler $historyHandler,
		private readonly ResponseGenerationHandler $responseHandler,
		private readonly LoggerInterface $logger,
		private readonly IAppManager $appManager,
		private readonly ?GuardrailPolicyService $guardrailPolicyService = null,
		private readonly ?LiteracyRequirement $literacy = null,
	) {
	}//end __construct()

	/**
	 * Run one conversational turn.
	 *
	 * @param string $userId Authenticated caller (must own `$sessionId`, when given).
	 * @param string|null $sessionId Existing conversation UUID, or null to start a new one.
	 * @param string $message The user's message text.
	 * @param array $context `{app, objectType?, objectRef?, contextData?}` — `app` is
	 *                       required so a new conversation's dedicated Agent can be
	 *                       provisioned/found.
	 *
	 * @return array{sessionId: string, reply: string, usage: array<string, int|float>}
	 *
	 * @throws Exception On validation failure (code 400), unknown session (404), foreign
	 *                   session (403), or a downstream LLM/provider failure.
	 * @throws GuardrailBlockedException When the input is refused by the effective GuardrailPolicy.
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/tasks.md#task-1-1
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	public function converse(string $userId, ?string $sessionId, string $message, array $context): array {
		// Compliance-ai-literacy: an organisation may require the course first.
		$this->literacy?->assertMayUseAgents(uid: $userId);
		$this->validateMessage(message: $message);
		$app = $this->validateContext(context: $context);

		$conversation = $this->resolveConversation(sessionId: $sessionId, owner: new ConversationOwner(userId: $userId, app: $app));
		$conversationId = (string)$conversation->getUuid();

		// _rbac false: the case-assistant agent is provisioned once per app as a
		// private agent (so it stays out of the catalog), owned by whoever triggered
		// the provisioning. The Agent read rule (hermiq#976) would hide it from every
		// other user. resolveConversation() above already checked the session is the
		// caller's own; tenancy still applies.
		$agent = $this->objectService->find(
			id: (string)$conversation->getObject()['agentId'],
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
			_rbac: false
		);

		// Agents-switch-off-and-stop: a switched-off agent answers nothing, and the
		// question is not stored.
		(new AgentAvailability())->assertRunnable(agent: $agent);

		$guardrailPolicy = $this->resolveGuardrailPolicy(organisation: (string)($conversation->getOrganisation() ?? ''));
		$message = $this->filteredInput(conversation: $conversation, turn: ['policy' => $guardrailPolicy, 'text' => $message]);

		$reply = $this->replyTo(conversation: $conversation, turn: ['agent' => $agent, 'message' => $message, 'context' => $context]);
		$outputFilter = $this->guardrailPolicyService?->filterOutput(policy: $guardrailPolicy, text: $reply)
			?? ['text' => $reply, 'blocked' => false, 'reason' => null];
		$reply = (string)$outputFilter['text'];
		$this->historyHandler->storeMessage(conversationId: $conversationId, role: 'assistant', content: $reply);

		return [
			'sessionId' => $conversationId,
			'reply' => $reply,
			'usage' => $this->responseHandler->lastUsage,
		];
	}//end converse()

	/**
	 * The user's message after the organisation's guardrail input filter.
	 *
	 * @param ObjectEntity                                       $conversation The conversation.
	 * @param array{policy: array<string, mixed>, text: string} $turn         The guardrail policy and the message.
	 *
	 * @return string The filtered message.
	 *
	 * @throws GuardrailBlockedException When the policy blocks the message.
	 */
	private function filteredInput(ObjectEntity $conversation, array $turn): string {
		$inputFilter = $this->guardrailPolicyService?->filterInput(policy: $turn['policy'], text: $turn['text'])
			?? ['text' => $turn['text'], 'blocked' => false, 'reason' => null];

		if ($inputFilter['blocked'] === true) {
			$this->logger->warning(
				message: '[AssistantService] Input blocked by guardrail policy',
				context: ['file' => __FILE__, 'line' => __LINE__, 'conversationId' => (string)$conversation->getUuid()]
			);
			throw new GuardrailBlockedException(reason: (string)$inputFilter['reason']);
		}

		return (string)$inputFilter['text'];
	}//end filteredInput()

	/**
	 * Store the user's turn and generate the reply. The earlier turns only go into
	 * the history: generateResponse() appends this turn itself (user-turn-sent-once).
	 *
	 * @param ObjectEntity                                                               $conversation The conversation.
	 * @param array{agent: ObjectEntity, message: string, context: array<string, mixed>} $turn         The agent, message and page context.
	 *
	 * @return string The model's reply.
	 */
	private function replyTo(ObjectEntity $conversation, array $turn): string {
		$conversationId = (string)$conversation->getUuid();
		$extras = ['context' => $turn['context']];
		$userTurn = $this->historyHandler->storeMessage(conversationId: $conversationId, role: 'user', content: $turn['message'], extras: $extras);
		$turnHistory = $this->historyHandler->buildTurnHistory(conversationId: $conversationId, currentTurn: $userTurn, turnText: $turn['message']);

		$responseRun = new ResponseTurnRun(
			userMessage: $turnHistory['turnText'],
			context: ['text' => $this->renderContextData(context: $turn['context']), 'sources' => []]
		);
		$responseRun->messageHistory = $turnHistory['history'];
		$responseRun->agent = $turn['agent'];
		$responseRun->cnAiContext = $this->cnAiContextFor(context: $turn['context']);
		return $this->responseHandler->generateResponse(run: $responseRun);
	}//end replyTo()

	/**
	 * Run one stateless, structured PII/redaction-span detection call.
	 *
	 * Deliberately does NOT persist a `Conversation`/`Message` (design.md
	 * Decision 2) and deliberately bypasses the effective `GuardrailPolicy`'s
	 * PII input-redaction action while keeping prompt-injection filtering
	 * active (design.md Decision 1) — the caller's document text must reach
	 * the model unredacted for detection to work at all.
	 *
	 * @param string $userId Authenticated caller (only used for logging — no
	 *                       per-user state is created by this call).
	 * @param string $text The document text to scan (already length-capped
	 *                     by the caller's own bound, further capped here).
	 * @param array $context `{app, objectType?, objectRef?}` — `app` is
	 *                       required so a dedicated detector Agent can be
	 *                       provisioned/found.
	 *
	 * @return array{spans: array<int, array<string, mixed>>, usage: array<string, int|float>}
	 *
	 * @throws Exception On validation failure (code 400) or malformed model
	 *                   output (code 502).
	 * @throws GuardrailBlockedException When the input is refused by the
	 *                                   effective GuardrailPolicy's
	 *                                   prompt-injection filter.
	 *
	 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/tasks.md#task-1-2
	 */
	public function detectPii(string $userId, string $text, array $context): array {
		$this->validateDetectText(text: $text);
		$app = $this->validateContext(context: $context);

		$guardrailPolicy = $this->resolveGuardrailPolicy(organisation: '');
		$guardrailPolicy['inputFilters']['piiAction'] = 'off';

		$inputFilter = $this->guardrailPolicyService?->filterInput(
			policy: $guardrailPolicy,
			text: $text
		) ?? ['text' => $text, 'blocked' => false, 'reason' => null];

		if ($inputFilter['blocked'] === true) {
			$this->logger->warning(
				message: '[AssistantService] detectPii input blocked by guardrail policy',
				context: ['file' => __FILE__, 'line' => __LINE__, 'app' => $app, 'userId' => $userId]
			);
			throw new GuardrailBlockedException(reason: (string)$inputFilter['reason']);
		}

		$agent = $this->findOrCreateDetectorAgent(app: $app);

		$responseRun = new ResponseTurnRun(userMessage: $text, context: ['text' => '', 'sources' => []]);
		$responseRun->agent = $agent;
		$responseRun->cnAiContext = $this->cnAiContextFor(context: $context);
		$reply = $this->responseHandler->generateResponse(run: $responseRun);

		$spans = $this->parseDetectPiiReply(reply: $reply);

		return [
			'spans' => $spans,
			'usage' => $this->responseHandler->lastUsage,
		];
	}//end detectPii()

	/**
	 * Validate the `text` field for `detectPii()`.
	 *
	 * @param string $text The document text.
	 *
	 * @return void
	 *
	 * @throws Exception (code 400) When empty or over the length cap.
	 */
	private function validateDetectText(string $text): void {
		if (trim($text) === '') {
			throw new Exception('text is required', 400);
		}

		if (strlen($text) > self::MAX_DETECT_TEXT_LENGTH) {
			throw new Exception(
				'text exceeds the maximum length of ' . self::MAX_DETECT_TEXT_LENGTH . ' characters',
				400
			);
		}
	}//end validateDetectText()

	/**
	 * Find, or idempotently create, the dedicated tool-locked PII-detector
	 * Agent for `$app` — the same `tools: ['__none__']` sentinel pattern as
	 * `findOrCreateAgent()`, distinct name and prompt (design.md Decision 3).
	 *
	 * @param string $app Calling app id.
	 *
	 * @return ObjectEntity The Agent object.
	 *
	 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-3
	 */
	private function findOrCreateDetectorAgent(string $app): ObjectEntity {
		return $this->provisionAgent(
			app: $app,
			agent: new AgentProvisioning(
				name: sprintf(self::DETECTOR_AGENT_NAME_TEMPLATE, $app),
				description: 'Auto-provisioned tool-free structured PII/redaction-span detector for '
				. 'the ' . $app . ' woo-llm-anonymisation surface. Do not add tools — this Agent is '
				. 'deliberately locked to zero tool execution.',
				prompt: $this->detectPiiSystemPrompt()
			)
		);
	}//end findOrCreateDetectorAgent()

	/**
	 * System prompt for the PII-span-detector agent — instructs strict
	 * JSON-only output so `parseDetectPiiReply()` can parse a structured
	 * span list instead of prose.
	 *
	 * @return string
	 */
	private function detectPiiSystemPrompt(): string {
		return 'You are a precise PII and redaction-span detector for Dutch government Woo '
			. '(Wet open overheid) document disclosure review. You are given a block of document text. '
			. 'Identify every span that should be considered for redaction before public disclosure: '
			. 'persons\' names, BSN (burgerservicenummer), postal addresses, phone numbers, email '
			. 'addresses, signatures, and medical or financial mentions about an identifiable natural '
			. 'person. Respond with STRICT JSON ONLY, no prose, no markdown code fence, in exactly this '
			. 'shape: {"spans":[{"start":<int>,"end":<int>,"category":'
			. '"<person|bsn|address|contact|signature|medical|financial>","confidence":"<low|medium|high>"}]}. '
			. '`start`/`end` are character offsets into the EXACT text you were given (0-indexed, `end` '
			. 'exclusive). Do NOT repeat the matched substring anywhere in your response — offsets and a '
			. 'category label are sufficient. If nothing should be redacted, respond with {"spans":[]}.';
	}//end detectPiiSystemPrompt()

	/**
	 * Parse a `detectPii()` model reply into a validated spans array.
	 *
	 * Strips a leading/trailing markdown code fence (models routinely wrap
	 * JSON in ```json even when instructed not to), then requires the exact
	 * `{"spans": [...]}` shape — anything else fails loud rather than
	 * returning a partial/guessed result (design.md Decision 4).
	 *
	 * @param string $reply The raw model reply text.
	 *
	 * @return array<int, array<string, mixed>> The validated spans.
	 *
	 * @throws Exception (code 502) When the reply is not the expected JSON shape.
	 */
	private function parseDetectPiiReply(string $reply): array {
		$cleaned = trim($reply);
		$cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned) ?? $cleaned;
		$cleaned = preg_replace('/\s*```$/', '', $cleaned) ?? $cleaned;

		$decoded = json_decode(trim($cleaned), true);
		if (is_array($decoded) === false || array_key_exists('spans', $decoded) === false
			|| is_array($decoded['spans']) === false
		) {
			throw new Exception('AI response was not valid PII-span JSON', 502);
		}

		return array_values(array_filter(array_map([$this, 'validSpan'], $decoded['spans'])));
	}//end parseDetectPiiReply()

	/**
	 * One PII span of the model reply in its validated shape, or null when it is malformed.
	 *
	 * @param mixed $span One entry of the reply's `spans`.
	 *
	 * @return array<string, mixed>|null
	 */
	private function validSpan(mixed $span): ?array {
		if (is_array($span) === false || $this->hasSpanShape(span: $span) === false) {
			return null;
		}

		return [
			'start' => $span['start'],
			'end' => $span['end'],
			'category' => $span['category'],
			'confidence' => (string)($span['confidence'] ?? 'medium'),
		];
	}//end validSpan()

	/**
	 * Whether a PII span has integer `start` and `end` and a string `category`.
	 *
	 * @param array<mixed> $span The span.
	 *
	 * @return bool
	 */
	private function hasSpanShape(array $span): bool {
		$bounds = array_filter([($span['start'] ?? null), ($span['end'] ?? null)], 'is_int');

		return count($bounds) === 2 && is_string($span['category'] ?? null);
	}//end hasSpanShape()

	/**
	 * Validate the `message` field.
	 *
	 * @param string $message The message text.
	 *
	 * @return void
	 *
	 * @throws Exception (code 400) When empty or over the length cap.
	 */
	private function validateMessage(string $message): void {
		if (trim($message) === '') {
			throw new Exception('message is required', 400);
		}

		if (strlen($message) > self::MAX_MESSAGE_LENGTH) {
			throw new Exception(
				'message exceeds the maximum length of ' . self::MAX_MESSAGE_LENGTH . ' characters',
				400
			);
		}
	}//end validateMessage()

	/**
	 * Validate the `context` field and return its required `app`.
	 *
	 * @param array $context The context payload.
	 *
	 * @return string The validated `app`.
	 *
	 * @throws Exception (code 400) When `app` is missing or `contextData` is over the length cap.
	 */
	private function validateContext(array $context): string {
		$app = (string)($context['app'] ?? '');
		if ($app === '') {
			throw new Exception('context.app is required', 400);
		}

		$contextData = ($context['contextData'] ?? null);
		if ($contextData !== null) {
			$encoded = json_encode($contextData, JSON_UNESCAPED_SLASHES);
			if ($encoded !== false && strlen($encoded) > self::MAX_CONTEXT_DATA_LENGTH) {
				throw new Exception(
					'context.contextData exceeds the maximum length of ' . self::MAX_CONTEXT_DATA_LENGTH . ' characters',
					400
				);
			}
		}

		return $app;
	}//end validateContext()

	/**
	 * Resolve (load or create) the Conversation this turn runs against.
	 *
	 * @param string|null $sessionId Existing conversation UUID, or null to create one.
	 * @param ConversationOwner $owner The person and app a conversation belongs to.
	 *
	 * @return ObjectEntity The resolved conversation.
	 *
	 * @throws Exception 404 when `$sessionId` does not resolve; 403 when it belongs to another user.
	 */
	private function resolveConversation(?string $sessionId, ConversationOwner $owner): ObjectEntity {
		$userId = $owner->userId;
		$app = $owner->app;
		if ($sessionId !== null && $sessionId !== '') {
			$conversation = $this->objectService->find(
				id: $sessionId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);
			if ($conversation === null) {
				throw new Exception('The session with id ' . $sessionId . ' does not exist', 404);
			}

			if (($conversation->getObject()['userId'] ?? null) !== $userId) {
				throw new Exception('You do not have access to this session', 403);
			}

			return $conversation;
		}

		$agent = $this->findOrCreateAgent(app: $app);

		// 🔑 WHO MAY START A SESSION IS DECIDED HERE, NOT IN THE REGISTER (hermiq#1088).
		// The Session schema grants an owner-scoped `read` and lists no `create`, on
		// purpose (hermiq#319, PrivateSchemaReadRulesTest::testWriteActionsStayOmitted),
		// so the default `_rbac: true` save refuses every non-admin, as the chat did
		// in hermiq#1086. The guard is this surface: the controller resolved the
		// caller (401 otherwise), converse() ran LiteracyRequirement::assertMayUseAgents()
		// (403), and the agent is the app's one shared, tool-locked case-assistant
		// agent every signed-in user talks to (design.md Decision 1, the spec's
		// "authenticated user" scenario). `userId` is always the caller. OpenRegister
		// still stamps `_owner` from the user session, so the owner-only read and the
		// ownership check on reuse above keep working.
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(
				data: [
					'userId' => $userId,
					'agentId' => (string)$agent->getUuid(),
					'title' => 'Case Assistant — ' . $app,
					'metadata' => ['surface' => self::SURFACE_MARKER],
				]
			),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)),
			_rbac: false
		);
	}//end resolveConversation()

	/**
	 * Find, or idempotently create, the dedicated tool-locked Agent for `$app`.
	 *
	 * @param string $app Calling app id.
	 *
	 * @return ObjectEntity The Agent object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/design.md#decision-1
	 */
	private function findOrCreateAgent(string $app): ObjectEntity {
		return $this->provisionAgent(
			app: $app,
			agent: new AgentProvisioning(
				name: 'Case Assistant (' . $app . ')',
				description: 'Auto-provisioned tool-free conversational agent for the ' . $app
				. ' case-assistant surface. Do not add tools — this Agent is deliberately locked '
				. 'to zero tool execution (case-assistant-surface design.md Decision 1).',
				prompt: 'You are a helpful case assistant. Answer only using the CASE CONTEXT '
				. 'provided below and the conversation so far. If the context does not contain the '
				. 'answer, say so honestly instead of guessing. You cannot take any action — you can '
				. 'only discuss and explain.'
			)
		);
	}//end findOrCreateAgent()

	/**
	 * Find, or idempotently create, one shared, tool-locked agent for `$app`.
	 *
	 * 🔑 PROVISIONED BY THE SERVICE, NOT BY THE CALLER (hermiq#1088). The Agent
	 * schema lists no `create`, on purpose (hermiq#319, AgentAuthorizationTest), so
	 * the default save refused every non-admin and the surface stayed dark until an
	 * administrator had used it once for that app. The guard is here instead:
	 *
	 *  - `$app` must be an installed, enabled app (IAppManager), checked before any
	 *    lookup, so an unknown or disabled id finds and creates nothing (400);
	 *  - every field is fixed by the callers in this class; the app id is the only
	 *    part that comes from the request, so a caller cannot shape the agent;
	 *  - `_unowned`: the system owns it, so whoever came first cannot rewrite its
	 *    prompt or tools through OpenRegister's owner admit later.
	 *
	 * The lookup runs with `_rbac: false` too: the agent is private, and under the
	 * Agent read rule (hermiq#976) every other user would miss it and provision a
	 * duplicate. Tenancy still applies to both.
	 *
	 * @param string $app Calling app id.
	 * @param AgentProvisioning $agent The name, description and prompt of an assistant agent being provisioned.
	 *
	 * @return ObjectEntity The Agent object.
	 *
	 * @throws Exception (code 400) When `$app` is not an installed, enabled app.
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/design.md#decision-1
	 */
	private function provisionAgent(string $app, AgentProvisioning $agent): ObjectEntity {
		if ($this->appManager->isEnabledForUser($app) === false) {
			throw new Exception('context.app is not an installed and enabled app: ' . $app, 400);
		}

		$existing = $this->existingAgent(name: $agent->name);
		if ($existing !== null) {
			return $existing;
		}

		$this->logger->info(
			message: '[AssistantService] Provisioning a dedicated tool-free agent',
			context: ['file' => __FILE__, 'line' => __LINE__, 'app' => $app, 'name' => $agent->name]
		);

		return $this->createAgent(agent: $agent);
	}//end provisionAgent()

	/**
	 * The agent already provisioned under a name, if any (read with `_rbac: false`, see
	 * provisionAgent()).
	 *
	 * @param string $name The agent name.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/design.md#decision-1
	 */
	private function existingAgent(string $name): ?ObjectEntity {
		$existing = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::AGENT_SCHEMA)
			->findAll(config: ['filters' => ['name' => $name], 'limit' => 1], _rbac: false);

		foreach ($existing as $candidate) {
			if ($candidate instanceof ObjectEntity) {
				return $candidate;
			}
		}

		return null;
	}//end existingAgent()

	/**
	 * Create the private, tool-free agent.
	 *
	 * @param AgentProvisioning $agent The name, description and prompt of the agent.
	 *
	 * @return ObjectEntity The saved Agent object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/design.md#decision-1
	 */
	private function createAgent(AgentProvisioning $agent): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $this->agentData(agent: $agent)),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				actor: new SaveActor(unowned: true)
			),
			_rbac: false
		);
	}//end createAgent()

	/**
	 * The data of the private, tool-free agent.
	 *
	 * @param AgentProvisioning $agent The name, description and prompt of the agent.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-09-06-case-assistant-surface/design.md#decision-1
	 */
	private function agentData(AgentProvisioning $agent): array {
		return [
			'name' => $agent->name,
			'description' => $agent->description,
			'prompt' => $agent->prompt,
			'tools' => [self::NO_TOOLS_SENTINEL],
			'isPrivate' => true,
			'active' => true,
		];
	}//end agentData()

	/**
	 * Render the caller-supplied `context` into the RAG-shaped grounding text
	 * `ResponseGenerationHandler::generateResponse()` already knows how to
	 * inject ("Use the following context to answer the user's question").
	 *
	 * @param array $context `{app, objectType?, objectRef?, contextData?}`.
	 *
	 * @return string The rendered grounding text, or '' when there is nothing to ground on.
	 */
	private function renderContextData(array $context): string {
		$contextData = ($context['contextData'] ?? null);
		if ($contextData === null || $contextData === [] || $contextData === '') {
			return '';
		}

		if (is_string($contextData) === true) {
			return $contextData;
		}

		$encoded = json_encode($contextData, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
		if ($encoded === false) {
			return '';
		}

		return $encoded;
	}//end renderContextData()

	/**
	 * Build the small `cnAiContext` snapshot forwarded to
	 * `ResponseGenerationHandler`'s "CURRENT APP CONTEXT" system-prompt block.
	 *
	 * @param array $context `{app, objectType?, objectRef?, contextData?}`.
	 *
	 * @return array<string, mixed> The snapshot (contextData omitted — it is
	 *                              rendered separately via `renderContextData()`).
	 */
	private function cnAiContextFor(array $context): array {
		$snapshot = ['app' => ($context['app'] ?? '')];

		if (empty($context['objectType']) === false) {
			$snapshot['objectType'] = $context['objectType'];
		}

		if (empty($context['objectRef']) === false) {
			$snapshot['objectRef'] = $context['objectRef'];
		}

		return $snapshot;
	}//end cnAiContextFor()

	/**
	 * Resolve the effective GuardrailPolicy for an organisation, or the
	 * fully-open shape when no `GuardrailPolicyService` was injected — mirrors
	 * `Engine::resolveGuardrailPolicy()` exactly (same fail-open-on-missing-
	 * service fallback, agent-guardrails design.md Decision 1).
	 *
	 * @param string $organisation The conversation's organisation (may be '').
	 *
	 * @return array<string,mixed> The effective policy.
	 */
	private function resolveGuardrailPolicy(string $organisation): array {
		if ($this->guardrailPolicyService === null) {
			return [
				'inputFilters' => ['piiAction' => 'off', 'promptInjectionAction' => 'off'],
				'outputFilters' => ['piiAction' => 'off'],
				'toolPolicy' => [],
			];
		}

		return $this->guardrailPolicyService->effectivePolicyFor(organisation: $organisation);
	}//end resolveGuardrailPolicy()
}//end class
