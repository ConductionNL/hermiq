<?php

/**
 * Hermiq: Bulk archive, restore and delete of a person's own conversations.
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
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;

/**
 * Bulk archive, restore and delete of a person's own conversations.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionBulk {

	/**
	 * The actions `POST /api/sessions/bulk` accepts.
	 *
	 * @var list<string>
	 */
	private const BULK_ACTIONS = ['archive', 'restore', 'delete'];

	/**
	 * The most sessions one bulk request names.
	 *
	 * @var integer
	 */
	private const BULK_LIMIT = 100;

	/**
	 * Constructor.
	 *
	 * @param SessionArchive  $archive Finds, archives and deletes the conversations.
	 * @param LoggerInterface $logger  Logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly SessionArchive $archive,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Why a bulk request cannot run, or null when it can.
	 *
	 * @param mixed $action The requested action.
	 * @param mixed $uuids  The requested uuids.
	 *
	 * @return string|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	public function bulkRefusal(mixed $action, mixed $uuids): ?string {
		if (in_array($action, self::BULK_ACTIONS, true) === false) {
			return 'action must be one of: ' . implode(', ', self::BULK_ACTIONS);
		}

		if (is_array($uuids) === false || $uuids === [] || count($uuids) > self::BULK_LIMIT) {
			return 'uuids must name 1 to ' . self::BULK_LIMIT . ' sessions';
		}

		foreach ($uuids as $uuid) {
			if (is_string($uuid) === false || trim($uuid) === '') {
				return 'uuids must be non-empty strings';
			}
		}

		return null;
	}//end bulkRefusal()

	/**
	 * Run one bulk action on one session the caller owns.
	 *
	 * @param string $action `archive`, `restore` or `delete`.
	 * @param string $uuid   The session.
	 * @param string $userId The caller.
	 *
	 * @return string `ok`, `not_found` (missing or not the caller's) or `refused` (the write failed).
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	public function bulkOne(string $action, string $uuid, string $userId): string {
		try {
			$conversation = $this->archive->findSession(uuid: $uuid);
		} catch (Exception $e) {
			return 'not_found';
		}

		// Modify guard (gate-7): only the owning user; anyone else's reads as missing.
		if ($conversation === null || ($conversation->getObject()['userId'] ?? null) !== $userId) {
			return 'not_found';
		}

		try {
			$this->applyBulkAction(action: $action, conversation: $conversation, userId: $userId);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Bulk action failed on a session',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'action' => $action,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
				]
			);
			return 'refused';
		}

		return 'ok';
	}//end bulkOne()

	/**
	 * Apply one bulk action to an owned session. Archiving an archived session
	 * changes nothing.
	 *
	 * @param string       $action       `archive`, `restore` or `delete`.
	 * @param ObjectEntity $conversation The owned session.
	 * @param string       $userId       The caller.
	 *
	 * @return void
	 *
	 * @throws Exception If the write failed; bulkOne() reports it as `refused`.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	private function applyBulkAction(string $action, ObjectEntity $conversation, string $userId): void {
		$uuid = (string)$conversation->getUuid();
		if ($action === 'delete') {
			$this->archive->purgeConversation(uuid: $uuid);
			return;
		}

		if ($action === 'restore') {
			$this->archive->clearArchiveMarker(conversation: $conversation, uuid: $uuid);
			return;
		}

		if ($this->archive->isArchived(conversation: $conversation) === false) {
			$this->archive->setArchiveMarker(conversation: $conversation, deletedBy: $userId);
		}
	}//end applyBulkAction()
}//end class
