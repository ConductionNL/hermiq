<?php

/**
 * Coverage tests for ComplianceController: an anonymous caller is refused before
 * any export or factsheet is produced.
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

use OCA\Hermiq\Controller\ComplianceController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ComplianceServiceInterface;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The unauthenticated refusals of the compliance routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\ComplianceController::class)]
class ComplianceControllerCoverageTest extends TestCase {

	public function testAnAnonymousCallerGetsNeitherExportNorFactsheet(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$compliance = $this->createMock(ComplianceServiceInterface::class);
		$compliance->expects($this->never())->method($this->anything());
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->expects($this->never())->method('requireAction');

		$controller = new ComplianceController(
			$this->createMock(IRequest::class),
			$compliance,
			$session,
			$auth,
			$this->createMock(OrganisationMapper::class),
			$this->createMock(LoggerInterface::class)
		);

		$this->assertSame(401, $controller->export()->getStatus());
		$this->assertSame(401, $controller->factsheet('agent-1')->getStatus());
	}//end testAnAnonymousCallerGetsNeitherExportNorFactsheet()
}//end class
