<?php

/**
 * Pins how background work runs as the acting user and restores the session afterwards.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Graph
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Graph;

use OCA\Hermiq\Service\Graph\ActingUserScope;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ActingUserScope::class)]
class ActingUserScopeTest extends TestCase {

	/**
	 * A user object with the given uid.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}//end user()

	/**
	 * The work runs as the acting user, and the prior session user is put back afterwards.
	 *
	 * @return void
	 */
	public function testTheWorkRunsAsTheActingUserAndThePriorUserIsRestored(): void {
		$prior = $this->user(uid: 'cron');
		$acting = $this->user(uid: 'alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($prior);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($acting);
		$set = [];
		$session->method('setUser')->willReturnCallback(static function (?IUser $user) use (&$set): void {
			$set[] = $user;
		});

		$result = (new ActingUserScope(session: $session, users: $users))->run(uid: 'alice', work: static fn (): string => 'done');

		$this->assertSame(expected: 'done', actual: $result);
		$this->assertSame(expected: [$acting, $prior], actual: $set);
	}//end testTheWorkRunsAsTheActingUserAndThePriorUserIsRestored()

	/**
	 * The prior user is restored when the work throws, and the exception goes on.
	 *
	 * @return void
	 */
	public function testThePriorUserIsRestoredWhenTheWorkThrows(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->user(uid: 'alice'));
		$set = [];
		$session->method('setUser')->willReturnCallback(static function (?IUser $user) use (&$set): void {
			$set[] = $user;
		});

		try {
			(new ActingUserScope(session: $session, users: $users))->run(uid: 'alice', work: static function (): never {
				throw new RuntimeException('boom');
			});
			$this->fail(message: 'The exception should have gone on.');
		} catch (RuntimeException $exception) {
			$this->assertSame(expected: 'boom', actual: $exception->getMessage());
		}

		$this->assertCount(expectedCount: 2, haystack: $set);
		$this->assertNull(actual: $set[1]);
	}//end testThePriorUserIsRestoredWhenTheWorkThrows()

	/**
	 * When the session user already is the acting user, the work just runs and the session is left alone.
	 *
	 * @return void
	 */
	public function testNothingIsSwitchedWhenTheSessionUserAlreadyActs(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->user(uid: 'alice'));
		$session->expects($this->never())->method('setUser');
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');

		$result = (new ActingUserScope(session: $session, users: $users))->run(uid: 'alice', work: static fn (): int => 7);

		$this->assertSame(expected: 7, actual: $result);
	}//end testNothingIsSwitchedWhenTheSessionUserAlreadyActs()

	/**
	 * An unknown or empty acting user is refused and the work does not run.
	 *
	 * @return void
	 */
	public function testAnUnknownOrEmptyUserIsRefusedAndTheWorkDoesNotRun(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$session->expects($this->never())->method('setUser');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn(null);
		$ran = false;
		$work = static function () use (&$ran): void {
			$ran = true;
		};
		$scope = new ActingUserScope(session: $session, users: $users);

		foreach (['ghost', ''] as $uid) {
			try {
				$scope->run(uid: $uid, work: $work);
				$this->fail(message: 'An unknown user must be refused.');
			} catch (RuntimeException $exception) {
				$this->assertSame(expected: 'Unknown acting user.', actual: $exception->getMessage());
			}
		}

		$this->assertFalse(condition: $ran);
	}//end testAnUnknownOrEmptyUserIsRefusedAndTheWorkDoesNotRun()
}//end class
