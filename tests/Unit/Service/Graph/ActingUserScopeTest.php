<?php

/**
 * Unit tests for ActingUserScope.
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
 * @link https://conduction.nl
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Graph;

use OCA\Hermiq\Service\Graph\ActingUserScope;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Work runs as the acting user, and the session user that was there before comes back afterwards.
 *
 * @covers \OCA\Hermiq\Service\Graph\ActingUserScope
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
 */
final class ActingUserScopeTest extends TestCase {

	/**
	 * A user with this uid.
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
	 * A session that records every user set on it, starting with this one.
	 *
	 * @param IUser|null        $start The user signed in at the start.
	 * @param array<int, mixed> $log   Receives each user set, in order.
	 *
	 * @return IUserSession
	 */
	private function session(?IUser $start, array &$log): IUserSession {
		$current = $start;
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(static function () use (&$current): ?IUser {
			return $current;
		});
		$session->method('setUser')->willReturnCallback(static function (?IUser $user) use (&$current, &$log): void {
			$current = $user;
			$log[]   = $user?->getUID();
		});
		return $session;
	}//end session()

	/**
	 * The work runs as the user and the prior user is restored.
	 *
	 * @return void
	 */
	public function testTheWorkRunsAsTheUserAndThePriorUserIsRestored(): void {
		$log     = [];
		$session = $this->session($this->user('prior'), $log);
		$users   = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($this->user('alice'));

		$seen   = null;
		$result = (new ActingUserScope($session, $users))->run('alice', static function () use ($session, &$seen): string {
			$seen = $session->getUser()?->getUID();
			return 'done';
		});

		$this->assertSame('done', $result);
		$this->assertSame('alice', $seen);
		$this->assertSame(['alice', 'prior'], $log);
	}

	/**
	 * With nobody signed in before, the session goes back to nobody.
	 *
	 * @return void
	 */
	public function testNobodyIsRestoredWhenNobodyWasSignedIn(): void {
		$log     = [];
		$session = $this->session(null, $log);
		$users   = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->user('alice'));

		(new ActingUserScope($session, $users))->run('alice', static fn (): null => null);

		$this->assertSame(['alice', null], $log);
	}

	/**
	 * The prior user comes back even when the work throws.
	 *
	 * @return void
	 */
	public function testThePriorUserComesBackWhenTheWorkThrows(): void {
		$log     = [];
		$session = $this->session($this->user('prior'), $log);
		$users   = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->user('alice'));

		try {
			(new ActingUserScope($session, $users))->run('alice', static function (): never {
				throw new RuntimeException('boom');
			});
			$this->fail('The work exception must pass through.');
		} catch (RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertSame(['alice', 'prior'], $log);
	}

	/**
	 * When the acting user is already signed in the session is not touched.
	 *
	 * @return void
	 */
	public function testTheSessionIsLeftAloneWhenTheUserIsAlreadySignedIn(): void {
		$log     = [];
		$session = $this->session($this->user('alice'), $log);
		$users   = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');

		$result = (new ActingUserScope($session, $users))->run('alice', static fn (): int => 7);

		$this->assertSame(7, $result);
		$this->assertSame([], $log);
	}

	/**
	 * An unknown or empty user id refuses the work and signs nobody in.
	 *
	 * @return void
	 */
	public function testAnUnknownUserRefusesTheWork(): void {
		foreach (['ghost', ''] as $uid) {
			$log     = [];
			$session = $this->session($this->user('prior'), $log);
			$users   = $this->createMock(IUserManager::class);
			$users->method('get')->willReturn(null);
			$ran = false;

			try {
				(new ActingUserScope($session, $users))->run($uid, static function () use (&$ran): void {
					$ran = true;
				});
				$this->fail('An unknown user must be refused.');
			} catch (RuntimeException $e) {
				$this->assertSame('Unknown acting user.', $e->getMessage());
			}

			$this->assertFalse($ran);
			$this->assertSame([], $log);
		}
	}
}
