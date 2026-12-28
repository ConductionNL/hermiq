<?php

/**
 * Coverage tests for AnalyticsController: an agent id scopes the analytics, and
 * a failing low-ratings read or run comparison answers a logged 500.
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

use OCA\Hermiq\Controller\AnalyticsController;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AnalyticsServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Scoping and failure coverage for the analytics routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\AnalyticsController::class)]
class AnalyticsControllerCoverageTest extends TestCase {

	private AnalyticsServiceInterface&MockObject $analytics;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->analytics = $this->createMock(AnalyticsServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for alice, who may read every agent.
	 *
	 * @return AnalyticsController
	 */
	private function controller(): AnalyticsController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AgentAccessServiceInterface::class);
		$access->method('loadAccessibleAgent')->willReturn(new ObjectEntity());

		return new AnalyticsController($this->createMock(IRequest::class), $this->analytics, $session, $this->logger, $access);
	}//end controller()

	public function testAnAgentIdScopesTheAnalytics(): void {
		$this->analytics->expects($this->once())->method('computeAnalytics')->with('agent-1')->willReturn(['runs' => 3]);

		$response = $this->controller()->index('agent-1');

		$this->assertSame(['runs' => 3], $response->getData());
	}//end testAnAgentIdScopesTheAnalytics()

	public function testAFailingLowRatingsReadIsALogged500(): void {
		$this->analytics->method('latestLowRatings')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq low ratings failed: db down', $this->arrayHasKey('exception'));

		$response = $this->controller()->lowRatings('agent-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not load the low ratings'], $response->getData());
	}//end testAFailingLowRatingsReadIsALogged500()

	public function testAFailingComparisonIsALogged500(): void {
		$this->analytics->method('compareRuns')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq run comparison failed: db down', $this->arrayHasKey('exception'));

		$response = $this->controller()->compare('run-1', 'run-2');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not compare runs'], $response->getData());
	}//end testAFailingComparisonIsALogged500()
}//end class
