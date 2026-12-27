<?php

/**
 * Hermiq: The API shape of a conversation, a shared conversation and a turn.
 *
 * Split out of SessionController, which keeps the routes and their order of checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\AnswerProvenanceWriterInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\SessionShareService;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The API shape of a conversation, a shared conversation and a turn.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionSerializer {
	/**
	 * Constructor.
	 *
	 * @param ConversationParticipation $participation Injected.
	 * @param SessionSubject $subject Injected.
	 * @param ?AnswerProvenanceWriterInterface $provenanceWriter Injected.
	 * @param ?SessionShareServiceInterface $shares Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ConversationParticipation $participation,
		private readonly SessionSubject $subject,
		private readonly ?AnswerProvenanceWriterInterface $provenanceWriter = null,
		private readonly ?SessionShareServiceInterface $shares = null,
	) {
	}//end __construct()

	/**
	 * Serialize a conversation object to the OR-compatible response shape.
	 *
	 * @param ObjectEntity $conversation The conversation object.
	 * @param string       $userId       The caller, to tell owner from participant.
	 *
	 * @return array<string, mixed> Serialized conversation.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/session-surface/spec.md#requirement-a-session-may-name-the-record-it-is-about
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionLinks is a set of pure functions over session data; it
	 * holds no state to inject.
	 */
	public function serializeConversation(ObjectEntity $conversation, string $userId = ''): array {
		$data = $conversation->getObject();

		$serialized = $this->identityFields(conversation: $conversation, data: $data)
			+ $this->sessionContextFields(data: $data, userId: $userId)
			+ $this->sessionStateFields(conversation: $conversation, data: $data, userId: $userId);

		// Memory-project-scopes: a session in a project names it; any other keeps its shape.
		if (is_string($data['projectKey'] ?? null) === true && $data['projectKey'] !== '') {
			$serialized['projectKey'] = $data['projectKey'];
		}

		return $serialized;
	}//end serializeConversation()

	/**
	 * Who is in a session, what it is about and where it is linked.
	 *
	 * @param array<string, mixed> $data   The session payload.
	 * @param string               $userId The caller, to tell owner from participant.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/session-surface/spec.md#requirement-a-session-may-name-the-record-it-is-about
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionLinks is a set of pure functions over session data; it
	 * holds no state to inject.
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function sessionContextFields(array $data, string $userId): array {
		return [
			// Chat-work-together-in-one-session: who else is in it, and whether the
			// caller owns it or was invited, so /chat can group "Shared with me".
			'participants' => $this->participation->roster(conversationData: $data),
			'role' => $this->roleOf(data: $data, userId: $userId),
			'talkRoomToken' => ($data['talkRoomToken'] ?? null),
			'metadata' => ($data['metadata'] ?? null),
			'subject' => $this->subject->subjectOf(sessionData: $data),
			// Session-entity-links: what this session is about, each link with its label.
			'links' => SessionLinks::linksOf(sessionData: $data),
		];
	}//end sessionContextFields()

	/**
	 * A session's start values, deletion, fork origin, share count and times.
	 *
	 * @param ObjectEntity         $conversation The conversation object.
	 * @param array<string, mixed> $data         The session payload.
	 * @param string               $userId       The caller, to count the shares only for the owner.
	 *
	 * @return array<string, mixed>
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function sessionStateFields(ObjectEntity $conversation, array $data, string $userId): array {
		return [
			// Agents-instruction-variables: the answers to the agent's start fields,
			// shown in the session header.
			'startValues' => (array)($data['startValues'] ?? []),
			'deletedAt' => $this->deletedAtOf(metadata: ($data['metadata'] ?? null)),
			// Chat-fork-and-share-link: the session and answer a fork was made from.
			'forkedFrom' => ($data['forkedFrom'] ?? null),
			// Chat-fork-and-share-link: how many read-only shares the owner made; others see 0.
			'shareCount' => $this->shareCountFor(data: $data, userId: $userId),
			'created' => $conversation->getCreated()?->format('c'),
			'updated' => $conversation->getUpdated()?->format('c'),
		];
	}//end sessionStateFields()

	/**
	 * Who a session is, who owns it and what started it.
	 *
	 * @param ObjectEntity $conversation The conversation object.
	 * @param array<string, mixed> $data The session payload.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 *
	 * @psalm-suppress UnusedMethod Psalm skips the bodies of this class's public serializers, whose
	 * parameters are OpenRegister's ObjectEntity (absent from analysis), so it sees no call here.
	 */
	private function identityFields(ObjectEntity $conversation, array $data): array {
		return [
		'id' => $conversation->getUuid(),
		'uuid' => $conversation->getUuid(),
		'title' => ($data['title'] ?? null),
		'userId' => ($data['userId'] ?? null),
		'organisation' => $conversation->getOrganisation(),
		'agentId' => ($data['agentId'] ?? null),
		// What started this session: `human`, `cron`, `event` or `flow`. The
		// session list splits on it, so a session that omits the property must
		// still land in a group rather than vanishing from both — every session
		// predating the property was started by a person, which is what the
		// `human` fallback records.
		'triggerOrigin' => ($data['triggerOrigin'] ?? 'human'),
		];
	}//end identityFields()

	/**
	 * How many read-only shares the owner made; anyone else sees 0.
	 *
	 * @param array<string, mixed> $data The session payload.
	 * @param string $userId The caller ('' when unknown).
	 *
	 * @return int
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionShareService::shares is a pure read of session data.
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function shareCountFor(array $data, string $userId): int {
		if ($this->roleOf(data: $data, userId: $userId) !== 'owner') {
			return 0;
		}

		return count(SessionShareService::shares(sessionData: $data));
	}//end shareCountFor()

	/**
	 * When a session was moved to the bin, or null.
	 *
	 * @param mixed $metadata The session's metadata.
	 *
	 * @return mixed
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function deletedAtOf(mixed $metadata): mixed {
		if (is_array($metadata) === false) {
			return null;
		}

		return ($metadata['deletedAt'] ?? null);
	}//end deletedAtOf()

	/**
	 * Whether the caller owns a session or was invited into it.
	 *
	 * @param array<string, mixed> $data The session payload.
	 * @param string $userId The caller ('' when unknown).
	 *
	 * @return string `owner` or `participant`.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	public function roleOf(array $data, string $userId): string {
		if ($userId !== '' && ($data['userId'] ?? null) !== $userId) {
			return 'participant';
		}

		return 'owner';
	}//end roleOf()

	/**
	 * Serialize a message object to the OR-compatible response shape.
	 *
	 * @param ObjectEntity $message The message object.
	 *
	 * @return array<string, mixed> Serialized message.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-person-can-attach-a-file-they-already-have-in-files-req-catt-002
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-every-answer-records-how-it-came-about-req-atrn-001
	 * @spec openspec/specs/speech-services/spec.md#scenario-a-reviewer-can-see-what-was-used
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-an-exact-repeat-within-one-organisation-gets-the-stored-answer-req-acache-002
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-each-answer-records-the-scope-it-was-given-req-rscope-004
	 */
	public function serializeMessage(ObjectEntity $message): array {
		$data = $message->getObject();

		return array_merge(
			$this->messageIdentity(message: $message, data: $data),
			$this->messageAuthorship(data: $data),
			$this->messageAnswerRecord(data: $data),
			['created' => $message->getCreated()?->format('c')]
		);
	}//end serializeMessage()

	/**
	 * The id, session, role and content of a message.
	 *
	 * @param ObjectEntity         $message The message object.
	 * @param array<string, mixed> $data    The message's stored fields.
	 *
	 * @return array<string, mixed>
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function messageIdentity(ObjectEntity $message, array $data): array {
		return [
			'id' => $message->getUuid(),
			'uuid' => $message->getUuid(),
			// 🔴 THE STORED FIELD IS `sessionId`; THE RESPONSE KEY STAYS `conversationId`
			// FOR NOW. session-api-rename moves the backend and explicitly does NOT move
			// the frontend, which is the next spec — so reading the new field while still
			// emitting the old key is what keeps the Chat page working unchanged through
			// this deploy. `sessionId` is emitted alongside it so the frontend has
			// something to move ONTO, and `conversationId` is dropped there.
			// Falling back to the old field keeps a turn written before the migration
			// readable.
			'sessionId' => ($data['sessionId'] ?? $data['conversationId'] ?? null),
			'conversationId' => ($data['sessionId'] ?? $data['conversationId'] ?? null),
			'role' => ($data['role'] ?? null),
			'content' => ($data['content'] ?? null),
			'sources' => ($data['sources'] ?? []),
		];
	}//end messageIdentity()

	/**
	 * Who asked a message, where it was typed and what was attached.
	 *
	 * @param array<string, mixed> $data The message's stored fields.
	 *
	 * @return array<string, mixed>
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function messageAuthorship(array $data): array {
		return [
			// Who asked this turn (null on the agent's own turns), so a shared session shows it.
			'authorId' => ($data['authorId'] ?? null),
			'authorDisplayName' => ($data['authorDisplayName'] ?? null),
			// Where a human turn was typed, `talk` or `hermiq`; null on the agent's own
			// turns and on turns stored before it was recorded (chat-carry-a-conversation-across-channels).
			'channel' => ($data['channel'] ?? null),
			// The files attached to this turn, as references (chat-attachments-and-images).
			'attachments' => ($data['attachments'] ?? []),
		];
	}//end messageAuthorship()

	/**
	 * How an answer came about: provenance, reasoning, translation, cache and scope.
	 *
	 * @param array<string, mixed> $data The message's stored fields.
	 *
	 * @return array<string, mixed>
	 *
	 * @psalm-suppress UnusedMethod See identityFields(): the caller is not analysed.
	 */
	private function messageAnswerRecord(array $data): array {
		return [
			// How the answer came about (chat-how-an-answer-came-about): the stored record
			// and its sentences in the reader's language; null on a turn without one.
			'provenance' => ($data['provenance'] ?? null),
			'provenanceAccount' => $this->provenanceAccount(record: ($data['provenance'] ?? null)),
			// The model's reasoning as stored (filtered and redacted), or null, and whether
			// the organisation's filter withheld it (chat-how-an-answer-came-about D3).
			'reasoning' => ($data['reasoning'] ?? null),
			'reasoningWithheld' => (($data['reasoningWithheld'] ?? false) === true),
			// The record of a translated recording (chat-translate-a-recording), null otherwise.
			'translation' => ($data['translation'] ?? null),
			// Models-prompt-and-answer-cache: an answer the cache served says so, so the
			// chat can show "Answered from cache" with "Ask the model again".
			'fromCache' => ((string)(((array)($data['answerCache'] ?? []))['entryId'] ?? '') !== ''),
			// The scope the answer was given (memory-retrieval-scope D5); null on a turn without one.
			'retrievalScope' => ($data['retrievalScope'] ?? null),
		];
	}//end messageAnswerRecord()

	/**
	 * The sentences saying how an answer came about, or none without a record.
	 *
	 * @param mixed $record The turn's stored provenance record.
	 *
	 * @return list<string> The sentences.
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-can-read-how-an-answer-came-about-in-plain-language-req-atrn-002
	 */
	public function provenanceAccount(mixed $record): array {
		if ($this->provenanceWriter === null) {
			return [];
		}

		return $this->provenanceWriter->sentences(record: $record);
	}//end provenanceAccount()

	/**
	 * A session as its share recipient sees it: the thread's header with the
	 * share that admits them, and nothing about who else it is shared with
	 * or who takes part.
	 *
	 * @param ObjectEntity $conversation The session.
	 * @param string       $userId       The recipient.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function serializeSharedConversation(ObjectEntity $conversation, string $userId): array {
		$response = $this->serializeConversation(conversation: $conversation, userId: $userId);
		$response['role'] = 'recipient';
		$response['participants'] = [];
		$response['shareCount'] = 0;
		$response['share'] = $this->shares?->shareFor(sessionData: $conversation->getObject(), uid: $userId);

		return $response;
	}//end serializeSharedConversation()
}//end class
