<?php

/**
 * Unit tests for ActingUserScope.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Service\Graph;

use OCA\Hermiq\Service\Graph\ActingUserScope;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The scope runs work as the acting user and always puts the prior session user back.
 *
 * @covers \OCA\Hermiq\Service\Graph\ActingUserScope
 */
class ActingUserScopeTest extends TestCase {

	/**
	 * The user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $session;

	/**
	 * The user manager.
	 *
	 * @var IUserManager&MockObject
	 */
	private IUserManager $users;

	/**
	 * The scope under test.
	 *
	 * @var ActingUserScope
	 */
	private ActingUserScope $scope;

	/**
	 * Build the scope on mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->session = $this->createMock(IUserSession::class);
		$this->users   = $this->createMock(IUserManager::class);
		$this->scope   = new ActingUserScope(session: $this->session, users: $this->users);
	}//end setUp()

	/**
	 * A user mock with a uid.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser&MockObject
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}//end user()

	/**
	 * When the acting user already is the session user, the work runs without touching the session.
	 *
	 * @return void
	 */
	public function testTheSessionUserRunsTheWorkWithoutAnySwitch(): void {
		$this->session->method('getUser')->willReturn($this->user('anne'));
		$this->session->expects(self::never())->method('setUser');
		$this->users->expects(self::never())->method('get');

		self::assertSame('done', $this->scope->run(uid: 'anne', work: static fn (): string => 'done'));
	}//end testTheSessionUserRunsTheWorkWithoutAnySwitch()

	/**
	 * Another user is impersonated for the work, then the prior user is restored.
	 *
	 * @return void
	 */
	public function testAnotherUserIsImpersonatedAndThePriorUserRestored(): void {
		$prior  = $this->user('anne');
		$acting = $this->user('bram');
		$this->session->method('getUser')->willReturn($prior);
		$this->users->method('get')->with('bram')->willReturn($acting);

		$calls = [];
		$this->session->expects(self::exactly(2))->method('setUser')->willReturnCallback(
			static function (?IUser $user) use (&$calls): void {
				$calls[] = $user;
			}
		);

		$result = $this->scope->run(uid: 'bram', work: static fn (): int => 42);

		self::assertSame(42, $result);
		self::assertSame([$acting, $prior], $calls);
	}//end testAnotherUserIsImpersonatedAndThePriorUserRestored()

	/**
	 * With no session user at all, the session is cleared again afterwards.
	 *
	 * @return void
	 */
	public function testNoPriorUserIsRestoredAsNull(): void {
		$acting = $this->user('bram');
		$this->session->method('getUser')->willReturn(null);
		$this->users->method('get')->willReturn($acting);

		$calls = [];
		$this->session->method('setUser')->willReturnCallback(
			static function (?IUser $user) use (&$calls): void {
				$calls[] = $user;
			}
		);

		$this->scope->run(uid: 'bram', work: static fn (): null => null);

		self::assertSame([$acting, null], $calls);
	}//end testNoPriorUserIsRestoredAsNull()

	/**
	 * The prior user comes back even when the work throws, and the error is not swallowed.
	 *
	 * @return void
	 */
	public function testThePriorUserComesBackWhenTheWorkThrows(): void {
		$prior  = $this->user('anne');
		$acting = $this->user('bram');
		$this->session->method('getUser')->willReturn($prior);
		$this->users->method('get')->willReturn($acting);

		$calls = [];
		$this->session->method('setUser')->willReturnCallback(
			static function (?IUser $user) use (&$calls): void {
				$calls[] = $user;
			}
		);

		try {
			$this->scope->run(
				uid: 'bram',
				work: static function (): never {
					throw new RuntimeException('extraction failed');
				}
			);
			self::fail('The work error should have been rethrown.');
		} catch (RuntimeException $e) {
			self::assertSame('extraction failed', $e->getMessage());
		}

		self::assertSame([$acting, $prior], $calls);
	}//end testThePriorUserComesBackWhenTheWorkThrows()

	/**
	 * An unknown user is refused before the session is touched and the work never runs.
	 *
	 * @return void
	 */
	public function testAnUnknownUserIsRefusedWithoutRunningTheWork(): void {
		$this->session->method('getUser')->willReturn($this->user('anne'));
		$this->users->method('get')->with('ghost')->willReturn(null);
		$this->session->expects(self::never())->method('setUser');

		$ran = false;
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Unknown acting user.');

		try {
			$this->scope->run(
				uid: 'ghost',
				work: static function () use (&$ran): void {
					$ran = true;
				}
			);
		} finally {
			self::assertFalse($ran);
		}
	}//end testAnUnknownUserIsRefusedWithoutRunningTheWork()

	/**
	 * An empty uid never reaches the user manager and is refused.
	 *
	 * @return void
	 */
	public function testAnEmptyUidIsRefusedWithoutAUserLookup(): void {
		$this->session->method('getUser')->willReturn(null);
		$this->users->expects(self::never())->method('get');

		$this->expectException(RuntimeException::class);
		$this->scope->run(uid: '', work: static fn (): string => 'never');
	}//end testAnEmptyUidIsRefusedWithoutAUserLookup()
}//end class
