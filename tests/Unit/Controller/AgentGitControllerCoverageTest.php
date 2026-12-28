<?php

/**
 * Coverage tests for AgentGitController: a repository is public only when asked for.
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

use OCA\Hermiq\Controller\AgentGitController;
use OCA\Hermiq\Kernel\Contracts\AgentGitServiceInterface;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The repository visibility of publishing an agent to git.
 */
#[CoversClass(\OCA\Hermiq\Controller\AgentGitController::class)]
class AgentGitControllerCoverageTest extends TestCase {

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
	 * A request answering parameters from the map.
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

	public function testAPublicRepositoryIsPublishedPublic(): void {
		$git = $this->createMock(AgentGitServiceInterface::class);
		$git->expects($this->once())->method('publish')->with('agent-1', 'alice', 'acme', 'clerk', 'public', 'cred-1')->willReturn(['url' => 'https://github.com/acme/clerk']);

		$response = (new AgentGitController(
			$this->request(['githubOwner' => 'acme', 'repo' => 'clerk', 'visibility' => 'public', 'credentialId' => 'cred-1']),
			$git,
			$this->session(),
			$this->createMock(LoggerInterface::class)
		))->publish('agent-1');

		$this->assertSame(201, $response->getStatus());
		$this->assertSame(['url' => 'https://github.com/acme/clerk'], $response->getData());
	}//end testAPublicRepositoryIsPublishedPublic()
}//end class
