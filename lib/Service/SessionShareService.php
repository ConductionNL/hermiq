<?php

/**
 * The owner of a session shares it read-only with users and groups (chat-fork-and-share-link).
 *
 * A share is an entry in `Session.sharedWith`, mirrored as a `user:<uid>` or
 * `group:<gid>` string in `Session.shareKeys` so the sessions shared with a
 * person can be filtered. A share grants reading the session and its turns
 * and nothing else: ConversationParticipation, which decides who may take a
 * turn, does not read either property.
 *
 * - Only the owner lists, adds or removes a share. Anyone else gets 404, the
 *   same answer as a session that does not exist.
 * - Nextcloud's sharing settings apply: sharing switched off for the owner,
 *   "share only with group members" and group sharing switched off refuse.
 * - Each new recipient, or each member of a new group, gets a notification.
 * - Removing a share removes access at once; nothing is sent.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTime;
use DateTimeInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\SessionShare\SessionShareNotifier;
use OCA\Hermiq\Service\SessionShare\SessionSharePeople;
use OCA\Hermiq\Service\SessionShare\SessionShareRecords;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Read-only shares on a session.
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */
class SessionShareService implements SessionShareServiceInterface {
	/**
	 * The notification subject a new recipient gets.
	 */
	public const SUBJECT_SHARED = 'session_shared';

	/**
	 * The share types a session accepts.
	 */
	public const TYPES = ['user', 'group'];

	/**
	 * Constructor.
	 *
	 * @param SessionShareRecords  $records  Finds sessions and stores their shares.
	 * @param SessionSharePeople   $people   Sharing settings, memberships and display names.
	 * @param SessionShareNotifier $notifier Tells a new recipient.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly SessionShareRecords $records,
		private readonly SessionSharePeople $people,
		private readonly SessionShareNotifier $notifier,
	) {
	}//end __construct()

	/**
	 * The session's shares, for its owner.
	 *
	 * @param string $uuid      The session uuid.
	 * @param string $callerUid The caller.
	 *
	 * @return list<array<string, mixed>> The shares with display names.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function list(string $uuid, string $callerUid): array {
		$session = $this->ownedSession(uuid: $uuid, callerUid: $callerUid);

		return $this->people->describe(shares: self::shares(sessionData: $session->getObject()));
	}//end list()

	/**
	 * Share the session read-only with a user or a group.
	 *
	 * @param string $uuid      The session uuid.
	 * @param string $callerUid The caller, who must own the session.
	 * @param string $type      `user` or `group`.
	 * @param string $id        The user id or group id.
	 *
	 * @return list<array<string, mixed>> The shares after the change.
	 *
	 * @throws SessionShareException 404, 400 or 403.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function add(string $uuid, string $callerUid, string $type, string $id): array {
		$session = $this->ownedSession(uuid: $uuid, callerUid: $callerUid);
		$payload = $session->getObject();
		$id      = trim($id);

		if (in_array($type, self::TYPES, true) === false) {
			throw new SessionShareException('A share is with a user or a group.', 400);
		}

		$this->people->assertMayShare(callerUid: $callerUid, type: $type, id: $id);

		$shares = self::shares(sessionData: $payload);
		if (self::indexOf(shares: $shares, type: $type, id: $id) !== null) {
			return $this->people->describe(shares: $shares);
		}

		$shares[] = [
			'type' => $type,
			'id' => $id,
			'sharedBy' => $callerUid,
			'sharedAt' => (new DateTime())->format(DateTimeInterface::ATOM),
		];
		$this->records->saveShares(uuid: $uuid, payload: $payload, shares: $shares);
		$this->notifier->notifyRecipients(type: $type, id: $id, callerUid: $callerUid, uuid: $uuid, title: (string)($payload['title'] ?? ''));

		return $this->people->describe(shares: $shares);
	}//end add()

	/**
	 * Take a share back. Removing a share that does not exist changes nothing.
	 *
	 * @param string $uuid      The session uuid.
	 * @param string $callerUid The caller, who must own the session.
	 * @param string $type      `user` or `group`.
	 * @param string $id        The user id or group id.
	 *
	 * @return list<array<string, mixed>> The shares after the change.
	 *
	 * @throws SessionShareException 404 when the caller does not own the session.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-can-revoke-a-share-at-once-req-sshare-003
	 */
	public function remove(string $uuid, string $callerUid, string $type, string $id): array {
		$session = $this->ownedSession(uuid: $uuid, callerUid: $callerUid);
		$payload = $session->getObject();
		$shares  = self::shares(sessionData: $payload);

		$index = self::indexOf(shares: $shares, type: $type, id: $id);
		if ($index !== null) {
			array_splice($shares, $index, 1);
			$this->records->saveShares(uuid: $uuid, payload: $payload, shares: $shares);
		}

		return $this->people->describe(shares: $shares);
	}//end remove()

	/**
	 * The share that lets the user read the session: one naming the user, else
	 * one naming a group the user is in. The owner holds no share.
	 *
	 * @param array<string, mixed> $sessionData The session's data.
	 * @param string               $uid         The reader.
	 *
	 * @return array<string, mixed>|null The share entry.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function shareFor(array $sessionData, string $uid): array|null {
		if ($uid === '' || ($sessionData['userId'] ?? null) === $uid) {
			return null;
		}

		$shares = self::shares(sessionData: $sessionData);
		$direct = self::indexOf(shares: $shares, type: 'user', id: $uid);
		if ($direct !== null) {
			return $this->people->withSharer(share: $shares[$direct]);
		}

		$share = self::groupShare(shares: $shares, groups: $this->people->groupsOf(uid: $uid));
		if ($share === null) {
			return null;
		}

		return $this->people->withSharer(share: $share);
	}//end shareFor()

	/**
	 * The first share with one of these groups.
	 *
	 * @param list<array{type: string, id: string, sharedBy: string, sharedAt: string}> $shares The session's shares.
	 * @param array<int, string>                                                         $groups The user's group ids.
	 *
	 * @return array{type: string, id: string, sharedBy: string, sharedAt: string}|null
	 */
	private static function groupShare(array $shares, array $groups): ?array {
		foreach ($shares as $share) {
			if ($share['type'] === 'group' && in_array($share['id'], $groups, true) === true) {
				return $share;
			}
		}

		return null;
	}//end groupShare()

	/**
	 * The session when the user may read it through a share, else null. The
	 * session is read without OpenRegister's per-object rule, which admits
	 * only the owner and participants; the share check here replaces it.
	 *
	 * @param string $uuid The session uuid.
	 * @param string $uid  The reader.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function sharedSession(string $uuid, string $uid): ?ObjectEntity {
		if ($uid === '') {
			return null;
		}

		$session = $this->findSession(uuid: $uuid);
		if ($session === null || $this->shareFor(sessionData: $session->getObject(), uid: $uid) === null) {
			return null;
		}

		return $session;
	}//end sharedSession()

	/**
	 * The stored session, read past the caller's rights; null when absent or unreadable.
	 *
	 * @param string $uuid The session uuid.
	 *
	 * @return ObjectEntity|null
	 */
	private function findSession(string $uuid): ?ObjectEntity {
		return $this->records->any(uuid: $uuid);
	}//end findSession()

	/**
	 * The sessions shared with the user, directly or through a group, newest first.
	 *
	 * @param string $uid The reader.
	 *
	 * @return list<ObjectEntity>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function sharedWith(string $uid): array {
		if ($uid === '') {
			return [];
		}

		$keys = ['user:' . $uid];
		foreach ($this->people->groupsOf(uid: $uid) as $gid) {
			$keys[] = 'group:' . $gid;
		}

		$sessions = [];
		foreach ($keys as $key) {
			$sessions = array_merge($sessions, $this->sharedUnder(key: $key, uid: $uid));
		}

		$sessions = array_values($sessions);
		usort(
			$sessions,
			static fn (ObjectEntity $a, ObjectEntity $b): int => ($b->getUpdated()?->getTimestamp() ?? 0) <=> ($a->getUpdated()?->getTimestamp() ?? 0)
		);

		return $sessions;
	}//end sharedWith()

	/**
	 * The sessions stored under one share key that the user really has a share of, by uuid.
	 *
	 * @param string $key The share key, `user:<uid>` or `group:<gid>`.
	 * @param string $uid The user.
	 *
	 * @return array<string, ObjectEntity>
	 */
	private function sharedUnder(string $key, string $uid): array {
		$sessions = [];
		$found = $this->records->withShareKey(key: $key);
		foreach ($found as $session) {
			// The filter narrows; the share entry decides.
			if ($session instanceof ObjectEntity && $this->shareFor(sessionData: $session->getObject(), uid: $uid) !== null) {
				$sessions[(string)$session->getUuid()] = $session;
			}
		}

		return $sessions;
	}//end sharedUnder()

	/**
	 * The shares stored on a session, each with a known type and an id.
	 *
	 * @param array<string, mixed> $sessionData The session's data.
	 *
	 * @return list<array{type: string, id: string, sharedBy: string, sharedAt: string}>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public static function shares(array $sessionData): array {
		$stored = ($sessionData['sharedWith'] ?? []);
		if (is_array($stored) === false) {
			return [];
		}

		$shares = [];
		foreach ($stored as $share) {
			if (self::isShare(share: $share) === false) {
				continue;
			}

			$shares[] = [
				'type' => (string)$share['type'],
				'id' => (string)$share['id'],
				'sharedBy' => (string)($share['sharedBy'] ?? ''),
				'sharedAt' => (string)($share['sharedAt'] ?? ''),
			];
		}

		return $shares;
	}//end shares()

	/**
	 * Whether a stored entry is a share: a known type and a non-empty id.
	 *
	 * @param mixed $share The stored entry.
	 *
	 * @return bool
	 */
	private static function isShare(mixed $share): bool {
		return is_array($share) === true
			&& in_array(($share['type'] ?? null), self::TYPES, true) === true
			&& is_string($share['id'] ?? null) === true
			&& $share['id'] !== '';
	}//end isShare()

	/**
	 * The session, when the caller owns it.
	 *
	 * @param string $uuid      The session uuid.
	 * @param string $callerUid The caller.
	 *
	 * @return ObjectEntity
	 *
	 * @throws SessionShareException 404 for anyone but the owner.
	 */
	private function ownedSession(string $uuid, string $callerUid): ObjectEntity {
		$session = $this->records->readable(uuid: $uuid);
		if ($session === null || $callerUid === '' || ($session->getObject()['userId'] ?? null) !== $callerUid) {
			throw new SessionShareException('Session not found.', 404);
		}

		return $session;
	}//end ownedSession()

	/**
	 * The position of a share in the list, or null.
	 *
	 * @param list<array<string, string>> $shares The shares.
	 * @param string                      $type   `user` or `group`.
	 * @param string                      $id     The user id or group id.
	 *
	 * @return int|null
	 */
	private static function indexOf(array $shares, string $type, string $id): ?int {
		foreach ($shares as $index => $share) {
			if ($share['type'] === $type && $share['id'] === $id) {
				return $index;
			}
		}

		return null;
	}//end indexOf()

}//end class
