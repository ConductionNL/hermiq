<?php

/**
 * Hermiq: Archive, restore and permanent deletion of a conversation and its turns.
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

use Exception;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;

/**
 * Archive, restore and permanent deletion of a conversation and its turns.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionArchive {
	use SanitizesForSaveTrait;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Injected.
	 * @param LoggerInterface $logger Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Save a conversation's writable payload and log the update.
	 *
	 * @param string              $uuid    The conversation uuid.
	 * @param array<string,mixed> $payload The payload to save (stored object with the writable fields applied).
	 *
	 * @return ObjectEntity The saved conversation.
	 *
	 * @throws Exception If the conversation could not be saved; the caller translates it.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function saveUpdate(string $uuid, array $payload): ObjectEntity {
		$updated = $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $payload),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA),
				uuid: $uuid
			)
		);

		$this->logger->info(
			message: '[SessionController] Conversation updated',
			context: ['file' => __FILE__, 'line' => __LINE__, 'uuid' => $uuid]
		);

		return $updated;
	}//end saveUpdate()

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
		$metadata = ($data['metadata'] ?? []);
		if (is_array($metadata) === false) {
			$metadata = [];
		}

		unset($metadata['deletedAt'], $metadata['deletedBy']);
		$data['metadata'] = $metadata;
		if ($metadata === []) {
			$data['metadata'] = null;
		}

		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA),
				uuid: $uuid
			)
		);
	}//end clearArchiveMarker()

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
		$metadata = ($data['metadata'] ?? []);
		if (is_array($metadata) === false) {
			$metadata = [];
		}

		$metadata['deletedAt'] = gmdate('c');
		$metadata['deletedBy'] = $deletedBy;
		$data['metadata'] = $metadata;

		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA),
				uuid: (string)$conversation->getUuid()
			)
		);
	}//end setArchiveMarker()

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
	 * The sessions whose archive state is the one asked for.
	 *
	 * @param array<int, ObjectEntity> $sessions The sessions to partition.
	 * @param bool                     $archived True for the archived sessions, false for the active ones.
	 *
	 * @return array<int, ObjectEntity> The matching sessions, in order.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function withState(array $sessions, bool $archived): array {
		return array_values(
			array_filter(
				$sessions,
				fn (ObjectEntity $conversation): bool => $this->isArchived(conversation: $conversation) === $archived
			)
		);
	}//end withState()

	/**
	 * Log an archived conversation and confirm it to the caller.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response confirming the archive.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function archivedResponse(string $uuid): JSONResponse {
		return $this->confirmed(
			logMessage: '[SessionController] Conversation archived (soft deleted)',
			body: ['message' => 'Conversation archived successfully', 'uuid' => $uuid, 'archived' => true]
		);
	}//end archivedResponse()

	/**
	 * Delete a conversation's feedback, then its messages, then the conversation
	 * itself (OR's ordering). The one deletion routine for the single and bulk deletes.
	 *
	 * The caller has already checked that the user owns the conversation.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response confirming permanent deletion.
	 *
	 * @throws Exception If a message or the conversation could not be deleted; the
	 *                   callers translate it into their error envelope.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function purgeConversation(string $uuid): JSONResponse {
		$this->deleteRelatedObjects(schema: SessionSchemas::FEEDBACK_SCHEMA, conversationId: $uuid);
		$this->deleteRelatedObjects(schema: SessionSchemas::MESSAGE_SCHEMA, conversationId: $uuid);
		$this->objectService->deleteObject(
			new ObjectDeletion(
				uuid: $uuid,
				target: new ObjectFindTarget(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA)
			)
		);

		return $this->confirmed(
			logMessage: '[SessionController] Conversation permanently deleted',
			body: ['message' => 'Conversation permanently deleted', 'uuid' => $uuid]
		);
	}//end purgeConversation()

	/**
	 * Log a finished conversation change and answer the caller with a 200.
	 *
	 * @param string               $logMessage The info log line.
	 * @param array<string, mixed> $body       The JSON body; its `uuid` is logged.
	 *
	 * @return JSONResponse The 200 response.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function confirmed(string $logMessage, array $body): JSONResponse {
		$this->logger->info(
			message: $logMessage,
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'uuid' => ($body['uuid'] ?? null),
			]
		);

		return new JSONResponse(data: $body, statusCode: 200);
	}//end confirmed()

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
		$parentKey = self::parentKeyOf(schema: $schema);

		$related = $this->objectService
			->setRegister(SessionSchemas::REGISTER_SLUG)
			->setSchema($schema)
			->findAll(
				config: [
					'filters' => [$parentKey => $conversationId],
					'limit' => SessionSchemas::MAX_CONVERSATION_SCAN,
				]
			);

		foreach ($related as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			$this->objectService->deleteObject(
				new ObjectDeletion(
					uuid: (string)$object->getUuid(),
					target: new ObjectFindTarget(register: SessionSchemas::REGISTER_SLUG, schema: $schema)
				)
			);
		}
	}//end deleteRelatedObjects()

	/**
	 * The property a schema's objects name their session by.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return string `conversationId` for feedback, `sessionId` for every other schema.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private static function parentKeyOf(string $schema): string {
		if ($schema === SessionSchemas::FEEDBACK_SCHEMA) {
			return 'conversationId';
		}

		return 'sessionId';
	}//end parentKeyOf()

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
			->setRegister(SessionSchemas::REGISTER_SLUG)
			->setSchema(SessionSchemas::MESSAGE_SCHEMA)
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
				options: new ObjectFindOptions(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA)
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
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function findUnchecked(string $uuid): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: SessionSchemas::REGISTER_SLUG, schema: SessionSchemas::CONVERSATION_SCHEMA),
				_rbac: false
			);
		} catch (Exception) {
			return null;
		}
	}//end findUnchecked()
}//end class
