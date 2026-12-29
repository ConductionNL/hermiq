<?php

/**
 * Unit tests for SessionShareNotifier.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Notification helper of the session share service, no functional requirement of its own.
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Service\SessionShare;

use Exception;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\SessionShare\SessionShareNotifier;
use OCA\Hermiq\Service\SessionShareService;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A new share notifies its recipient, or every member of its group but the owner, and a failure never escapes.
 *
 * @covers \OCA\Hermiq\Service\SessionShare\SessionShareNotifier
 */
class SessionShareNotifierTest extends TestCase {

	/**
	 * The user manager.
	 *
	 * @var IUserManager&MockObject
	 */
	private IUserManager $users;

	/**
	 * The group manager.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groups;

	/**
	 * The notification manager.
	 *
	 * @var IManager&MockObject
	 */
	private IManager $notifications;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The notifier under test.
	 *
	 * @var SessionShareNotifier
	 */
	private SessionShareNotifier $notifier;

	/**
	 * Every recipient uid a notification was created for, in order.
	 *
	 * @var array<int, string>
	 */
	private array $recipients = [];

	/**
	 * Build the notifier on mocked collaborators; each created notification records its recipient.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->users         = $this->createMock(IUserManager::class);
		$this->groups        = $this->createMock(IGroupManager::class);
		$this->notifications = $this->createMock(IManager::class);
		$this->logger        = $this->createMock(LoggerInterface::class);
		$this->notifier      = new SessionShareNotifier(
			userManager: $this->users,
			groupManager: $this->groups,
			notifications: $this->notifications,
			logger: $this->logger
		);

		$this->recipients = [];
		$recipients       = &$this->recipients;
		$this->notifications->method('createNotification')->willReturnCallback(
			function () use (&$recipients): INotification {
				$notification = $this->createMock(INotification::class);
				$notification->method('setApp')->willReturnSelf();
				$notification->method('setDateTime')->willReturnSelf();
				$notification->method('setObject')->willReturnSelf();
				$notification->method('setSubject')->willReturnSelf();
				$notification->method('setUser')->willReturnCallback(
					function (string $uid) use (&$recipients, $notification): INotification {
						$recipients[] = $uid;
						return $notification;
					}
				);

				return $notification;
			}
		);
	}//end setUp()

	/**
	 * A user mock with a uid.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser&MockObject
	 */
	private function member(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}//end member()

	/**
	 * A user recipient is notified once, with the owner's display name and the session title.
	 *
	 * @return void
	 */
	public function testAUserRecipientIsNotifiedWithTheOwnersNameAndTheTitle(): void {
		$owner = $this->createMock(IUser::class);
		$owner->method('getDisplayName')->willReturn('Anne de Vries');
		$this->users->method('get')->with('anne')->willReturn($owner);

		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())->method('setApp')->with(AppIdentity::APP_ID)->willReturnSelf();
		$notification->expects(self::once())->method('setUser')->with('bram')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->expects(self::once())->method('setObject')->with('session', 'uuid-1')->willReturnSelf();
		$notification->expects(self::once())->method('setSubject')->with(
			SessionShareService::SUBJECT_SHARED,
			['owner' => 'Anne de Vries', 'name' => 'Quarterly review']
		)->willReturnSelf();

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects(self::once())->method('notify')->with($notification);

		$notifier = new SessionShareNotifier(
			userManager: $this->users,
			groupManager: $this->groups,
			notifications: $manager,
			logger: $this->logger
		);
		$notifier->notifyRecipients(type: 'user', id: 'bram', callerUid: 'anne', uuid: 'uuid-1', title: 'Quarterly review');
	}//end testAUserRecipientIsNotifiedWithTheOwnersNameAndTheTitle()

	/**
	 * Every member of a group is notified except the owner, each once.
	 *
	 * @return void
	 */
	public function testEveryGroupMemberButTheOwnerIsNotifiedOnce(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn(
			[$this->member('anne'), $this->member('bram'), $this->member('carla'), $this->member('bram')]
		);
		$this->groups->method('get')->with('team')->willReturn($group);
		$this->notifications->expects(self::exactly(2))->method('notify');

		$this->notifier->notifyRecipients(type: 'group', id: 'team', callerUid: 'anne', uuid: 'uuid-1', title: 'T');

		self::assertSame(['bram', 'carla'], $this->recipients);
	}//end testEveryGroupMemberButTheOwnerIsNotifiedOnce()

	/**
	 * Sharing with oneself notifies nobody.
	 *
	 * @return void
	 */
	public function testSharingWithTheOwnerNotifiesNobody(): void {
		$this->notifications->expects(self::never())->method('notify');

		$this->notifier->notifyRecipients(type: 'user', id: 'anne', callerUid: 'anne', uuid: 'uuid-1', title: 'T');

		self::assertSame([], $this->recipients);
	}//end testSharingWithTheOwnerNotifiesNobody()

	/**
	 * An unknown group notifies nobody.
	 *
	 * @return void
	 */
	public function testAnUnknownGroupNotifiesNobody(): void {
		$this->groups->method('get')->willReturn(null);
		$this->notifications->expects(self::never())->method('notify');

		$this->notifier->notifyRecipients(type: 'group', id: 'ghosts', callerUid: 'anne', uuid: 'uuid-1', title: 'T');
	}//end testAnUnknownGroupNotifiesNobody()

	/**
	 * A failing notification is logged, never thrown, and the next member is still notified.
	 *
	 * @return void
	 */
	public function testAFailedNotificationIsLoggedAndTheNextMemberStillGetsOne(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$this->member('bram'), $this->member('carla')]);
		$this->groups->method('get')->willReturn($group);

		$calls = 0;
		$this->notifications->method('notify')->willReturnCallback(
			static function () use (&$calls): void {
				$calls++;
				if ($calls === 1) {
					throw new Exception('push gateway down');
				}
			}
		);
		$this->logger->expects(self::once())->method('warning')->with(
			'[SessionShareService] notification failed: push gateway down'
		);

		$this->notifier->notifyRecipients(type: 'group', id: 'team', callerUid: 'anne', uuid: 'uuid-1', title: 'T');

		self::assertSame(['bram', 'carla'], $this->recipients);
		self::assertSame(2, $calls);
	}//end testAFailedNotificationIsLoggedAndTheNextMemberStillGetsOne()
}//end class
