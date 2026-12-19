<?php

/**
 * Hermiq SessionSerializer.
 *
 * Turns session and message objects into the JSON the chat reads.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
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
 * @spec openspec/specs/session-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\AnswerProvenanceWriterInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\SessionShareService;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Serialises sessions and their turns for the API.
 *
 * @spec openspec/specs/session-surface/spec.md
 */
final class SessionSerializer {

	/**
	 * Constructor.
	 *
	 * @param ConversationParticipation                $participation   Who takes part in a session.
	 * @param SessionSubject                           $subject         What a session is about.
	 * @param AnswerProvenanceWriterInterface|null     $provenanceWriter Renders how an answer came about.
	 * @param SessionShareServiceInterface|null        $shares          The read-only shares of a session.
	 */
	public function __construct(
		private readonly ConversationParticipation $participation,
		private readonly SessionSubject $subject,
		private readonly ?AnswerProvenanceWriterInterface $provenanceWriter,
		private readonly ?SessionShareServiceInterface $shares,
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
		$role = $this->roleOf(data: $data, userId: $userId);

		return [
			...$this->identityFields(conversation: $conversation, data: $data),
			...$this->contextFields(data: $data, role: $role),
			// Session-entity-links: what this session is about, each link with its label.
			'links' => SessionLinks::linksOf(sessionData: $data),
			...$this->trailFields(
				conversation: $conversation,
				shareCount: $this->shareCount(role: $role, shares: SessionShareService::shares(sessionData: $data))
			),
		];
	}//end serializeConversation()

	/**
	 * Who and what a session is: its ids, title, owner, organisation, agent and origin.
	 *
	 * @param ObjectEntity         $conversation The session.
	 * @param array<string, mixed> $data         Its payload.
	 *
	 * @return array<string, mixed> The identity fields.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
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
	 * Who takes part in a session and what it is about: its participants, the caller's
	 * role, its Talk room, metadata and subject.
	 *
	 * @param array<string, mixed> $data The session payload.
	 * @param string               $role The caller's role, `owner` or `participant`.
	 *
	 * @return array<string, mixed> The context fields.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	private function contextFields(array $data, string $role): array {
		return [
			// Chat-work-together-in-one-session: who else is in it, and whether the
			// caller owns it or was invited, so /chat can group "Shared with me".
			'participants' => $this->participation->roster(conversationData: $data),
			'role' => $role,
			'talkRoomToken' => ($data['talkRoomToken'] ?? null),
			'metadata' => ($data['metadata'] ?? null),
			'subject' => $this->subject->subjectOf(sessionData: $data),
		];
	}//end contextFields()

	/**
	 * The rest of a session after its links: start values, archive date, fork origin,
	 * share count, timestamps and, for a session in a project, the project.
	 *
	 * @param ObjectEntity $conversation The session.
	 * @param int          $shareCount   How many read-only shares the caller sees.
	 *
	 * @return array<string, mixed> The trailing fields.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	private function trailFields(ObjectEntity $conversation, int $shareCount): array {
		$data = $conversation->getObject();
		$fields = [
			// Agents-instruction-variables: the answers to the agent's start fields,
			// shown in the session header.
			'startValues' => (array)($data['startValues'] ?? []),
			'deletedAt' => $this->deletedAtOf(metadata: ($data['metadata'] ?? null)),
			// Chat-fork-and-share-link: the session and answer a fork was made from.
			'forkedFrom' => ($data['forkedFrom'] ?? null),
			// Chat-fork-and-share-link: how many read-only shares the owner made; others see 0.
			'shareCount' => $shareCount,
			'created' => $conversation->getCreated()?->format('c'),
			'updated' => $conversation->getUpdated()?->format('c'),
		];

		// Memory-project-scopes: a session in a project names it; any other keeps its shape.
		if (is_string($data['projectKey'] ?? null) === true && $data['projectKey'] !== '') {
			$fields['projectKey'] = $data['projectKey'];
		}

		return $fields;
	}//end trailFields()

	/**
	 * When a session was archived, read from its metadata; null when it is not archived.
	 *
	 * @param mixed $metadata The session's metadata.
	 *
	 * @return mixed The archive date.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function deletedAtOf(mixed $metadata): mixed {
		if (is_array($metadata) === false) {
			return null;
		}

		return ($metadata['deletedAt'] ?? null);
	}//end deletedAtOf()

	/**
	 * How many read-only shares the owner made; a participant sees 0.
	 *
	 * @param string            $role   The caller's role, `owner` or `participant`.
	 * @param array<int, mixed> $shares The session's shares.
	 *
	 * @return int The share count.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	private function shareCount(string $role, array $shares): int {
		if ($role !== 'owner') {
			return 0;
		}

		return count($shares);
	}//end shareCount()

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
	private function roleOf(array $data, string $userId): string {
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

		return [
			...(new MessageCore())->fields(message: $message),
			// Who asked this turn (null on the agent's own turns), so a shared session shows it.
			'authorId' => ($data['authorId'] ?? null),
			'authorDisplayName' => ($data['authorDisplayName'] ?? null),
			// Where a human turn was typed, `talk` or `hermiq`; null on the agent's own
			// turns and on turns stored before it was recorded (chat-carry-a-conversation-across-channels).
			'channel' => ($data['channel'] ?? null),
			// The files attached to this turn, as references (chat-attachments-and-images).
			'attachments' => ($data['attachments'] ?? []),
			// How the answer came about (chat-how-an-answer-came-about): the stored record
			// and its sentences in the reader's language; null on a turn without one.
			...$this->answerFields(data: $data),
			'created' => $message->getCreated()?->format('c'),
		];
	}//end serializeMessage()

	/**
	 * How a turn's answer came about: provenance, reasoning, translation, cache and scope.
	 *
	 * @param array<string, mixed> $data The message payload.
	 *
	 * @return array<string, mixed> The answer fields.
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-every-answer-records-how-it-came-about-req-atrn-001
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-an-exact-repeat-within-one-organisation-gets-the-stored-answer-req-acache-002
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-each-answer-records-the-scope-it-was-given-req-rscope-004
	 */
	private function answerFields(array $data): array {
		return [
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
	}//end answerFields()

	/**
	 * The sentences saying how an answer came about, or none without a record.
	 *
	 * @param mixed $record The turn's stored provenance record.
	 *
	 * @return list<string> The sentences.
	 *
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-can-read-how-an-answer-came-about-in-plain-language-req-atrn-002
	 */
	private function provenanceAccount(mixed $record): array {
		if ($this->provenanceWriter === null) {
			return [];
		}

		return $this->provenanceWriter->sentences(record: $record);
	}//end provenanceAccount()

	/**
	 * A page of sessions shared with the caller.
	 *
	 * @param array<int, ObjectEntity>                         $sessions The shared sessions.
	 * @param array{userId: string, limit: int, offset: int} $window   The recipient and the page window.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/session-surface/spec.md
	 */
	public function sharedPage(array $sessions, array $window): array {
		$userId = $window['userId'];
		$limit = $window['limit'];
		$offset = $window['offset'];

		return [
			'results' => array_map(
				fn (ObjectEntity $conv): array => $this->serializeSharedConversation(conversation: $conv, userId: $userId),
				array_slice($sessions, $offset, $limit)
			),
			'total' => count($sessions),
			'limit' => $limit,
			'offset' => $offset,
		];
	}//end sharedPage()

	/**
	 * A page of search hits.
	 *
	 * @param array<int, array{session: ObjectEntity, match: mixed}>                              $hits   Every hit.
	 * @param array{userId: string, term: string, limit: int, offset: int, truncated: bool} $window The searcher, the search term and the page window.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/session-surface/spec.md
	 */
	public function searchPage(array $hits, array $window): array {
		$userId = $window['userId'];
		$page = array_slice($hits, $window['offset'], $window['limit']);

		return [
			'results' => array_map(
				fn (array $hit): array => $this->serializeConversation(conversation: $hit['session'], userId: $userId) + ['match' => $hit['match']],
				$page
			),
			'total' => count($hits),
			'limit' => $window['limit'],
			'offset' => $window['offset'],
			'search' => $window['term'],
			'truncated' => $window['truncated'],
		];
	}//end searchPage()

	/**
	 * One page of the caller's sessions, with the scope label when the list is narrowed to one record.
	 *
	 * @param array<int, ObjectEntity>                                                        $matching The sessions that pass the archive filter.
	 * @param array{userId: string, limit: int, offset: int, scope: array{type: string, id: string}} $window   The caller, the page window and the record the list is narrowed to, if any.
	 *
	 * @return JSONResponse The page.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionLinks is a set of pure functions over session data.
	 *
	 * @spec openspec/specs/session-surface/spec.md#requirement-the-session-list-can-be-narrowed-to-one-record
	 */
	public function listPage(array $matching, array $window): JSONResponse {
		$data = $this->conversationPage(sessions: $matching, window: $window);
		$scope = $window['scope'];
		if ($scope['type'] !== '' && $scope['id'] !== '') {
			$data['scope'] = SessionLinks::scopeWithLabel(scope: $scope, sessions: $matching);
		}

		return new JSONResponse(data: $data, statusCode: 200);
	}//end listPage()

	/**
	 * One page of sessions as the caller sees them, with the total and the page window.
	 *
	 * @param array<int, ObjectEntity>                       $sessions The sessions.
	 * @param array{userId: string, limit: int, offset: int} $window   The caller and the page window.
	 *
	 * @return array<string, mixed> The page.
	 *
	 * @spec openspec/specs/session-surface/spec.md#requirement-the-session-list-can-be-narrowed-to-one-record
	 */
	private function conversationPage(array $sessions, array $window): array {
		return [
			'results' => array_map(
				fn (ObjectEntity $conv): array => $this->serializeConversation(conversation: $conv, userId: $window['userId']),
				array_slice($sessions, $window['offset'], $window['limit'])
			),
			'total' => count($sessions),
			'limit' => $window['limit'],
			'offset' => $window['offset'],
		];
	}//end conversationPage()
}//end class
