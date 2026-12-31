<?php

/**
 * Coverage tests for AgentAvailabilityController: a switch that fails for an unexpected reason is a 500 carrying the message.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\AgentAvailabilityController;
use OCA\Hermiq\Kernel\Contracts\AgentAvailabilityServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unexpected failure of switching an agent on or off.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentAvailabilityController::class)]
class AgentAvailabilityControllerCoverageTest extends TestCase {

	/**
	 * A session with alice signed in.
	 *
	 * @return IUserSession
	 */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * A request answering parameters from the map.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return IRequest
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));
		return $request;
	}//end request()

	public function testAnUnexpectedFailureIsA500(): void {
		$availability = $this->createMock(AgentAvailabilityServiceInterface::class);
		$availability->expects($this->once())->method('switchAgent')->with('agent-1', true, 'back', 'alice')
			->willThrowException(new RuntimeException('db down', 0));

		$response = (new AgentAvailabilityController($this->request(['active' => 'true', 'reason' => 'back']), $availability, $this->session()))
			->update('agent-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'db down'], $response->getData());
	}//end testAnUnexpectedFailureIsA500()
}//end class
