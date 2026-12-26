<?php

/**
 * The run endpoint's dispatch runs as the token's user (governed-cli-mcp-transport).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\McpRunImpersonation;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(McpRunImpersonation::class)]
final class McpRunImpersonationTest extends TestCase {

	public function testTheWorkRunsAsTheTokensUserAndThePriorUserIsRestoredEvenOnFailure(): void {
		$prior = $this->createMock(IUser::class);
		$alice = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($alice);

		$set = [];
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($prior);
		$session->method('setUser')->willReturnCallback(
			static function (?IUser $user) use (&$set): void {
				$set[] = $user;
			}
		);

		$impersonation = new McpRunImpersonation(userManager: $users, userSession: $session);
		$response = $impersonation->run(userId: 'alice', work: static fn (): JSONResponse => new JSONResponse(['ok' => true]));
		self::assertSame(['ok' => true], $response->getData());
		self::assertSame([$alice, $prior], $set);

		$set = [];
		try {
			$impersonation->run(
				userId: 'alice',
				work: static function (): JSONResponse {
					throw new RuntimeException('dispatch failed');
				}
			);
			self::fail('The failure must surface.');
		} catch (RuntimeException $e) {
			self::assertSame('dispatch failed', $e->getMessage());
		}

		self::assertSame([$alice, $prior], $set);
	}//end testTheWorkRunsAsTheTokensUserAndThePriorUserIsRestoredEvenOnFailure()

	public function testATokenWhoseUserIsGoneIsRefusedWithoutRunningTheWork(): void {
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');
		$session = $this->createMock(IUserSession::class);
		$session->expects($this->never())->method('setUser');

		$response = (new McpRunImpersonation(userManager: $users, userSession: $session))->run(
			userId: '',
			work: static function (): JSONResponse {
				self::fail('The work must not run.');
			}
		);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['error' => 'run_not_active'], $response->getData());
	}//end testATokenWhoseUserIsGoneIsRefusedWithoutRunningTheWork()
}//end class
