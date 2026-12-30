<?php

/**
 * SessionSharePeople: who a session may be shared with, and how a share names its people.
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
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SessionShare;

use OCA\Hermiq\Service\SessionShare\SessionSharePeople;
use OCA\Hermiq\Service\SessionShareException;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The sharing-settings gate and the display names of a share.
 */
#[CoversClass(\OCA\Hermiq\Service\SessionShare\SessionSharePeople::class)]
final class SessionSharePeopleTest extends TestCase {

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
	 * The instance's sharing settings.
	 *
	 * @var IShareManager&MockObject
	 */
	private IShareManager $shares;

	/**
	 * The class under test.
	 *
	 * @var SessionSharePeople
	 */
	private SessionSharePeople $people;

	/**
	 * Build it over doubles for an instance where sharing is on and open to everyone.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->users = $this->createMock(type: IUserManager::class);
		$this->groups = $this->createMock(type: IGroupManager::class);
		$this->shares = $this->createMock(type: IShareManager::class);
		$this->shares->method('shareApiEnabled')->willReturn(true);
		$this->shares->method('sharingDisabledForUser')->willReturn(false);
		$this->shares->method('allowGroupSharing')->willReturn(true);
		$this->shares->method('shareWithGroupMembersOnly')->willReturn(false);
		$this->shares->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn([]);
		$this->people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $this->shares);
	}//end setUp()

	/**
	 * A user double with the given display name.
	 *
	 * @param string $name The display name.
	 *
	 * @return IUser
	 */
	private function user(string $name): IUser {
		$user = $this->createMock(type: IUser::class);
		$user->method('getDisplayName')->willReturn($name);

		return $user;
	}//end user()

	/**
	 * Assert that a share is refused with the given code and sentence.
	 *
	 * @param int    $code     The expected code.
	 * @param string $message  The expected sentence.
	 * @param string $type     The recipient type.
	 * @param string $id       The recipient id.
	 * @param string $callerUid The owner.
	 *
	 * @return void
	 */
	private function assertRefused(int $code, string $message, string $type, string $id, string $callerUid = 'alice'): void {
		try {
			$this->people->assertMayShare(callerUid: $callerUid, type: $type, id: $id);
		} catch (SessionShareException $refusal) {
			self::assertSame($code, $refusal->getCode());
			self::assertSame($message, $refusal->getMessage());

			return;
		}

		self::fail('The share was not refused.');
	}//end assertRefused()

	/**
	 * A switched-off share API refuses before the recipient is looked at.
	 *
	 * @return void
	 */
	public function testSharingSwitchedOffRefusesWithoutLookingAtTheRecipient(): void {
		$shares = $this->createMock(type: IShareManager::class);
		$shares->method('shareApiEnabled')->willReturn(false);
		$this->users->expects(self::never())->method('get');
		$people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $shares);

		$this->expectException(SessionShareException::class);
		$this->expectExceptionCode(403);
		$people->assertMayShare(callerUid: 'alice', type: 'user', id: 'bob');
	}//end testSharingSwitchedOffRefusesWithoutLookingAtTheRecipient()

	/**
	 * A user who may not share at all is refused with 403.
	 *
	 * @return void
	 */
	public function testAUserWhoMayNotShareIsRefused(): void {
		$shares = $this->createMock(type: IShareManager::class);
		$shares->method('shareApiEnabled')->willReturn(true);
		$shares->expects(self::once())->method('sharingDisabledForUser')->with('alice')->willReturn(true);
		$people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $shares);

		$this->expectException(SessionShareException::class);
		$this->expectExceptionMessage('Sharing is switched off for your account.');
		$people->assertMayShare(callerUid: 'alice', type: 'group', id: 'staff');
	}//end testAUserWhoMayNotShareIsRefused()

	/**
	 * The owner, an unknown user and an empty id are refused with 400.
	 *
	 * @return void
	 */
	public function testTheOwnerAnUnknownUserAndAnEmptyIdAreRefused(): void {
		$this->users->method('get')->willReturnMap([['bob', $this->user('Bob')]]);

		$this->assertRefused(code: 400, message: 'You own this session already.', type: 'user', id: 'alice');
		$this->assertRefused(code: 400, message: 'There is no user with that name.', type: 'user', id: 'nobody');
		$this->assertRefused(code: 400, message: 'There is no user with that name.', type: 'user', id: '');
	}//end testTheOwnerAnUnknownUserAndAnEmptyIdAreRefused()

	/**
	 * A known user passes when sharing is not limited to group members.
	 *
	 * @return void
	 */
	public function testAKnownUserPasses(): void {
		$this->users->method('get')->willReturnMap([['bob', $this->user('Bob')]]);

		$this->people->assertMayShare(callerUid: 'alice', type: 'user', id: 'bob');
		$this->addToAssertionCount(1);
	}//end testAKnownUserPasses()

	/**
	 * With sharing limited to group members, a user in none of the owner's groups is refused with 403.
	 *
	 * @return void
	 */
	public function testGroupMembersOnlyRefusesAUserWhoSharesNoGroup(): void {
		$shares = $this->createMock(type: IShareManager::class);
		$shares->method('shareApiEnabled')->willReturn(true);
		$shares->method('sharingDisabledForUser')->willReturn(false);
		$shares->method('shareWithGroupMembersOnly')->willReturn(true);
		$shares->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn(['everyone']);
		$alice = $this->user('Alice');
		$bob = $this->user('Bob');
		$carol = $this->user('Carol');
		$this->users->method('get')->willReturnMap([['alice', $alice], ['bob', $bob], ['carol', $carol]]);
		$this->groups->method('getUserGroupIds')->willReturnCallback(
			static fn (IUser $user): array => match ($user) {
				$alice => ['staff', 'everyone'],
				$bob => ['everyone'],
				default => ['staff'],
			}
		);
		$people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $shares);

		$people->assertMayShare(callerUid: 'alice', type: 'user', id: 'carol');
		$this->addToAssertionCount(1);

		$this->expectException(SessionShareException::class);
		$this->expectExceptionMessage('You can only share with members of your groups.');
		$people->assertMayShare(callerUid: 'alice', type: 'user', id: 'bob');
	}//end testGroupMembersOnlyRefusesAUserWhoSharesNoGroup()

	/**
	 * Group sharing switched off, an unknown group and an empty id are refused.
	 *
	 * @return void
	 */
	public function testGroupSharingRefusalsAreTold(): void {
		$this->groups->method('groupExists')->willReturnMap([['staff', true], ['', false], ['ghosts', false]]);

		$this->people->assertMayShare(callerUid: 'alice', type: 'group', id: 'staff');
		$this->assertRefused(code: 400, message: 'There is no group with that name.', type: 'group', id: 'ghosts');
		$this->assertRefused(code: 400, message: 'There is no group with that name.', type: 'group', id: '');

		$shares = $this->createMock(type: IShareManager::class);
		$shares->method('shareApiEnabled')->willReturn(true);
		$shares->method('sharingDisabledForUser')->willReturn(false);
		$shares->method('allowGroupSharing')->willReturn(false);
		$people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $shares);

		$this->expectExceptionMessage('Sharing with groups is switched off.');
		$people->assertMayShare(callerUid: 'alice', type: 'group', id: 'staff');
	}//end testGroupSharingRefusalsAreTold()

	/**
	 * With sharing limited to group members, the owner may share only with a group they belong to.
	 *
	 * @return void
	 */
	public function testGroupMembersOnlyAllowsOnlyTheOwnersOwnGroups(): void {
		$shares = $this->createMock(type: IShareManager::class);
		$shares->method('shareApiEnabled')->willReturn(true);
		$shares->method('sharingDisabledForUser')->willReturn(false);
		$shares->method('allowGroupSharing')->willReturn(true);
		$shares->method('shareWithGroupMembersOnly')->willReturn(true);
		$shares->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn(['everyone']);
		$this->users->method('get')->willReturn($this->user('Alice'));
		$this->groups->method('groupExists')->willReturn(true);
		$this->groups->method('getUserGroupIds')->willReturn(['staff', 'everyone']);
		$people = new SessionSharePeople(userManager: $this->users, groupManager: $this->groups, shareManager: $shares);

		$people->assertMayShare(callerUid: 'alice', type: 'group', id: 'staff');
		$this->addToAssertionCount(1);

		$this->expectExceptionMessage('You can only share with groups you are a member of.');
		$people->assertMayShare(callerUid: 'alice', type: 'group', id: 'everyone');
	}//end testGroupMembersOnlyAllowsOnlyTheOwnersOwnGroups()

	/**
	 * A user's group ids are returned as strings, and an unknown user has none.
	 *
	 * @return void
	 */
	public function testGroupIdsAreStringsAndAnUnknownUserHasNone(): void {
		$this->users->method('get')->willReturnMap([['bob', $this->user('Bob')], ['ghost', null]]);
		$this->groups->method('getUserGroupIds')->willReturn([42, 'staff']);

		self::assertSame(['42', 'staff'], $this->people->groupsOf(uid: 'bob'));
		self::assertSame([], $this->people->groupsOf(uid: 'ghost'));
	}//end testGroupIdsAreStringsAndAnUnknownUserHasNone()

	/**
	 * A share is described with the display name of its user or group, and falls back to the id.
	 *
	 * @return void
	 */
	public function testASharePicksUpTheDisplayNameOfItsRecipient(): void {
		$group = $this->createMock(type: IGroup::class);
		$group->method('getDisplayName')->willReturn('The staff');
		$this->users->method('get')->willReturnMap([['bob', $this->user('Bob B.')], ['ghost', null]]);
		$this->groups->method('get')->willReturnMap([['staff', $group]]);

		$described = $this->people->describe(shares: [
			['type' => 'user', 'id' => 'bob'],
			['type' => 'group', 'id' => 'staff'],
			['type' => 'user', 'id' => 'ghost'],
		]);

		self::assertSame('Bob B.', $described[0]['displayName']);
		self::assertSame('bob', $described[0]['id']);
		self::assertSame('The staff', $described[1]['displayName']);
		self::assertSame('ghost', $described[2]['displayName']);
	}//end testASharePicksUpTheDisplayNameOfItsRecipient()

	/**
	 * A share carries the display name of the owner who made it, or the owner's id when unknown.
	 *
	 * @return void
	 */
	public function testAShareNamesTheOwnerWhoMadeIt(): void {
		$this->users->method('get')->willReturnMap([['alice', $this->user('Alice A.')], ['gone', null]]);

		self::assertSame('Alice A.', $this->people->withSharer(share: ['sharedBy' => 'alice', 'id' => 'bob'])['sharedByDisplayName']);
		self::assertSame('gone', $this->people->withSharer(share: ['sharedBy' => 'gone', 'id' => 'bob'])['sharedByDisplayName']);
		self::assertSame('bob', $this->people->withSharer(share: ['sharedBy' => 'alice', 'id' => 'bob'])['id']);
	}//end testAShareNamesTheOwnerWhoMadeIt()
}//end class
