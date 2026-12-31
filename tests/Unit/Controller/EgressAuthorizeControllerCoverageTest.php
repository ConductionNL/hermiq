<?php

/**
 * Coverage tests for EgressAuthorizeController's own body read: outside an HTTP
 * request the body is empty, which names no destination and is refused as an
 * invalid request after the token is verified.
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

use OCA\Hermiq\Controller\EgressAuthorizeController;
use OCA\Hermiq\Kernel\Contracts\ForgeEgressPolicyInterface;
use OCA\Hermiq\Kernel\Contracts\GovernedMcpEndpointInterface;
use OCA\Hermiq\Kernel\Contracts\RunTokenServiceInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface;
use OCA\Hermiq\Kernel\Contracts\WebResearchSettingsHandlerInterface;
use OCA\Hermiq\Service\Llm\EgressVerdict;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The real request-body read of the egress authorizer.
 */
#[CoversClass(\OCA\Hermiq\Controller\EgressAuthorizeController::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\EgressVerdict::class)]
class EgressAuthorizeControllerCoverageTest extends TestCase {

	public function testAnEmptyBodyNamesNoDestinationAndIsRefused(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($name === 'Authorization' ? 'Bearer run-token' : ''));
		$tokens = $this->createMock(RunTokenServiceInterface::class);
		$tokens->expects($this->once())->method('verify')->with('run-token')->willReturn(['agentId' => 'agent-1']);
		$guard = $this->createMock(WebResearchEgressGuardInterface::class);
		$guard->expects($this->never())->method($this->anything());

		$controller = new EgressAuthorizeController(
			$request,
			$tokens,
			new EgressVerdict(
				$guard,
				$this->createMock(WebResearchSettingsHandlerInterface::class),
				$this->createMock(GovernedMcpEndpointInterface::class),
				$this->createMock(ForgeEgressPolicyInterface::class)
			),
			$this->createMock(IThrottler::class)
		);
		$response = $controller->authorize();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['error' => 'invalid_request'], $response->getData());
	}//end testAnEmptyBodyNamesNoDestinationAndIsRefused()
}//end class
