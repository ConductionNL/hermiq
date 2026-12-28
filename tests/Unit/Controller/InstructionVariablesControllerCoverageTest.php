<?php

/**
 * Coverage tests for InstructionVariablesController: a prompt that is not text previews as no prompt, and an unexpected failure is a logged 500.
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

use OCA\Hermiq\Controller\InstructionVariablesController;
use OCA\Hermiq\Kernel\Contracts\InstructionVariablesServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Edge and failure paths of the instruction-variables routes.
 */
#[CoversClass(\OCA\Hermiq\Controller\InstructionVariablesController::class)]
class InstructionVariablesControllerCoverageTest extends TestCase {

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

	/**
	 * A request whose parameters come from the map.
	 *
	 * @param array<string, mixed> $params The parameters.
	 *
	 * @return IRequest
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));
		return $request;
	}//end request()

	public function testANonTextPromptPreviewsAsNoPrompt(): void {
		$variables = $this->createMock(InstructionVariablesServiceInterface::class);
		$variables->expects($this->once())->method('preview')->with('agent-1', 'alice', null, null, [])->willReturn(['variables' => []]);

		$response = (new InstructionVariablesController($this->request(['prompt' => 7]), $variables, $this->session(), $this->createMock(LoggerInterface::class)))
			->preview('agent-1');

		$this->assertSame(['variables' => []], $response->getData());
	}//end testANonTextPromptPreviewsAsNoPrompt()

	public function testAnUnexpectedFailureIsALogged500(): void {
		$variables = $this->createMock(InstructionVariablesServiceInterface::class);
		$variables->method('preview')->willThrowException(new RuntimeException('db down', 0));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[hermiq] Instruction variables failed: db down', $this->arrayHasKey('exception'));

		$response = (new InstructionVariablesController($this->request([]), $variables, $this->session(), $logger))->preview('agent-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Something went wrong'], $response->getData());
	}//end testAnUnexpectedFailureIsALogged500()
}//end class
