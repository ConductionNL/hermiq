<?php

/**
 * Hermiq SessionRecords.
 *
 * Archive markers, related-object deletion and message counts of agent sessions.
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

use Exception;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\Hermiq\Service\SessionSearchService;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Storage-side helpers of the session controller.
 *
 * @spec openspec/specs/session-surface/spec.md
 */
final class SessionRecords {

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
	 * Schema slug for message objects.
	 *
	 * @var string
	 */
	private const MESSAGE_SCHEMA = 'agentsessionturn';

	/**
	 * Schema slug for feedback objects.
	 *
	 * @var string
	 */
	private const FEEDBACK_SCHEMA = 'feedback';

	/**
	 * Upper bound on the related-object fetch when a session is deleted.
	 *
	 * @var int
	 */
	private const MAX_CONVERSATION_SCAN = 1000;

	/**
	 * Lazy session search.
	 *
	 * @var SessionSearchService|null
	 */
	private ?SessionSearchService $sessionSearch = null;

	/**
	 * Constructor.
	 *
	 * @param ObjectService                     $objectService OpenRegister object read/write.
	 * @param ConversationParticipation         $participation Who takes part in a session.
	 * @param SessionShareServiceInterface|null $shares        The read-only shares of a session.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ConversationParticipation $participation,
		private readonly ?SessionShareServiceInterface $shares,
	) {
	}//end __construct()

	/**
	 * Whether a conversation carries the payload-level archive marker.
	 *
	 * @param ObjectEntity $conversation The conversation object.
	 *
	 * @return bool True when archived.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function isArchived(ObjectEntity $conversation): bool {
		$metadata = ($conversation->getObject()['metadata'] ?? null);
		if (is_array($metadata) === false) {
			return false;
		}

		return empty($metadata['deletedAt']) === false;
	}//end isArchived()

	/**
	 * Write the payload-level archive marker onto a conversation.
	 *
	 * @param ObjectEntity $conversation The conversation to archive.
	 * @param string $deletedBy The archiving user id.
	 *
	 * @return void
	 *
	 * @throws Exception If the archive marker could not be persisted
	 *                   (`ObjectService::saveObject()` documents
	 *                   `@throws Exception If there is an error during save`).
	 *                   Propagation is deliberate: the sole caller, `destroy()`,
	 *                   invokes this INSIDE its own `try { … } catch (Exception
	 *                   $e)` and translates the failure into a logged error
	 *                   envelope. Catching it here would instead report
	 *                   "Conversation archived successfully" for a conversation
	 *                   that still carries no marker — and, because `destroy()`
	 *                   permanently deletes an already-archived conversation on
	 *                   the next call, a silently-missing marker also means the
	 *                   second delete never escalates.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function setArchiveMarker(ObjectEntity $conversation, string $deletedBy): void {
		$data = $conversation->getObject();
		$metadata = $this->metadataOf(data: $data);

		$metadata['deletedAt'] = gmdate('c');
		$metadata['deletedBy'] = $deletedBy;
		$data['metadata'] = $metadata;

		$this->saveConversation(data: $data, uuid: (string)$conversation->getUuid());
	}//end setArchiveMarker()

	/**
	 * The metadata block of a conversation's data, or an empty array when it is missing
	 * or not an array.
	 *
	 * @param array<string, mixed> $data The conversation's data.
	 *
	 * @return array<string, mixed> The metadata.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function metadataOf(array $data): array {
		$metadata = ($data['metadata'] ?? []);
		if (is_array($metadata) === false) {
			return [];
		}

		return $metadata;
	}//end metadataOf()

	/**
	 * Save a conversation's data under its uuid.
	 *
	 * @param array<string, mixed> $data The conversation's data.
	 * @param string               $uuid Its uuid.
	 *
	 * @return ObjectEntity The saved conversation.
	 *
	 * @throws Exception If the conversation could not be saved; the callers translate it.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function saveConversation(array $data, string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: $uuid
			)
		);
	}//end saveConversation()

	/**
	 * Clear a conversation's archive marker and save it.
	 *
	 * @param ObjectEntity $conversation The archived conversation.
	 * @param string       $uuid         Its uuid.
	 *
	 * @return ObjectEntity The saved conversation.
	 *
	 * @throws Exception If the conversation could not be saved; the callers translate it.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function clearArchiveMarker(ObjectEntity $conversation, string $uuid): ObjectEntity {
		$data = $conversation->getObject();
		$metadata = $this->metadataOf(data: $data);

		unset($metadata['deletedAt'], $metadata['deletedBy']);
		$data['metadata'] = $metadata;
		if ($metadata === []) {
			$data['metadata'] = null;
		}

		return $this->saveConversation(data: $data, uuid: $uuid);
	}//end clearArchiveMarker()

	/**
	 * Delete every object of a schema bound to a conversation (bounded scan).
	 *
	 * @param string $schema Schema slug (message or feedback).
	 * @param string $conversationId Conversation UUID.
	 *
	 * @return void
	 *
	 * @throws Exception If a related object could not be deleted
	 *                   (`ObjectService::deleteObject()` documents
	 *                   `@throws \Exception If user does not have delete
	 *                   permission`, plus `DoesNotExistException`).
	 *                   Propagation is deliberate: both callers, `destroy()` and
	 *                   `destroyPermanent()`, invoke this INSIDE their own
	 *                   `try { … } catch (Exception $e)` and translate the
	 *                   failure into a logged error envelope. Catching it here
	 *                   would report a permanent delete as complete while
	 *                   messages or feedback survive it — the conversation row
	 *                   is deleted on the very next line, so those rows would be
	 *                   orphaned with no remaining handle to reach them.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function deleteRelatedObjects(string $schema, string $conversationId): void {
		// 🔴 THE TWO SCHEMAS NAME THE PARENT DIFFERENTLY, and this method serves both.
		// A turn points at its session through `sessionId`; Feedback still carries
		// `conversationId`, because feedback objects are not part of the session rename.
		// Filtering both on one key silently matches nothing for one of them, which here
		// would mean deleting a session and leaving its turns behind as orphans with no
		// remaining handle to reach them.
		$parentKey = 'sessionId';
		if ($schema === self::FEEDBACK_SCHEMA) {
			$parentKey = 'conversationId';
		}

		$this->deleteAll(
			schema: $schema,
			objects: $this->findBounded(schema: $schema, config: ['filters' => [$parentKey => $conversationId]])
		);
	}//end deleteRelatedObjects()

	/**
	 * Delete every object entity in a list from one schema; anything else in the list is skipped.
	 *
	 * @param string            $schema  Schema slug.
	 * @param array<int, mixed> $objects The objects.
	 *
	 * @return void
	 *
	 * @throws Exception If an object could not be deleted; see deleteRelatedObjects().
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function deleteAll(string $schema, array $objects): void {
		foreach ($objects as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			$this->objectService->deleteObject(
				new ObjectDeletion(
					uuid: (string)$object->getUuid(),
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $schema)
				)
			);
		}
	}//end deleteAll()

	/**
	 * Find the objects of one schema in the Hermiq register, at most
	 * MAX_CONVERSATION_SCAN of them.
	 *
	 * @param string               $schema Schema slug.
	 * @param array<string, mixed> $config The findAll config (filters, sort); the limit is added here.
	 *
	 * @return array<int, mixed> The objects found.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function findBounded(string $schema, array $config): array {
		$config['limit'] = self::MAX_CONVERSATION_SCAN;

		return $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema($schema)
			->findAll(config: $config);
	}//end findBounded()

	/**
	 * Count the messages in a conversation via the paginated search total.
	 *
	 * @param string $conversationId Conversation UUID.
	 *
	 * @return int Message count.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function countMessages(string $conversationId): int {
		$paginated = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::MESSAGE_SCHEMA)
			->searchObjectsPaginated(
				query: [
					'sessionId' => $conversationId,
					'_limit' => 1,
				],
				_rbac: false
			);

		return (int)($paginated['total'] ?? 0);
	}//end countMessages()
	/**
	 * Every session the user may read: the ones they own, then the ones they are listed
	 * in, de-duplicated, newest first. The participants filter is a JSON-array contains
	 * match in OpenRegister; the permission is re-checked here, so a wider match can
	 * never list a session the user may not read.
	 *
	 * @param string $userId The caller.
	 *
	 * @return ObjectEntity[] The sessions.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	public function listReadableSessions(string $userId): array {
		$sessions = [];
		foreach (['userId', 'participants'] as $field) {
			$found = $this->findBounded(
				schema: self::CONVERSATION_SCHEMA,
				config: ['filters' => [$field => $userId], 'sort' => ['_updated' => 'DESC']]
			);
			$sessions += $this->readableOf(found: $found, userId: $userId);
		}

		return (new SessionOrder())->newestFirst(sessions: $sessions);
	}//end listReadableSessions()

	/**
	 * The sessions in a list the user may take a turn in, keyed by uuid.
	 *
	 * @param array<int, mixed> $found  The sessions found.
	 * @param string            $userId The caller.
	 *
	 * @return array<string, ObjectEntity> The readable sessions.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	private function readableOf(array $found, string $userId): array {
		$readable = [];
		foreach ($found as $session) {
			if (($session instanceof ObjectEntity) === true
				&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true
			) {
				$readable[(string)$session->getUuid()] = $session;
			}
		}

		return $readable;
	}//end readableOf()

	/**
	 * How the caller reads the session through a share. `owner` covers the
	 * owner and a participant, who read through the normal path below;
	 * `recipient` is a user the session is shared with, directly or through a
	 * group, who reads and does nothing else; `refused` is anyone else, who
	 * gets the same 404 as a session that does not exist. A session that
	 * cannot be read at all is left to the normal path too.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return array{0: string, 1: ObjectEntity|null} The way in and, for a recipient, the session.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function readThroughShare(string $uuid, string $userId): array {
		if ($this->shares === null) {
			return ['owner', null];
		}

		// An unreadable session is left to the owner path, which answers it as before.
		$session = $this->findUnchecked(uuid: $uuid);
		if ($session === null || $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true) {
			return ['owner', null];
		}

		if ($this->shares->shareFor(sessionData: $session->getObject(), uid: $userId) !== null) {
			return ['recipient', $session];
		}

		return ['refused', null];
	}//end readThroughShare()

	/**
	 * The session as the caller may read it, or null when there is none with that id.
	 *
	 * OpenRegister's find answers an unknown or unreadable id either with null or with a
	 * DoesNotExistException; both read as not found, never as a server error.
	 *
	 * @param string $uuid The session uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function findSession(string $uuid): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end findSession()

	/**
	 * The session read past the caller's rights; null when absent or the read fails.
	 *
	 * @param string $uuid The session uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/specs/session-surface/spec.md
	 */
	public function findUnchecked(string $uuid): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				_rbac: false
			);
		} catch (Exception) {
			return null;
		}
	}//end findUnchecked()

	/**
	 * The sessions shared with a user that they do not take part in and that are not archived.
	 *
	 * @param string $userId The recipient.
	 *
	 * @return array<int, ObjectEntity>
	 *
	 * @spec openspec/specs/session-surface/spec.md
	 */
	public function sharedWith(string $userId): array {
		$shared = [];
		foreach (($this->shares?->sharedWith(uid: $userId) ?? []) as $session) {
			if ($this->isArchived(conversation: $session) === false
				&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === false
			) {
				$shared[] = $session;
			}
		}

		return $shared;
	}//end sharedWith()

	/**
	 * Search the user's sessions.
	 *
	 * @param string                  $userId   The searcher.
	 * @param string                  $term     The search term.
	 * @param array<int, ObjectEntity> $sessions The sessions to search.
	 *
	 * @return array<int, array{session: ObjectEntity, match: mixed}> The hits.
	 *
	 * @spec openspec/specs/session-surface/spec.md
	 */
	public function search(string $userId, string $term, array $sessions): array {
		$this->sessionSearch ??= new SessionSearchService(objectService: $this->objectService);

		return $this->sessionSearch->search(userId: $userId, term: $term, sessions: $sessions);
	}//end search()
}//end class
