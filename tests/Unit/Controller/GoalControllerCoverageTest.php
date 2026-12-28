<?php

/**
 * Coverage tests for GoalController: a check that is not a list is set as no check, and an unexpected failure is a logged 500.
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

use OCA\Hermiq\Controller\GoalController;
use OCA\Hermiq\Kernel\Contracts\GoalServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge and failure paths of the session goal routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\GoalController::class)]
class GoalControllerCoverageTest extends TestCase {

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

	public function testACheckThatIsNotAListIsSetAsNoCheck(): void {
		$params = ['statement' => 'Answer every mail', 'check' => 'inbox empty'];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));
		$goals = $this->createMock(GoalServiceInterface::class);
		$goals->expects($this->once())->method('set')->with(
			'sess-1',
			'alice',
			['statement' => 'Answer every mail', 'check' => [], 'intervalMinutes' => 60, 'maxTurns' => 10]
		)->willReturn(['id' => 'goal-1']);

		$response = (new GoalController($request, $goals, $this->session(), $this->createMock(LoggerInterface::class)))->create('sess-1');

		$this->assertSame(['id' => 'goal-1'], $response->getData());
	}//end testACheckThatIsNotAListIsSetAsNoCheck()

	public function testAnUnexpectedFailureIsALogged500(): void {
		$goals = $this->createMock(GoalServiceInterface::class);
		$goals->method('stop')->willThrowException(new RuntimeException('db down', 0));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[hermiq] Goal request failed: db down', $this->arrayHasKey('exception'));

		$response = (new GoalController($this->createMock(IRequest::class), $goals, $this->session(), $logger))->stop('goal-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Something went wrong'], $response->getData());
	}//end testAnUnexpectedFailureIsALogged500()
}//end class
