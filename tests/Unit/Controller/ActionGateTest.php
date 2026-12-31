<?php

/**
 * Unit tests for ActionGate.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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
 * @spec openspec/architecture/adr-023-action-authorization.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ActionGate;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * An action-guarded route gets the signed-in user when they may act, and a refusal otherwise.
 *
 * @covers \OCA\Hermiq\Controller\ActionGate
 *
 * @spec openspec/architecture/adr-023-action-authorization.md
 */
final class ActionGateTest extends TestCase {

	/**
	 * A session with this user, or nobody.
	 *
	 * @param IUser|null $user The signed-in user.
	 *
	 * @return IUserSession
	 */
	private function session(?IUser $user): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * Nobody signed in is refused with 401 and the action is never asked about.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsUnauthenticated(): void {
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->expects($this->never())->method('requireAction');

		$result = (new ActionGate($this->session(null), $auth))->authorise('agent.run');

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $result->getStatus());
		$this->assertSame(['error' => 'Unauthenticated'], $result->getData());
	}

	/**
	 * A user the action service refuses gets 403 with the service's message.
	 *
	 * @return void
	 */
	public function testAForbiddenUserGetsTheServicesMessage(): void {
		$user = $this->createMock(IUser::class);
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('requireAction')->willThrowException(new OCSForbiddenException('No access to agent.run'));

		$result = (new ActionGate($this->session($user), $auth))->authorise('agent.run');

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(Http::STATUS_FORBIDDEN, $result->getStatus());
		$this->assertSame(['error' => 'No access to agent.run'], $result->getData());
	}

	/**
	 * An allowed user comes back, and the service was asked about this user and action.
	 *
	 * @return void
	 */
	public function testAnAllowedUserIsReturned(): void {
		$user = $this->createMock(IUser::class);
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->expects($this->once())->method('requireAction')->with($user, 'agent.run');

		$result = (new ActionGate($this->session($user), $auth))->authorise('agent.run');

		$this->assertSame($user, $result);
	}
}
