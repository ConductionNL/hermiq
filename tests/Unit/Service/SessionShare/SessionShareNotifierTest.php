<?php

/**
 * Hermiq SessionShareNotifier unit tests (who is told about a new share).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\SessionShare
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SessionShare;

use OCA\Hermiq\Service\SessionShare\SessionShareNotifier;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Who a share notifies, and that a failed notification never stops the others.
 */
final class SessionShareNotifierTest extends TestCase {

	/**
	 * The user ids notified so far, in order.
	 *
	 * @var list<string>
	 */
	private array $notified = [];

	/**
	 * A notifier whose group has the given member uids; sending to `$failFor` throws.
	 *
	 * @param list<string> $members The group's member uids.
	 * @param string       $failFor The uid whose notification fails.
	 *
	 * @return SessionShareNotifier
	 */
	private function notifier(array $members, string $failFor = ''): SessionShareNotifier {
		$users = [];
		foreach ($members as $uid) {
			$user = $this->createMock(originalClassName: IUser::class);
			$user->method('getUID')->willReturn($uid);
			$users[] = $user;
		}

		$group = $this->createMock(originalClassName: IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('get')->willReturn($group);

		$notifications = $this->createMock(originalClassName: INotificationManager::class);
		$notifications->method('createNotification')->willReturnCallback(
			function (): INotification {
				$notification = $this->createMock(originalClassName: INotification::class);
				$notification->method('setApp')->willReturnSelf();
				$notification->method('setDateTime')->willReturnSelf();
				$notification->method('setObject')->willReturnSelf();
				$notification->method('setSubject')->willReturnSelf();
				$notification->method('setUser')->willReturnCallback(
					function (string $uid) use ($notification): INotification {
						$notification->method('getUser')->willReturn($uid);
						return $notification;
					}
				);
				return $notification;
			}
		);
		$notifications->method('notify')->willReturnCallback(
			function (INotification $notification) use ($failFor): void {
				if ($notification->getUser() === $failFor) {
					throw new RuntimeException(message: 'push gateway down');
				}

				$this->notified[] = $notification->getUser();
			}
		);

		return new SessionShareNotifier(
			userManager: $this->createMock(originalClassName: IUserManager::class),
			groupManager: $groups,
			notifications: $notifications,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end notifier()

	/**
	 * A member listed twice is told once, and the owner is never told.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function testEachGroupMemberButTheOwnerIsToldOnce(): void {
		$this->notifier(members: ['bram', 'anne', 'bram', 'carla'])->notifyRecipients(
			type: 'group',
			id: 'team',
			callerUid: 'anne',
			uuid: 'sess-1',
			title: 'Offerte'
		);

		$this->assertSame(['bram', 'carla'], $this->notified);
	}//end testEachGroupMemberButTheOwnerIsToldOnce()

	/**
	 * A notification that fails is logged and the next recipient is still told.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function testAFailedNotificationDoesNotStopTheNext(): void {
		$this->notifier(members: ['bram', 'carla'], failFor: 'bram')->notifyRecipients(
			type: 'group',
			id: 'team',
			callerUid: 'anne',
			uuid: 'sess-1',
			title: 'Offerte'
		);

		$this->assertSame(['carla'], $this->notified);
	}//end testAFailedNotificationDoesNotStopTheNext()
}//end class
