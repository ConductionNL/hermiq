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

		return self::uuidsRefusal(uuids: $uuids);
	}//end bulkRefusal()

	/**
	 * Why the requested uuids cannot be acted on, or null: 1 to BULK_LIMIT non-empty strings.
	 *
	 * @param mixed $uuids The requested uuids.
	 *
	 * @return string|null The refusal.
	 */
	private static function uuidsRefusal(mixed $uuids): ?string {
		if (self::isBatch(uuids: $uuids) === false) {
			return 'uuids must name 1 to ' . self::BULK_LIMIT . ' sessions';
		}

		if (self::allNonBlankStrings(values: $uuids) === false) {
			return 'uuids must be non-empty strings';
		}

		return null;
	}//end uuidsRefusal()

	/**
	 * Whether the uuids are a list of 1 to BULK_LIMIT entries.
	 *
	 * @param mixed $uuids The requested uuids.
	 *
	 * @return bool True for a batch the bulk action takes.
	 *
	 * @psalm-assert-if-true array $uuids
	 */
	private static function isBatch(mixed $uuids): bool {
		return (is_array($uuids) === true && $uuids !== [] && count($uuids) <= self::BULK_LIMIT);
	}//end isBatch()

	/**
	 * Whether every value is a string with more than whitespace in it.
	 *
	 * @param array<mixed> $values The values.
	 *
	 * @return bool
	 */
	private static function allNonBlankStrings(array $values): bool {
		foreach ($values as $value) {
			if (is_string($value) === false || trim($value) === '') {
				return false;
			}
		}

		return true;
	}//end allNonBlankStrings()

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
		$conversation = $this->ownedSession(uuid: $uuid, userId: $userId);
		if ($conversation === null) {
			return 'not_found';
		}

		try {
			$this->apply(action: $action, conversation: $conversation);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Bulk action failed on a session',
				context: ['action' => $action, 'uuid' => $uuid, 'error' => $e->getMessage()]
			);
			return 'refused';
		}

		return 'ok';
	}//end bulkOne()

	/**
	 * The session when the caller owns it; null when it is missing or someone else's.
	 *
	 * Modify guard (gate-7): anyone else's session reads as missing.
	 *
	 * @param string $uuid   The session.
	 * @param string $userId The caller.
	 *
	 * @return ObjectEntity|null The owned session.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	protected function ownedSession(string $uuid, string $userId): ?ObjectEntity {
		try {
			$conversation = $this->archive->findSession(uuid: $uuid);
		} catch (Exception $e) {
			return null;
		}

		if ($conversation === null || ($conversation->getObject()['userId'] ?? null) !== $userId) {
			return null;
		}

		return $conversation;
	}//end ownedSession()

	/**
	 * Apply one bulk action; archiving an archived session changes nothing.
	 *
	 * @param string       $action       `archive`, `restore` or `delete`.
	 * @param ObjectEntity $conversation The owned session; its owner is the caller (see ownedSession()).
	 *
	 * @return void
	 *
	 * @throws Exception When the write fails.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	protected function apply(string $action, ObjectEntity $conversation): void {
		$sessionUuid = (string)$conversation->getUuid();
		if ($action === 'delete') {
			$this->archive->purgeConversation(uuid: $sessionUuid);
			return;
		}

		if ($action === 'restore') {
			$this->archive->clearArchiveMarker(conversation: $conversation, uuid: $sessionUuid);
			return;
		}

		if ($this->archive->isArchived(conversation: $conversation) === false) {
			$this->archive->setArchiveMarker(conversation: $conversation, deletedBy: (string)($conversation->getObject()['userId'] ?? ''));
		}
	}//end apply()
}//end class
