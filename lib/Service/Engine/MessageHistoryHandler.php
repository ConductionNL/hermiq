<?php

/**
 * Hermiq Chat Message History Handler.
 *
 * Handler for message storage and conversation history building. Ported from
 * `OCA\OpenRegister\Mcp\Service\Chat\MessageHistoryHandler`, re-pointed at the
 * `Message` OR object (agent-engine-schemas) via `ObjectService` instead of
 * OR's `MessageMapper`/`ConversationMapper` QBMapper entities.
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

use LLPhant\Chat\Message as LLPhantMessage;
use OCA\Hermiq\Kernel\Contracts\MessageHistoryHandlerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;

/**
 * Handles message storage and conversation history building against the
 * hermiq-register `Message` object.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 */
class MessageHistoryHandler implements MessageHistoryHandlerInterface {
	use SanitizesForSaveTrait;

	/**
	 * OpenRegister register slug that holds Hermiq agent-engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for chat message objects.
	 *
	 * @var string
	 */
	private const MESSAGE_SCHEMA = 'agentsessionturn';

	/**
	 * Where a human turn can be typed (SessionTurn.channel).
	 *
	 * @var list<string>
	 */
	public const TURN_CHANNELS = ['talk', 'hermiq'];

	/**
	 * Number of recent messages to keep in context.
	 *
	 * @var int
	 */
	private const RECENT_MESSAGES_COUNT = 10;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Build message history array for the LLM.
	 *
	 * Converts the most recent Message objects for the conversation into
	 * LLPhant `Message` instances, oldest-first. A caller that has just stored the
	 * turn it is about to answer uses buildTurnHistory() instead, so that turn is
	 * not sent twice.
	 *
	 * @param string $conversationId Conversation UUID.
	 *
	 * @return array<int, LLPhantMessage> Array of LLPhant Message objects.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 */
	public function buildMessageHistory(string $conversationId): array {
		$messages = $this->recentMessages(conversationId: $conversationId);

		return $this->toLlmHistory(messages: $messages, isMultiSpeaker: $this->hasMultipleHumanAuthors(messages: $messages));
	}//end buildMessageHistory()

	/**
	 * The history before a stored turn, and the text that turn is sent as.
	 *
	 * The engine stores the person's turn before it builds the history, so the
	 * stored history already ends with it. `ResponseGenerationHandler::generateResponse()`
	 * is the single place the current turn joins the messages (with its attachments),
	 * so the history returned here leaves it out, and the model reads it once.
	 *
	 * `turnText` is what the response handler sends as the current turn: the given
	 * text, labelled with the turn's author when the session has several speakers,
	 * exactly as the history would have labelled it. Whether a session has several
	 * speakers is decided over the same recent turns as before, current turn included.
	 *
	 * @param string $conversationId Conversation UUID.
	 * @param ObjectEntity $currentTurn The stored turn being answered.
	 * @param string $turnText The text of that turn as stored (after any redaction).
	 *
	 * @return array{history: array<int, LLPhantMessage>, turnText: string}
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	public function buildTurnHistory(string $conversationId, ObjectEntity $currentTurn, string $turnText): array {
		$messages = $this->recentMessages(conversationId: $conversationId);
		$isMultiSpeaker = $this->hasMultipleHumanAuthors(messages: array_merge($messages, [$currentTurn]));

		$currentId = $currentTurn->getUuid();
		$earlier = array_values(
			array_filter(
				$messages,
				static fn (ObjectEntity $message): bool => $currentId === null || $message->getUuid() !== $currentId
			)
		);

		if ($isMultiSpeaker === true) {
			$turnText = $this->labelWithAuthor(content: $turnText, data: $currentTurn->getObject());
		}

		return [
			'history' => $this->toLlmHistory(messages: $earlier, isMultiSpeaker: $isMultiSpeaker),
			'turnText' => $turnText,
		];
	}//end buildTurnHistory()

	/**
	 * The session's most recent turns, oldest-first.
	 *
	 * @param string $conversationId Conversation UUID.
	 *
	 * @return list<ObjectEntity>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	private function recentMessages(string $conversationId): array {
		// _rbac false: a SessionTurn is readable by its owner only (hermiq#976), and in
		// a shared session the other participants' turns are owned by them, while the
		// model needs the whole thread. Engine::processMessage() runs the
		// owner-or-participant check on the session before it asks for this history.
		$recent = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::MESSAGE_SCHEMA)
			->findAll(
				config: [
					'filters' => ['sessionId' => $conversationId],
					// `_created` is the object's creation metadata; a plain `created` is
					// not a SessionTurn property, and OpenRegister ignores a sort on it.
					'sort' => ['_created' => 'DESC'],
					'limit' => self::RECENT_MESSAGES_COUNT,
				],
				_rbac: false
			);

		// The findAll() fetch is most-recent-first; the LLM needs chronological order.
		$messages = array_values(array_reverse(array_filter($recent, static fn ($object): bool => $object instanceof ObjectEntity)));

		$this->logger->debug(
			message: '[MessageHistoryHandler] Building message history',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'conversationId' => $conversationId,
				'messageCount' => count($messages),
			]
		);

		return $messages;
	}//end recentMessages()

	/**
	 * Stored turns as LLPhant messages, speaker-labelled in a shared session.
	 *
	 * A conversation is "shared" when its human turns come from more than one
	 * author. Only then is speaker labelling added; a single-speaker session keeps
	 * byte-identical prompts to before talk-shared-sessions.
	 *
	 * @param list<ObjectEntity> $messages Stored turns, oldest-first.
	 * @param bool $isMultiSpeaker Whether to label human turns with their author.
	 *
	 * @return array<int, LLPhantMessage> Array of LLPhant Message objects.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) LLPhant's Message role factories
	 * (Message::user()/assistant()/system()) are the library's public API;
	 * there is no injectable seam.
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Labelling is decided once over the
	 * whole recent window, so it is handed in rather than recomputed per subset.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	private function toLlmHistory(array $messages, bool $isMultiSpeaker): array {
		$history = [];
		foreach ($messages as $message) {
			$llmMessage = $this->toLlmMessage(data: $message->getObject(), isMultiSpeaker: $isMultiSpeaker);
			if ($llmMessage !== null) {
				$history[] = $llmMessage;
			}
		}

		$this->logHistoryBuilt(historyCount: count($history));

		return $history;
	}//end toLlmHistory()

	/**
	 * One stored turn as an LLPhant message; a turn without a role or content, or
	 * with an unknown role, is skipped.
	 *
	 * @param array<string, mixed> $data The stored turn.
	 * @param bool $isMultiSpeaker Whether to label human turns with their author.
	 *
	 * @return LLPhantMessage|null The message, or null when the turn is skipped.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) LLPhant's Message role factories
	 * (Message::user()/assistant()/system()) are the library's public API;
	 * there is no injectable seam.
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Labelling is decided once over the
	 * whole recent window, so it is handed in rather than recomputed per turn.
	 */
	private function toLlmMessage(array $data, bool $isMultiSpeaker): ?LLPhantMessage {
		$role = $this->usableRole(data: $data);
		if ($role === null) {
			return null;
		}

		return match ($role) {
			'user' => LLPhantMessage::user($this->userTurnContent(data: $data, isMultiSpeaker: $isMultiSpeaker)),
			'assistant' => LLPhantMessage::assistant($data['content']),
			'system' => LLPhantMessage::system($data['content']),
		};

	}//end toLlmMessage()

	/**
	 * The role of a stored turn that has a role and content and a role the model
	 * knows; a turn that does not is logged.
	 *
	 * @param array<string, mixed> $data The stored turn.
	 *
	 * @return 'user'|'assistant'|'system'|null The role, or null when the turn is skipped.
	 */
	private function usableRole(array $data): ?string {
		$role = $data['role'] ?? null;
		$content = $data['content'] ?? null;
		if (empty($role) === true || empty($content) === true) {
			$this->logMissingRoleOrContent(role: $role, content: $content);
			return null;
		}

		if (in_array($role, ['user', 'assistant', 'system'], true) === false) {
			$this->logUnknownRole(role: $role);
			return null;
		}

		return $role;

	}//end usableRole()

	/**
	 * The text of a human turn: labelled with its author in a shared session, then
	 * followed by its attachment lines.
	 *
	 * @param array<string, mixed> $data The stored turn.
	 * @param bool $isMultiSpeaker Whether to label human turns with their author.
	 *
	 * @return string The turn's text.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Labelling is decided once over the
	 * whole recent window, so it is handed in rather than recomputed per turn.
	 */
	private function userTurnContent(array $data, bool $isMultiSpeaker): string {
		$content = $data['content'];
		if ($isMultiSpeaker === true) {
			$content = $this->labelWithAuthor(content: $content, data: $data);
		}

		return $this->withAttachmentLines(content: (string)$content, data: $data);

	}//end userTurnContent()

	/**
	 * Log a stored turn skipped for a missing role or content.
	 *
	 * @param mixed $role The turn's role.
	 * @param mixed $content The turn's content.
	 *
	 * @return void
	 */
	private function logMissingRoleOrContent(mixed $role, mixed $content): void {
		$this->logger->warning(
			message: '[MessageHistoryHandler] Skipping message with missing role or content',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'hasRole' => empty($role) === false,
				'hasContent' => empty($content) === false,
			]
		);

	}//end logMissingRoleOrContent()

	/**
	 * Log a stored turn skipped for a role the model does not know.
	 *
	 * @param mixed $role The turn's role.
	 *
	 * @return void
	 */
	private function logUnknownRole(mixed $role): void {
		$this->logger->warning(
			message: '[MessageHistoryHandler] Unknown message role',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'role' => $role,
			]
		);

	}//end logUnknownRole()

	/**
	 * Log the size of a built history.
	 *
	 * @param int $historyCount The number of messages in the history.
	 *
	 * @return void
	 */
	private function logHistoryBuilt(int $historyCount): void {
		$this->logger->info(
			message: '[MessageHistoryHandler] Message history built',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'historyCount' => $historyCount,
			]
		);

	}//end logHistoryBuilt()

	/**
	 * Attach authorship to a message payload, for human turns only.
	 *
	 * Authorship is a property of HUMAN turns. The schema cannot bind these
	 * fields to `role` — the OpenRegister importer rejects conditional blocks —
	 * so the constraint is upheld here, at the single writer.
	 *
	 * @param array $payload The message payload being built, with its role.
	 * @param array{authorId: ?string, authorDisplayName: ?string} $author The human author's uid and
	 *                                                                    display name at send time, if any.
	 *
	 * @return array The payload, with authorship attached where applicable.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 */
	private function withAuthorship(array $payload, array $author): array {
		if ($payload['role'] !== 'user') {
			return $payload;
		}

		if ($author['authorId'] !== null && $author['authorId'] !== '') {
			$payload['authorId'] = $author['authorId'];
		}

		if ($author['authorDisplayName'] !== null && $author['authorDisplayName'] !== '') {
			$payload['authorDisplayName'] = $author['authorDisplayName'];
		}

		return $payload;
	}//end withAuthorship()

	/**
	 * Whether the given messages carry human turns from more than one author.
	 *
	 * Used to decide if speaker labelling is warranted: in the overwhelmingly
	 * common single-speaker session it is not, and the prompt stays exactly as
	 * it was before talk-shared-sessions.
	 *
	 * @param ObjectEntity[] $messages The conversation's recent messages.
	 *
	 * @return bool True when two or more distinct human authors are present.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-the-model-can-tell-speakers-apart
	 */
	private function hasMultipleHumanAuthors(array $messages): bool {
		$authors = [];
		foreach ($messages as $message) {
			$authorId = $this->humanAuthorOf(data: $message->getObject());
			if ($authorId !== null && in_array($authorId, $authors, true) === false) {
				$authors[] = $authorId;
				if (count($authors) > 1) {
					return true;
				}
			}
		}

		return false;
	}//end hasMultipleHumanAuthors()

	/**
	 * The author uid of a human turn.
	 *
	 * @param array<string, mixed> $data The stored turn.
	 *
	 * @return string|null The author uid, or null for another role or no author.
	 */
	private function humanAuthorOf(array $data): ?string {
		if (($data['role'] ?? null) !== 'user') {
			return null;
		}

		$authorId = ($data['authorId'] ?? null);
		if (is_string($authorId) === true && $authorId !== '') {
			return $authorId;
		}

		return null;

	}//end humanAuthorOf()

	/**
	 * Prefix a human turn with its author so the model can attribute it.
	 *
	 * Uses the display name CAPTURED AT SEND TIME, never re-resolved, so a
	 * transcript reads as it did then (ADR-004). Falls back to the uid when no
	 * display name was captured, and leaves the content untouched when neither
	 * is present.
	 *
	 * @param string $content The message content.
	 * @param array $data The message object payload.
	 *
	 * @return string The content, attributed where possible.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-the-model-can-tell-speakers-apart
	 */
	private function labelWithAuthor(string $content, array $data): string {
		$label = ($data['authorDisplayName'] ?? null);
		if (is_string($label) === false || $label === '') {
			$label = ($data['authorId'] ?? null);
		}

		if (is_string($label) === false || $label === '') {
			return $content;
		}

		return $label . ': ' . $content;
	}//end labelWithAuthor()

	/**
	 * Name a turn's attachments in one line each, so a later turn knows what was
	 * attached without the file being sent again; the agent can read it again by
	 * its id with hermiq.readFile (chat-attachments-and-images, D3).
	 *
	 * @param string               $content The turn's text.
	 * @param array<string, mixed> $data    The stored turn.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-an-attachment-is-read-as-the-person-who-sent-it-req-catt-003
	 */
	private function withAttachmentLines(string $content, array $data): string {
		$lines = $this->attachmentLines(attachments: ($data['attachments'] ?? []));
		if ($lines === []) {
			return $content;
		}

		return $content . "\n\n" . implode("\n", $lines);
	}//end withAttachmentLines()

	/**
	 * One `Attached earlier:` line per stored attachment that has a file id.
	 *
	 * @param mixed $attachments The stored turn's `attachments` value.
	 *
	 * @return array<int, string> The lines.
	 */
	private function attachmentLines(mixed $attachments): array {
		if (is_array($attachments) === false) {
			return [];
		}

		$lines = [];
		foreach ($attachments as $attachment) {
			if (is_array($attachment) === true && isset($attachment['fileId']) === true) {
				$lines[] = sprintf('Attached earlier: %s, file %s', (string)($attachment['name'] ?? ''), (string)$attachment['fileId']);
			}
		}

		return $lines;

	}//end attachmentLines()

	/**
	 * Store a message as a `Message` OR object.
	 *
	 * @param string $conversationId Conversation UUID.
	 * @param string $role Message role (system|user|assistant|tool).
	 * @param string $content Message content.
	 * @param string|null $authorId Uid of the human who produced this turn — `role=user` only.
	 * @param string|null $authorDisplayName That human's display name AT SEND TIME (talk-shared-sessions).
	 * @param string|null $channel Where a human turn was typed: `talk` or `hermiq`; stored on
	 *                             role=user turns only, anything else is left unset.
	 * @param string|null $reasoning The model's reasoning, already filtered and redacted;
	 *                               null or '' stores none (chat-how-an-answer-came-about D3).
	 * @param bool $reasoningWithheld True when the output filter blocked the reasoning.
	 * @param array<string, mixed> $extras The optional parts, all keyed and all nullable: `sources`
	 *        (RAG sources), `context` (AI Chat Companion snapshot), `attachments` (the turn's
	 *        attachments as references: fileId, name, mimeType, size, origin; resolved as the
	 *        speaker, never bytes or text), `provenance` (how an assistant answer came about:
	 *        model, sources and step outcomes, never content; chat-how-an-answer-came-about),
	 *        `retrievalScope` (the scope an answer was given; memory-retrieval-scope),
	 *        `translation` (the languages and engines of a translated recording;
	 *        chat-translate-a-recording) and `answerCache` (`{layer, entryId}` of the cache
	 *        entry that served the answer; models-prompt-and-answer-cache).
	 *
	 * @return ObjectEntity The persisted Message object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-2
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-each-human-turn-records-its-author
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-an-attachment-is-read-as-the-person-who-sent-it-req-catt-003
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-every-answer-records-how-it-came-about-req-atrn-001
	 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-each-turn-records-where-it-was-typed-req-schan-004
	 * @spec openspec/specs/speech-services/spec.md#requirement-the-languages-and-engines-used-are-recorded-req-strn-002
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) reasoningWithheld is a stored fact of the turn, written as
	 * data, not a behaviour switch.
	 */
	public function storeMessage(
		string $conversationId,
		string $role,
		string $content,
		?string $authorId = null,
		?string $authorDisplayName = null,
		?string $channel = null,
		?string $reasoning = null,
		bool $reasoningWithheld = false,
		array $extras = [],
	): ObjectEntity {
		$payload = $this->messagePayload(
			message: ['sessionId' => $conversationId, 'role' => $role, 'content' => $content],
			extras: $this->turnExtras(extras: $extras)
		);

		// Chat-how-an-answer-came-about D3: the reasoning arrives filtered and redacted.
		if ($reasoning !== null && $reasoning !== '') {
			$payload['reasoning'] = $reasoning;
		}

		if ($reasoningWithheld === true) {
			$payload['reasoningWithheld'] = true;
		}

		$payload = $this->withAuthorship(
			payload: $payload,
			author: ['authorId' => $authorId, 'authorDisplayName' => $authorDisplayName]
		);

		if ($role === 'user' && in_array($channel, self::TURN_CHANNELS, true) === true) {
			$payload['channel'] = $channel;
		}

		return $this->saveMessage(payload: $payload);
	}//end storeMessage()

	/**
	 * The optional turn parts with every absent one defaulted, so the payload builder reads them all.
	 *
	 * @param array<string, mixed> $extras The parts the caller gave.
	 *
	 * @return array<string, mixed> The parts, defaulted.
	 */
	private function turnExtras(array $extras): array {
		return array_merge(
			[
				'sources'        => null,
				'context'        => null,
				'attachments'    => [],
				'provenance'     => null,
				'retrievalScope' => null,
				'translation'    => null,
				'answerCache'    => null,
			],
			$extras
		);

	}//end turnExtras()

	/**
	 * The Message payload: the session, role and content, plus each optional
	 * part that carries something. Empty sources or context are left out,
	 * attachments are re-indexed, provenance and the retrieval scope are kept
	 * whenever they are given, a translation record when it is not empty, and the answer-cache entry
	 * that served an answer is kept as `{layer, entryId}`.
	 *
	 * @param array{sessionId: string, role: string, content: string} $message The session id, role and content.
	 * @param array<string, mixed> $extras The optional parts: sources, context, attachments (array),
	 *                                     provenance, retrievalScope, translation and answerCache, each nullable.
	 *
	 * @return array<string, mixed> The payload.
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) carried in with this batch's feature work; splitting it
	 * is follow-up work, not part of this merge.
	 * @SuppressWarnings(PHPMD.NPathComplexity) carried in with this batch's feature work; splitting it is
	 * follow-up work, not part of this merge.
	 */
	private function messagePayload(array $message, array $extras): array {
		$payload = $message;

		if ($extras['sources'] !== null && empty($extras['sources']) === false) {
			$payload['sources'] = $extras['sources'];
		}

		if ($extras['context'] !== null && empty($extras['context']) === false) {
			$payload['context'] = $extras['context'];
		}

		if ($extras['attachments'] !== []) {
			$payload['attachments'] = array_values($extras['attachments']);
		}

		if ($extras['provenance'] !== null) {
			$payload['provenance'] = $extras['provenance'];
		}

		$answerCache = ($extras['answerCache'] ?? null);
		if ($answerCache !== null && (string)($answerCache['entryId'] ?? '') !== '') {
			$payload['answerCache'] = [
				'layer' => (string)($answerCache['layer'] ?? ''),
				'entryId' => (string)$answerCache['entryId'],
			];
		}

		// Memory-retrieval-scope D5: the scope the answer was given.
		if (($extras['retrievalScope'] ?? null) !== null) {
			$payload['retrievalScope'] = $extras['retrievalScope'];
		}

		// Chat-translate-a-recording: the languages and engines a translated recording used.
		if ($extras['translation'] !== null && $extras['translation'] !== []) {
			$payload['translation'] = $extras['translation'];
		}

		return $payload;
	}//end messagePayload()

	/**
	 * Persist a Message payload and log what was stored.
	 *
	 * @param array<string, mixed> $payload The payload, with its sessionId and role.
	 *
	 * @return ObjectEntity The persisted Message object.
	 */
	private function saveMessage(array $payload): ObjectEntity {
		// `_rbac: false`: SessionTurn grants an owner-only `read` and lists no
		// `create`, on purpose (hermiq#319): a create grant would let anyone POST a
		// turn into somebody else's sessionId through the object API, and a thread
		// is read by sessionId. So the default save refuses every non-admin
		// (hermiq#1086), and every caller of this method reaches it only after its
		// own session guard (the chat controllers' ownership and participation
		// checks). OpenRegister still stamps `_owner` from the user session.
		$stored = $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $payload),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::MESSAGE_SCHEMA)),
			_rbac: false
		);

		$this->logger->debug(
			message: '[MessageHistoryHandler] Message stored',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'messageId' => $stored->getUuid(),
				'conversationId' => $payload['sessionId'],
				'role' => $payload['role'],
				'hasSources' => isset($payload['sources']),
			]
		);

		return $stored;
	}//end saveMessage()
}//end class
