<?php

/**
 * Unit tests for SessionController's failure answers and fallbacks.
 *
 * The other SessionController tests cover the happy paths, the ownership
 * guards and the golden fixtures for create/delete/messages. This file pins
 * what index/show/update/restore answer when OpenRegister throws (500 with the
 * fixed error body and the failure logged), that update and restore answer 404
 * for a missing session, that restore clears a non-array metadata value, and
 * that a turn's provenance record is rendered into sentences when the
 * provenance writer is wired.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SessionController;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\Chat\SessionCollaborators;
use OCA\Hermiq\Service\Chat\SessionPendingApprovals;
use OCA\Hermiq\Service\Chat\SessionSubject;
use OCA\Hermiq\Service\Engine\AnswerProvenanceWriter;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Talk\TalkSessionRoom;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Failure answers and fallbacks of SessionController.
 *
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionReadAccess::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSharedViews::class)]
#[CoversClass(\OCA\Hermiq\Controller\SessionController::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionReadAccess::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionCollaborators::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSubject::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\ConversationParticipation::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\AnswerProvenanceWriter::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionLinks::class)]
#[UsesClass(\OCA\Hermiq\Service\SessionShareService::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionArchive::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionBulk::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionProjects::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionResponses::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSerializer::class)]
final class SessionControllerUncoveredPathsTest extends TestCase {

	/**
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * @var SessionPendingApprovals&MockObject
	 */
	private SessionPendingApprovals $pendingApprovals;

	/**
	 * Set up the shared mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->pendingApprovals = $this->createMock(SessionPendingApprovals::class);
	}//end setUp()

	/**
	 * The controller acting as alice with the given request params.
	 *
	 * @param array<string, mixed> $params The request params.
	 * @param AnswerProvenanceWriter|null $provenanceWriter The provenance writer, if wired.
	 *
	 * @return SessionController
	 */
	private function controller(array $params = [], ?AnswerProvenanceWriter $provenanceWriter = null): SessionController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getPathInfo')->willReturn('/apps/hermiq/api/sessions');

		return new SessionController(
			request: $request,
			engine: $this->createMock(Engine::class),
			objectService: $this->objectService,
			userSession: $userSession,
			logger: $this->logger,
			collaborators: new SessionCollaborators(
				sessionRoom: $this->createMock(TalkSessionRoom::class),
				agentAccess: $this->createMock(AgentAccessService::class),
				subject: new SessionSubject(objectService: $this->objectService),
				pendingApprovals: $this->pendingApprovals
			),
			provenanceWriter: $provenanceWriter
		);
	}//end controller()

	/**
	 * A stored session object.
	 *
	 * @param string $uuid The uuid.
	 * @param array<string, mixed> $data The payload.
	 *
	 * @return ObjectEntity
	 */
	private function session(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}//end session()

	/**
	 * Expect exactly one error log line with the given message and error text.
	 *
	 * @param string $message The expected log message.
	 * @param string $error The expected exception message in the context.
	 *
	 * @return void
	 */
	private function expectErrorLogged(string $message, string $error): void {
		$this->logger->expects(self::once())
			->method('error')
			->with(
				$message,
				self::callback(static fn (array $ctx): bool => ($ctx['error'] ?? null) === $error)
			);
	}//end expectErrorLogged()

	/**
	 * index() answers 500 and logs when the session read throws.
	 *
	 * @return void
	 */
	public function testIndexReadFailureIsServerError(): void {
		$this->objectService->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->expectErrorLogged('[SessionController] Failed to list conversations', 'db down');

		$response = $this->controller()->index();

		self::assertSame(500, $response->getStatus());
		self::assertSame(['error' => 'Failed to fetch conversations', 'message' => 'db down'], $response->getData());
	}//end testIndexReadFailureIsServerError()

	/**
	 * show() answers 500 and logs when the session lookup throws.
	 *
	 * @return void
	 */
	public function testShowLookupFailureIsServerError(): void {
		$this->objectService->expects(self::once())
			->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
					'id' => 's-1',
				]))
			->willThrowException(new RuntimeException('lookup broke'));
		$this->expectErrorLogged('[SessionController] Failed to get conversation', 'lookup broke');

		$response = $this->controller()->show('s-1');

		self::assertSame(500, $response->getStatus());
		self::assertSame(['error' => 'Failed to fetch conversation', 'message' => 'lookup broke'], $response->getData());
	}//end testShowLookupFailureIsServerError()

	/**
	 * update() answers 404 for a missing session and never saves.
	 *
	 * @return void
	 */
	public function testUpdateMissingSessionIsNotFound(): void {
		$this->objectService->method('find')->willReturn(null);
		$this->objectService->expects(self::never())->method('saveObject');

		$response = $this->controller(['title' => 'New'])->update('s-missing');

		self::assertSame(404, $response->getStatus());
		self::assertSame('Conversation not found', $response->getData()['error']);
	}//end testUpdateMissingSessionIsNotFound()

	/**
	 * update() answers 500 and logs when the save throws.
	 *
	 * @return void
	 */
	public function testUpdateSaveFailureIsServerError(): void {
		$this->objectService->method('find')->willReturn($this->session('s-1', ['userId' => 'alice', 'title' => 'Old']));
		$this->objectService->expects(self::once())
			->method('saveObject')
			->willThrowException(new RuntimeException('save broke'));
		$this->expectErrorLogged('[SessionController] Failed to update conversation', 'save broke');

		$response = $this->controller(['title' => 'New'])->update('s-1');

		self::assertSame(500, $response->getStatus());
		self::assertSame(['error' => 'Failed to update conversation', 'message' => 'save broke'], $response->getData());
	}//end testUpdateSaveFailureIsServerError()

	/**
	 * restore() answers 404 for a missing session and never saves.
	 *
	 * @return void
	 */
	public function testRestoreMissingSessionIsNotFound(): void {
		$this->objectService->method('find')->willReturn(null);
		$this->objectService->expects(self::never())->method('saveObject');

		$response = $this->controller()->restore('s-missing');

		self::assertSame(404, $response->getStatus());
		self::assertSame('Conversation not found', $response->getData()['error']);
	}//end testRestoreMissingSessionIsNotFound()

	/**
	 * restore() replaces a non-array metadata value with null when saving.
	 *
	 * @return void
	 */
	public function testRestoreClearsNonArrayMetadata(): void {
		$this->objectService->method('find')->willReturn($this->session('s-1', ['userId' => 'alice', 'metadata' => 'garbage']));
		$this->objectService->expects(self::once())
			->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
					'object' => self::callback(static fn (array $object): bool => array_key_exists('metadata', $object) && $object['metadata'] === null && $object['userId'] === 'alice'),
					'extend' => self::anything(),
					'register' => 'hermiq',
					'schema' => 'agentsession',
					'uuid' => 's-1',
				]))
			->willReturnCallback(fn (array $object): ObjectEntity => $this->session('s-1', $object));

		$response = $this->controller()->restore('s-1');

		self::assertSame(200, $response->getStatus());
		self::assertNull($response->getData()['metadata']);
		self::assertNull($response->getData()['deletedAt']);
	}//end testRestoreClearsNonArrayMetadata()

	/**
	 * restore() answers 500 and logs when the save throws.
	 *
	 * @return void
	 */
	public function testRestoreSaveFailureIsServerError(): void {
		$this->objectService->method('find')->willReturn(
			$this->session('s-1', ['userId' => 'alice', 'metadata' => ['deletedAt' => '2026-11-01', 'deletedBy' => 'alice']])
		);
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('save broke'));
		$this->expectErrorLogged('[SessionController] Failed to restore conversation', 'save broke');

		$response = $this->controller()->restore('s-1');

		self::assertSame(500, $response->getStatus());
		self::assertSame(['error' => 'Failed to restore conversation', 'message' => 'save broke'], $response->getData());
	}//end testRestoreSaveFailureIsServerError()

	/**
	 * messages() renders each turn's provenance record into sentences when the writer is wired.
	 *
	 * @return void
	 */
	public function testMessagesRenderProvenanceSentences(): void {
		$this->objectService->method('find')->willReturn($this->session('s-1', ['userId' => 'alice']));
		$turn = $this->session('t-1', ['sessionId' => 's-1', 'role' => 'assistant', 'content' => 'Hi', 'provenance' => ['steps' => []]]);
		$this->objectService->method('findAll')->willReturn([$turn]);
		$this->objectService->method('searchObjectsPaginated')->willReturn(['total' => 1]);
		$this->pendingApprovals->method('forSession')->willReturn([]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		$response = $this->controller([], new AnswerProvenanceWriter(l10n: $l10n))->messages('s-1');

		self::assertSame(200, $response->getStatus());
		$result = $response->getData()['results'][0];
		self::assertSame(['steps' => []], $result['provenance']);
		self::assertSame(
			[
				'Which model answered was not recorded.',
				'No documents were used.',
				'No tools were called.',
				'You decide what to do with this answer.',
			],
			$result['provenanceAccount']
		);
	}//end testMessagesRenderProvenanceSentences()

	/**
	 * messages() says which answer the answer cache served, without exposing the entry.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-an-exact-repeat-within-one-organisation-gets-the-stored-answer-req-acache-002
	 */
	public function testMessagesSayWhichAnswerTheCacheServed(): void {
		$this->objectService->method('find')->willReturn($this->session('s-1', ['userId' => 'alice']));
		$this->objectService->method('findAll')->willReturn(
			[
				$this->session('t-1', ['sessionId' => 's-1', 'role' => 'user', 'content' => 'Wanneer?']),
				$this->session('t-2', ['sessionId' => 's-1', 'role' => 'assistant', 'content' => 'Op maandag.', 'answerCache' => ['layer' => 'exact', 'entryId' => 'entry-7']]),
				$this->session('t-3', ['sessionId' => 's-1', 'role' => 'assistant', 'content' => 'Op dinsdag.', 'answerCache' => ['layer' => 'exact', 'entryId' => '']]),
			]
		);
		$this->objectService->method('searchObjectsPaginated')->willReturn(['total' => 3]);
		$this->pendingApprovals->method('forSession')->willReturn([]);

		$results = $this->controller([])->messages('s-1')->getData()['results'];

		self::assertSame([false, true, false], array_column($results, 'fromCache'));
		self::assertArrayNotHasKey('answerCache', $results[1]);
	}//end testMessagesSayWhichAnswerTheCacheServed()

	/**
	 * messages() returns the scope each answer was given, and null on a turn without one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-each-answer-records-the-scope-it-was-given-req-rscope-004
	 */
	public function testMessagesReturnTheRetrievalScope(): void {
		$scope = ['fileFilters' => null, 'validated' => true, 'floor' => 0.55, 'passed' => 0, 'bestSimilarity' => 0.41, 'abstained' => true];
		$this->objectService->method('find')->willReturn($this->session('s-1', ['userId' => 'alice']));
		$this->objectService->method('findAll')->willReturn(
			[
				$this->session('t-1', ['sessionId' => 's-1', 'role' => 'assistant', 'content' => 'Nee', 'retrievalScope' => $scope]),
				$this->session('t-2', ['sessionId' => 's-1', 'role' => 'user', 'content' => 'Vraag']),
			]
		);
		$this->objectService->method('searchObjectsPaginated')->willReturn(['total' => 2]);
		$this->pendingApprovals->method('forSession')->willReturn([]);

		$response = $this->controller()->messages('s-1');

		self::assertSame(200, $response->getStatus());
		$results = $response->getData()['results'];
		self::assertSame($scope, $results[0]['retrievalScope']);
		self::assertNull($results[1]['retrievalScope']);
	}//end testMessagesReturnTheRetrievalScope()
	/**
	 * OpenRegister may answer an unknown id with DoesNotExistException instead of null;
	 * every session route reads that as 404, never as a server error.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function testANotFoundExceptionFromOpenRegisterIsNotFound(): void {
		$this->objectService->method('find')->willThrowException(new DoesNotExistException('s-gone not found in any magic table'));
		$this->objectService->expects(self::never())->method('saveObject');

		$controller = $this->controller(params: ['title' => 'New']);
		foreach (['show', 'messages', 'update', 'destroy', 'restore', 'destroyPermanent', 'removeLink'] as $route) {
			$response = $controller->$route('s-gone');
			self::assertSame(expected: 404, actual: $response->getStatus(), message: $route);
		}
	}//end testANotFoundExceptionFromOpenRegisterIsNotFound()

}//end class
