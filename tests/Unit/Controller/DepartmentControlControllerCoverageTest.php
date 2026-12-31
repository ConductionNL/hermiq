<?php

/**
 * Coverage tests for DepartmentControlController's failure paths: a switch,
 * overview or evidence read that throws answers a logged 500.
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

use OCA\Hermiq\Controller\DepartmentControlController;
use OCA\Hermiq\Service\DepartmentEvidence;
use OCA\Hermiq\Service\DepartmentSwitch;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure-path coverage for the department switch routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\DepartmentControlController::class)]
#[UsesClass(\OCA\Hermiq\Service\DepartmentSwitch::class)]
#[UsesClass(\OCA\Hermiq\Service\DepartmentEvidence::class)]
class DepartmentControlControllerCoverageTest extends TestCase {

	private ObjectService&MockObject $objectService;
	private AuditTrailMapper&MockObject $auditTrail;
	private LoggerInterface&MockObject $logger;

	/**
	 * One marked department, sociaal-domein.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$department = new ObjectEntity();
		$department->setUuid('d2');
		$department->setObject(['group' => 'sociaal-domein', 'aiOff' => false]);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->method('findAll')->willReturn([$department]);
		$this->auditTrail = $this->createMock(AuditTrailMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for administrator jan.
	 *
	 * @return DepartmentControlController
	 */
	private function controller(): DepartmentControlController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('jan');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(true);
		$switch = new DepartmentSwitch(objectService: $this->objectService, logger: $this->createMock(LoggerInterface::class), auditTrailMapper: $this->auditTrail);

		return new DepartmentControlController(
			request: $this->createMock(IRequest::class),
			departments: $switch,
			userSession: $session,
			groupManager: $groups,
			logger: $this->logger,
			evidence: new DepartmentEvidence(
				departments: $switch,
				objectService: $this->objectService,
				auditTrailMapper: $this->auditTrail,
				logger: $this->createMock(LoggerInterface::class)
			)
		);
	}//end controller()

	/**
	 * Expect one logged error with the fragment.
	 *
	 * @param string $message The full message.
	 *
	 * @return void
	 */
	private function expectLoggedError(string $message): void {
		$this->logger->expects($this->once())->method('error')->with($message, $this->arrayHasKey('exception'));
	}//end expectLoggedError()

	public function testAFailingSwitchIsALogged500(): void {
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('db down'));
		$this->expectLoggedError('Hermiq department switch failed: db down');

		$response = $this->controller()->toggle('sociaal-domein');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Switch failed'], $response->getData());
	}//end testAFailingSwitchIsALogged500()

	public function testAFailingOverviewIsALogged500(): void {
		$this->auditTrail->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->expectLoggedError('Hermiq department list failed: db down');

		$response = $this->controller()->index();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not load the departments'], $response->getData());
	}//end testAFailingOverviewIsALogged500()

	public function testFailingEvidenceIsALogged500(): void {
		$this->auditTrail->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->expectLoggedError('Hermiq department evidence failed: db down');

		$response = $this->controller()->evidence('sociaal-domein');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not produce the evidence'], $response->getData());
	}//end testFailingEvidenceIsALogged500()
}//end class
