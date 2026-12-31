<?php

/**
 * Coverage tests for SkillMaturityController: a failing qualify or L4 attestation answers a logged 500.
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

use OCA\Hermiq\Controller\SkillMaturityController;
use OCA\Hermiq\Kernel\Contracts\ActionAuthServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillMaturityServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SkillServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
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
 * Failure paths of the skill maturity routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\SkillMaturityController::class)]
#[UsesClass(\OCA\Hermiq\Controller\SkillOwnership::class)]
class SkillMaturityControllerCoverageTest extends TestCase {

	private SkillMaturityServiceInterface&MockObject $maturity;
	private LoggerInterface&MockObject $logger;

	/**
	 * The controller for alice, who owns skill-1 and may attest.
	 *
	 * @return SkillMaturityController
	 */
	private function controller(): SkillMaturityController {
		$this->maturity = $this->createMock(SkillMaturityServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$skill = new ObjectEntity();
		$skill->setUuid('skill-1');
		$skill->setOwner('alice');
		$skills = $this->createMock(SkillServiceInterface::class);
		$skills->method('getSkill')->willReturn($skill);
		$custody = $this->createMock(SeedCustodyServiceInterface::class);
		$custody->method('actsAsOwner')->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new SkillMaturityController(
			$this->createMock(IRequest::class),
			$skills,
			$this->maturity,
			$this->createMock(ActionAuthServiceInterface::class),
			$custody,
			$session,
			$this->logger
		);
	}//end controller()

	public function testAFailingQualifyIsALogged500(): void {
		$controller = $this->controller();
		$this->maturity->method('qualify')->willThrowException(new RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq skill qualify failed: boom', $this->arrayHasKey('exception'));

		$response = $controller->qualify('skill-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Qualify failed'], $response->getData());
	}//end testAFailingQualifyIsALogged500()

	public function testAFailingAttestationIsALogged500(): void {
		$controller = $this->controller();
		$this->maturity->method('attestL4')->willThrowException(new RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error')->with('Hermiq skill attest-l4 failed: boom', $this->arrayHasKey('exception'));

		$response = $controller->attestL4('skill-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Attest failed'], $response->getData());
	}//end testAFailingAttestationIsALogged500()
}//end class
