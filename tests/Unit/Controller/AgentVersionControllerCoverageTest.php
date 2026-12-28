<?php

/**
 * Coverage tests for AgentVersionController: a build overview that fails answers a logged 500.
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

use OCA\Hermiq\Controller\AgentVersionController;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AgentVersionServiceInterface;
use OCA\Hermiq\Service\AgentBuildService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of listing an agent's builds.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentVersionController::class)]
class AgentVersionControllerCoverageTest extends TestCase {

	public function testAFailingBuildOverviewIsALogged500(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn($agent);
		$access = $this->createMock(AgentAccessServiceInterface::class);
		$access->method('canUserAccessAgent')->willReturn(true);
		$builds = $this->createMock(AgentBuildService::class);
		$builds->expects($this->once())->method('overview')->with($agent)->willThrowException(new RuntimeException('git down'));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Hermiq agent-build list failed: git down', $this->arrayHasKey('exception'));

		$controller = new AgentVersionController(
			$this->createMock(IRequest::class),
			$objects,
			$this->createMock(AgentVersionServiceInterface::class),
			$session,
			$logger,
			$access,
			$builds
		);
		$response = $controller->builds('agent-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not load the builds'], $response->getData());
	}//end testAFailingBuildOverviewIsALogged500()
}//end class
