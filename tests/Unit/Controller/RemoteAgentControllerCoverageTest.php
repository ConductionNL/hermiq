<?php

/**
 * Coverage tests for RemoteAgentController: listing and deleting remote agents.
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

use OCA\Hermiq\Controller\RemoteAgentController;
use OCA\Hermiq\Service\RemoteAgent\RemoteAgentService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The list and delete routes for remote agents.
 */
#[CoversClass(\OCA\Hermiq\Controller\RemoteAgentController::class)]
class RemoteAgentControllerCoverageTest extends TestCase {

	public function testTheListAnswersEveryRemoteAgent(): void {
		$agents = $this->createMock(RemoteAgentService::class);
		$agents->method('list')->willReturn([['id' => 'ra-1']]);

		$response = (new RemoteAgentController($this->createMock(IRequest::class), $agents))->index();

		$this->assertSame(['results' => [['id' => 'ra-1']]], $response->getData());
	}//end testTheListAnswersEveryRemoteAgent()

	public function testDeletingAKnownAgentAnswersEmpty(): void {
		$agents = $this->createMock(RemoteAgentService::class);
		$agents->expects($this->once())->method('delete')->with('ra-1')->willReturn(true);

		$response = (new RemoteAgentController($this->createMock(IRequest::class), $agents))->destroy('ra-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([], $response->getData());
	}//end testDeletingAKnownAgentAnswersEmpty()

	public function testDeletingAnUnknownAgentIsNotFound(): void {
		$agents = $this->createMock(RemoteAgentService::class);
		$agents->method('delete')->willReturn(false);

		$response = (new RemoteAgentController($this->createMock(IRequest::class), $agents))->destroy('ra-9');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['message' => 'Remote agent not found'], $response->getData());
	}//end testDeletingAnUnknownAgentIsNotFound()
}//end class
