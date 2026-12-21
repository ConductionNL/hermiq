<?php

/**
 * Hermiq SessionSharePeople
 *
 * Who a session may be shared with under Nextcloud's sharing settings, the groups a person is in, and the names a share list shows.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\SessionShare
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
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\SessionShare;

use OCA\Hermiq\Service\SessionShareException;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;

/**
 * The people side of sharing a session.
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */
class SessionSharePeople {

	/**
	 * Constructor.
	 *
	 * @param IUserManager  $userManager  Resolves users and display names.
	 * @param IGroupManager $groupManager Resolves groups and memberships.
	 * @param IShareManager $shareManager The instance's sharing settings.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly IShareManager $shareManager,
	) {
	}//end __construct()
	/**
	 * Refuse a share Nextcloud's sharing settings do not allow the owner.
	 *
	 * @param string $callerUid The owner.
	 * @param string $type      `user` or `group`.
	 * @param string $id        The user id or group id.
	 *
	 * @return void
	 *
	 * @throws SessionShareException 400 for an unknown recipient, 403 for a refused share.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function assertMayShare(string $callerUid, string $type, string $id): void {
		if ($this->shareManager->shareApiEnabled() === false || $this->shareManager->sharingDisabledForUser($callerUid) === true) {
			throw new SessionShareException(message: 'Sharing is switched off for your account.', code: 403);
		}

		if ($type === 'user') {
			$this->assertMayShareWithUser(callerUid: $callerUid, uid: $id);
			return;
		}

		$this->assertMayShareWithGroup(callerUid: $callerUid, group: $id);
	}//end assertMayShare()

	/**
	 * Refuse a share with a group the owner may not share with.
	 *
	 * @param string $callerUid The owner.
	 * @param string $group     The recipient group id.
	 *
	 * @return void
	 *
	 * @throws SessionShareException 400 or 403.
	 */
	private function assertMayShareWithGroup(string $callerUid, string $group): void {
		if ($this->shareManager->allowGroupSharing() === false) {
			throw new SessionShareException(message: 'Sharing with groups is switched off.', code: 403);
		}

		$this->assertGroupExists(group: $group);
		if ($this->shareManager->shareWithGroupMembersOnly() === true
			&& in_array($group, $this->restrictingGroupsOf(uid: $callerUid), true) === false
		) {
			throw new SessionShareException(message: 'You can only share with groups you are a member of.', code: 403);
		}
	}//end assertMayShareWithGroup()

	/**
	 * Refuse a group id that names no group.
	 *
	 * @param string $group The group id.
	 *
	 * @return void
	 *
	 * @throws SessionShareException 400 when there is no such group.
	 */
	private function assertGroupExists(string $group): void {
		if ($group === '' || $this->groupManager->groupExists($group) === false) {
			throw new SessionShareException(message: 'There is no group with that name.', code: 400);
		}
	}//end assertGroupExists()

	/**
	 * Refuse a share with a user the owner may not share with.
	 *
	 * @param string $callerUid The owner.
	 * @param string $uid       The recipient.
	 *
	 * @return void
	 *
	 * @throws SessionShareException 400 or 403.
	 */
	private function assertMayShareWithUser(string $callerUid, string $uid): void {
		if ($uid === $callerUid) {
			throw new SessionShareException(message: 'You own this session already.', code: 400);
		}

		if ($uid === '' || $this->userManager->get($uid) === null) {
			throw new SessionShareException(message: 'There is no user with that name.', code: 400);
		}

		if ($this->sharesNoGroup(callerUid: $callerUid, uid: $uid) === true) {
			throw new SessionShareException(message: 'You can only share with members of your groups.', code: 403);
		}
	}//end assertMayShareWithUser()

	/**
	 * Whether sharing is limited to group members and the two users share no group.
	 *
	 * @param string $callerUid The sharing user.
	 * @param string $uid       The target user.
	 *
	 * @return bool
	 */
	private function sharesNoGroup(string $callerUid, string $uid): bool {
		return $this->shareManager->shareWithGroupMembersOnly() === true
			&& array_intersect($this->restrictingGroupsOf(uid: $callerUid), $this->groupsOf(uid: $uid)) === [];
	}//end sharesNoGroup()

	/**
	 * The user's groups that count for "share only with group members": all of
	 * them but the groups the instance excludes from that rule.
	 *
	 * @param string $uid The user.
	 *
	 * @return list<string>
	 */
	private function restrictingGroupsOf(string $uid): array {
		$excluded = $this->shareManager->shareWithGroupMembersOnlyExcludeGroupsList();

		return array_values(array_diff($this->groupsOf(uid: $uid), $excluded));
	}//end restrictingGroupsOf()

	/**
	 * The user's group ids.
	 *
	 * @param string $uid The user.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function groupsOf(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}

		return array_values(array_map('strval', $this->groupManager->getUserGroupIds($user)));
	}//end groupsOf()

	/**
	 * The shares with the recipient's display name; a group says it reaches
	 * its members now and later.
	 *
	 * @param list<array<string, string>> $shares The shares.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function describe(array $shares): array {
		$list = [];
		foreach ($shares as $share) {
			$found  = match ($share['type']) {
				'user' => $this->userManager->get($share['id']),
				default => $this->groupManager->get($share['id']),
			};
			$list[] = $share + ['displayName' => ($found?->getDisplayName() ?? $share['id'])];
		}

		return $list;
	}//end describe()

	/**
	 * The share with the display name of the owner who made it, for "Shared by".
	 *
	 * @param array<string, string> $share The share.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function withSharer(array $share): array {
		$share['sharedByDisplayName'] = ($this->userManager->get($share['sharedBy'])?->getDisplayName() ?? $share['sharedBy']);

		return $share;
	}//end withSharer()
}//end class
