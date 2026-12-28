<?php

/**
 * Coverage tests for CustomToolController: an anonymous caller is 401 on every
 * route, an administrator lists the organisation's tools, and a failing list or
 * save is a logged 500.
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

use OCA\Hermiq\Controller\CustomToolController;
use OCA\Hermiq\Service\CustomTool\CustomToolInvoker;
use OCA\Hermiq\Service\CustomTool\CustomToolService;
use OCA\OpenRegister\Db\OrganisationMapper;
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
 * Unauthenticated, list and failure coverage for the custom-tool routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\CustomToolController::class)]
#[UsesClass(\OCA\Hermiq\Controller\OrganisationPolicyGate::class)]
class CustomToolControllerCoverageTest extends TestCase {

	private CustomToolService&MockObject $tools;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->tools = $this->createMock(CustomToolService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for an administrator naming org-1, or for nobody.
	 *
	 * @param bool $signedIn Whether an administrator is signed in.
	 *
	 * @return CustomToolController
	 */
	private function controller(bool $signedIn = true): CustomToolController {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($signedIn === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('admin');
		}

		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn(true);
		$params = ['organisation' => 'org-1', 'name' => 'vergunningcheck'];
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));

		return new CustomToolController(
			request: $request,
			customTools: $this->tools,
			userSession: $session,
			groupManager: $groups,
			organisationMapper: $this->createMock(OrganisationMapper::class),
			logger: $this->logger,
			invoker: $this->createMock(CustomToolInvoker::class)
		);
	}//end controller()

	public function testEveryRouteRefusesAnAnonymousCaller(): void {
		$this->tools->expects($this->never())->method($this->anything());
		$controller = $this->controller(false);

		$this->assertSame(401, $controller->index()->getStatus());
		$this->assertSame(401, $controller->create()->getStatus());
		$this->assertSame(401, $controller->update('tool-1')->getStatus());
		$this->assertSame(401, $controller->tryTool('tool-1')->getStatus());
	}//end testEveryRouteRefusesAnAnonymousCaller()

	public function testAnAdministratorListsTheOrganisationsTools(): void {
		$this->tools->expects($this->once())->method('listForOrganisation')->with('org-1')->willReturn([['name' => 'vergunningcheck']]);

		$response = $this->controller()->index();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['tools' => [['name' => 'vergunningcheck']]], $response->getData());
	}//end testAnAdministratorListsTheOrganisationsTools()

	public function testAFailingListIsALogged500(): void {
		$this->tools->method('listForOrganisation')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq custom tool list failed: db down', $this->arrayHasKey('exception'));

		$response = $this->controller()->index();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not load the custom tools'], $response->getData());
	}//end testAFailingListIsALogged500()

	public function testAFailingSaveIsALogged500(): void {
		$this->tools->method('save')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq custom tool save failed: db down', $this->arrayHasKey('exception'));

		$response = $this->controller()->create();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Could not save the custom tool'], $response->getData());
	}//end testAFailingSaveIsALogged500()
}//end class
