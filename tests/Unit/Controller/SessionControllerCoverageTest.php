<?php

/**
 * Coverage tests for SessionController's link-removal failures and its lookups
 * that read a failing OpenRegister read as "not found".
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

use OCA\Hermiq\Controller\SessionController;
use OCA\Hermiq\Kernel\Contracts\EngineInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\Chat\SessionCollaborators;
use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\Hermiq\Service\Chat\SessionPendingApprovals;
use OCA\Hermiq\Service\Chat\SessionSubject;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\Hermiq\Service\Talk\TalkSessionRoom;
use OCA\OpenRegister\Service\ObjectService;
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
 * Failure-path coverage for the session controller.
 */
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionReadAccess::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSharedViews::class)]
#[CoversClass(\OCA\Hermiq\Controller\SessionController::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionReadAccess::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionCollaborators::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSubject::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\ConversationParticipation::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionArchive::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionBulk::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionProjects::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSerializer::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionResponses::class)]
class SessionControllerCoverageTest extends TestCase {

	private ObjectService&MockObject $objectService;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh OpenRegister and logger mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The controller for the given caller and request parameters.
	 *
	 * @param string|null $uid    The signed-in user, or null.
	 * @param array<string, mixed> $params The request parameters.
	 * @param SessionShareServiceInterface|null $shares The share service.
	 *
	 * @return SessionController
	 */
	private function controller(?string $uid, array $params = [], ?SessionShareServiceInterface $shares = null): SessionController {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default));

		return new SessionController(
			request: $request,
			engine: $this->createMock(EngineInterface::class),
			objectService: $this->objectService,
			userSession: $session,
			logger: $this->logger,
			collaborators: new SessionCollaborators(
				sessionRoom: $this->createMock(TalkSessionRoom::class),
				agentAccess: $this->createMock(AgentAccessService::class),
				subject: new SessionSubject(objectService: $this->objectService),
				pendingApprovals: $this->createMock(SessionPendingApprovals::class),
				links: $this->createMock(SessionLinks::class)
			),
			participation: new ConversationParticipation(),
			shares: $shares
		);
	}//end controller()

	public function testRemovingALinkUnauthenticatedIs401(): void {
		$this->objectService->expects($this->never())->method('find');
		$this->logger->expects($this->once())->method('error')->with(
			'[SessionController] Could not remove a session link',
			['session' => 's-1', 'error' => 'Authentication required']
		);

		$response = $this->controller(null)->removeLink('s-1');

		$this->assertSame(401, $response->getStatus());
		$this->assertSame('Failed to remove the link', $response->getData()['error']);
	}//end testRemovingALinkUnauthenticatedIs401()

	public function testAFailingReadWhileRemovingALinkIs500(): void {
		$this->objectService->method('find')->willThrowException(new RuntimeException('db down'));

		$response = $this->controller('alice', ['type' => 'file', 'id' => '1'])->removeLink('s-1');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame('db down', $response->getData()['message']);
	}//end testAFailingReadWhileRemovingALinkIs500()

	public function testABulkActionOnAnUnreadableSessionIsNotFound(): void {
		$this->objectService->method('find')->willThrowException(new RuntimeException('db down'));
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller('alice', ['action' => 'archive', 'uuids' => ['s-1']])->bulk();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([['uuid' => 's-1', 'status' => 'not_found']], $response->getData()['results']);
	}//end testABulkActionOnAnUnreadableSessionIsNotFound()

	public function testAShareLookupThatFailsFallsBackToTheOwnerPath(): void {
		$shares = $this->createMock(SessionShareServiceInterface::class);
		$shares->expects($this->never())->method('shareFor');
		$calls = [];
		$this->objectService->method('find')->willReturnCallback(
			static function (mixed ...$args) use (&$calls) {
				$calls[] = $args[2];
				if ($args[2] === false) {
					throw new RuntimeException('unchecked read failed');
				}

				return null;
			}
		);

		$response = $this->controller('alice', [], $shares)->show('s-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame([false, true], $calls, 'the unchecked read first, then the owner read');
	}//end testAShareLookupThatFailsFallsBackToTheOwnerPath()
}//end class
