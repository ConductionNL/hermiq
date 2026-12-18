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

use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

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
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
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
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: (string)$conversation->getUuid()
			)
		);
	}//end setArchiveMarker()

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
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: $uuid
			)
		);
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

		$related = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema($schema)
			->findAll(
				config: [
					'filters' => [$parentKey => $conversationId],
					'limit' => self::MAX_CONVERSATION_SCAN,
				]
			);

		foreach ($related as $object) {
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
	}//end deleteRelatedObjects()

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
}//end class
