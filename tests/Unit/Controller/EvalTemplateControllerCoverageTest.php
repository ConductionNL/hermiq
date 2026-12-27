<?php

/**
 * Coverage tests for EvalTemplateController: a copy that fails unexpectedly answers a logged 500.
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

use OCA\Hermiq\Controller\EvalTemplateController;
use OCA\Hermiq\Service\Eval\EvalTemplateCopier;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Failure path of copying an eval template.
 */
#[CoversClass(\OCA\Hermiq\Controller\EvalTemplateController::class)]
class EvalTemplateControllerCoverageTest extends TestCase {

	public function testAFailingCopyIsALogged500(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn('agent-1');
		$copier = $this->createMock(EvalTemplateCopier::class);
		$copier->expects($this->once())->method('copyForOwner')->with('ds-1', 'agent-1', 'alice')
			->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Hermiq eval template copy failed: db down', $this->arrayHasKey('exception'));

		$response = (new EvalTemplateController($request, $session, $copier, $logger))->use('ds-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'The test set could not be copied'], $response->getData());
	}//end testAFailingCopyIsALogged500()
}//end class
