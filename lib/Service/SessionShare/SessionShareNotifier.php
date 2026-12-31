<?php

/**
 * Hermiq SessionShareNotifier
 *
 * Tells each new recipient of a shared session, or each member of a new group, that the session was shared with them.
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

use DateTime;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\SessionShareService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends the notification of a new share.
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */
class SessionShareNotifier {

	/**
	 * Constructor.
	 *
	 * @param IUserManager         $userManager   Resolves the owner's display name.
	 * @param IGroupManager        $groupManager  Resolves a group's members.
	 * @param INotificationManager $notifications Sends the notification to a new recipient.
	 * @param LoggerInterface      $logger        Logs a notification that could not be sent.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly INotificationManager $notifications,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()
	/**
	 * Tell the new recipient, or each member of the new group but the owner.
	 *
	 * @param string $type      `user` or `group`.
	 * @param string $id        The user id or group id.
	 * @param string $callerUid The owner.
	 * @param string $uuid      The session uuid.
	 * @param string $title     The session title.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function notifyRecipients(string $type, string $id, string $callerUid, string $uuid, string $title): void {
		$owner = ($this->userManager->get($callerUid)?->getDisplayName() ?? $callerUid);
		$share = ['uuid' => $uuid, 'subject' => ['owner' => $owner, 'name' => $title]];
		foreach ($this->recipientUids(type: $type, id: $id) as $uid) {
			if ($uid !== $callerUid) {
				$this->notifyOne(uid: $uid, share: $share);
			}
		}
	}//end notifyRecipients()

	/**
	 * The user ids a share reaches: the user, or every member of the group (once each).
	 *
	 * @param string $type `user` or `group`.
	 * @param string $id   The user id or group id.
	 *
	 * @return list<string> The user ids.
	 */
	private function recipientUids(string $type, string $id): array {
		if ($type !== 'group') {
			return [$id];
		}

		$uids = [];
		foreach (($this->groupManager->get($id)?->getUsers() ?? []) as $member) {
			$uids[] = $member->getUID();
		}

		return array_values(array_unique($uids));
	}//end recipientUids()

	/**
	 * Send one recipient the shared-session notification; a failure is logged, never thrown.
	 *
	 * @param string                                                       $uid   The recipient.
	 * @param array{uuid: string, subject: array{owner: string, name: string}} $share The session uuid and the subject parameters.
	 *
	 * @return void
	 */
	private function notifyOne(string $uid, array $share): void {
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp(AppIdentity::APP_ID)
				->setUser($uid)
				->setDateTime(new DateTime())
				->setObject('session', $share['uuid'])
				->setSubject(SessionShareService::SUBJECT_SHARED, $share['subject']);
			$this->notifications->notify($notification);
		} catch (Throwable $e) {
			$this->logger->warning('[SessionShareService] notification failed: ' . $e->getMessage());
		}
	}//end notifyOne()
}//end class
