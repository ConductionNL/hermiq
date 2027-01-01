<?php

/**
 * Coverage tests for AgentDraftController: a draft that is not text is checked as empty, and a failing check is a logged 500.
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

use OCA\Hermiq\Controller\AgentDraftController;
use OCA\Hermiq\Kernel\Contracts\AgentDraftServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge and failure paths of checking an agent draft.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentDraftController::class)]
class AgentDraftControllerCoverageTest extends TestCase {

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

	public function testANonTextDraftIsCheckedAsEmpty(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn(['not', 'text']);
		$drafts = $this->createMock(AgentDraftServiceInterface::class);
		$drafts->expects($this->once())->method('check')->with('', 'alice')->willReturn(['problems' => []]);

		$response = (new AgentDraftController($request, $drafts, $this->session(), $this->createMock(LoggerInterface::class)))->check();

		$this->assertSame(['problems' => []], $response->getData());
	}//end testANonTextDraftIsCheckedAsEmpty()

	public function testAFailingCheckIsALogged500(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn('name: x');
		$drafts = $this->createMock(AgentDraftServiceInterface::class);
		$drafts->method('check')->willThrowException(new RuntimeException('parser down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[hermiq] Agent draft check failed: parser down', $this->arrayHasKey('exception'));

		$response = (new AgentDraftController($request, $drafts, $this->session(), $logger))->check();

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'The draft could not be checked'], $response->getData());
	}//end testAFailingCheckIsALogged500()
}//end class
