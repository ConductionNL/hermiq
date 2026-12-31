<?php

/**
 * Unit tests for ChatController (agent-engine-port).
 *
 * Exercises the ported chat surface against the in-app Engine + ObjectService:
 * message validation, conversation resolution, the gate-7 ownership guards
 * (403 on a foreign conversation, engine never invoked), the payload-level
 * archive marker written by clearHistory, feedback create/update against the
 * hermiq `feedback` schema, and org-scoped stats via paginated totals.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatController;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\RunStepBus;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\ToolAccessRequestService;
use OCA\Hermiq\Tests\Support\EngineTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the agent-engine-port ChatController.
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
 */
class ChatControllerTest extends TestCase {

	/**
	 * Mock request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest $request;

	/**
	 * Mock engine facade.
	 *
	 * @var Engine&MockObject
	 */
	private Engine $engine;

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock user session (alice by default).
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $userSession;

	/**
	 * Mock logger (settable expectations per test — log-level assertions).
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Wire fresh mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->engine = $this->createMock(Engine::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->logger = $this->createMock(LoggerInterface::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

	}//end setUp()

	/**
	 * Build the controller wired to the current mocks.
	 *
	 * @return ChatController
	 */
	private function controller(?\OCA\Hermiq\Service\Literacy\LiteracyRequirement $literacy = null): ChatController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);

		// ⚠️ NAMED arguments, not positional. The three collaborators below were
		// inserted in the MIDDLE of the constructor, and with positional
		// arguments the logger silently slid into the `$runStepBus` slot — the
		// suite failed with "must be of type RunStepBus, MockObject_Logger
		// given", which is the loud version. The quiet version is an argument
		// that happens to satisfy the next parameter's type.
		return new ChatController(
			request: $this->request,
			engine: $this->engine,
			objectService: $this->objectService,
			userSession: $this->userSession,
			l10n: $l10n,
			runStepBus: $this->createMock(RunStepBus::class),
			providerFactory: $this->createMock(ProviderFactory::class),
			accessRequests: $this->createMock(ToolAccessRequestService::class),
			logger: $this->logger,
			literacy: $literacy
		);

	}//end controller()

	/**
	 * Stub request params via getParam(key, default).
	 *
	 * @param array<string,mixed> $params The parameter map.
	 *
	 * @return void
	 */
	private function stubParams(array $params): void {
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, mixed $default = null) use ($params): mixed {
				return ($params[$key] ?? $default);
			}
		);

	}//end stubParams()

	/**
	 * Build an ObjectEntity fixture.
	 *
	 * @param string $uuid The object UUID.
	 * @param array<string,mixed> $payload The object payload.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * An empty message is a 400 and never reaches the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageRequiresMessage(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => '']);
		$this->engine->expects($this->never())->method('processMessage');

		$response = $this->controller()->sendMessage();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Missing message', $response->getData()['error']);

	}//end testSendMessageRequiresMessage()

	/**
	 * A nonexistent conversation is a 404 and never reaches the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageUnknownConversationIsNotFound(): void {
		$this->stubParams(['conversation' => 'ghost', 'message' => 'hi']);
		$this->objectService->method('find')->willReturn(null);
		$this->engine->expects($this->never())->method('processMessage');

		$response = $this->controller()->sendMessage();

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('Conversation not found', $response->getData()['error']);

	}//end testSendMessageUnknownConversationIsNotFound()

	/**
	 * OpenRegister throws DoesNotExistException for an id it cannot find or the
	 * caller may not read (a shared session's recipient): that is a 404 too, not
	 * the 500 "Failed to process message" it used to be.
	 *
	 * @return void
	 */
	public function testSendMessageConversationLookupThatThrowsNotFoundIsNotFound(): void {
		$this->stubParams(['conversation' => 'ghost', 'message' => 'hi']);
		$this->objectService->method('find')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('Object with identifier ghost not found'));
		$this->engine->expects($this->never())->method('processMessage');

		$response = $this->controller()->sendMessage();

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('Conversation not found', $response->getData()['error']);

	}//end testSendMessageConversationLookupThatThrowsNotFoundIsNotFound()

	/**
	 * Gate-7 IDOR guard: another user's conversation is a 403 and the engine
	 * is never invoked.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageForeignConversationIsForbidden(): void {
		$this->stubParams(['conversation' => 'conv-bob', 'message' => 'hi']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-bob', ['userId' => 'bob', 'agentId' => 'agent-1'])
		);
		$this->engine->expects($this->never())->method('processMessage');

		$response = $this->controller()->sendMessage();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('Access denied', $response->getData()['error']);

	}//end testSendMessageForeignConversationIsForbidden()

	/**
	 * A turn's scope reaches the engine unchanged in its RAG settings
	 * (chat-about-a-document-cites-its-sources task 1).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-one-document-req-dchat-001
	 */
	public function testSendMessagePassesTheScopeToTheEngine(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'Wat is de beslistermijn?', 'scope' => ['type' => 'file', 'fileId' => '42']]);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);

		$seen = null;
		$this->engine->expects($this->once())->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (string $conversationId, string $userId, string $userMessage, array $selectedViews, array $selectedTools, array $ragSettings) use (&$seen): array {
				$seen = $ragSettings;
				return ['message' => 'Acht weken [1].', 'messageId' => 'msg-1', 'sources' => [], 'timings' => [], 'usage' => []];
			}
		));

		$response = $this->controller()->sendMessage();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['type' => 'file', 'fileId' => 42], $seen['scope']);

	}//end testSendMessagePassesTheScopeToTheEngine()

	/**
	 * A scope in any other shape is a 400, and an unopenable one the engine
	 * refuses is a 404; neither shape ever reaches the model.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-one-document-req-dchat-001
	 */
	public function testSendMessageRefusesABadScope(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi', 'scope' => ['type' => 'register', 'fileId' => 42]]);
		$this->engine->expects($this->never())->method('processMessage');

		$response = $this->controller()->sendMessage();

		$this->assertSame(400, $response->getStatus());

	}//end testSendMessageRefusesABadScope()

	/**
	 * A scope the speaker cannot open is answered with 404.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-one-document-req-dchat-001
	 */
	public function testSendMessageAnUnopenableScopeIsNotFound(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi', 'scope' => ['type' => 'file', 'fileId' => 9]]);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->method('processMessage')->willThrowException(new \OCA\Hermiq\Service\Chat\TurnScopeException(status: 404));

		$response = $this->controller()->sendMessage();

		$this->assertSame(404, $response->getStatus());

	}//end testSendMessageAnUnopenableScopeIsNotFound()

	/**
	 * The happy path delegates to Engine::processMessage with the conversation
	 * UUID and echoes the conversation uuid back on the result.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageDelegatesToEngine(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);

		$this->engine->expects($this->once())->method('processMessage')->with(EngineTurnArgs::matches(
			$this->equalTo('conv-1'),
			$this->equalTo('alice'),
			$this->equalTo('hi there')
		))->willReturn(
			[
				'message' => 'hello alice',
				'messageId' => 'msg-9',
				'sources' => [],
				'timings' => [],
				'usage' => [],
			]
		);

		$response = $this->controller()->sendMessage();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('hello alice', $response->getData()['message']);
		$this->assertSame('conv-1', $response->getData()['conversation']);

	}//end testSendMessageDelegatesToEngine()

	/**
	 * A user who is not an admin can open a session by sending a first message
	 * (hermiq#1086).
	 *
	 * The Session schema lists no `create` grant on purpose (hermiq#319), so the
	 * default `_rbac: true` save is refused for every non-admin. The controller has
	 * resolved the caller and read the agent under the caller's own rights, so the
	 * new session is saved with `_rbac: false` and always for the caller.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageOpensANonAdminsSessionPastTheObjectApiCreateCheck(): void {
		$this->stubParams(['agentUuid' => 'agent-1', 'message' => 'hi']);
		$this->objectService->method('find')->willReturn($this->entity('agent-1', ['name' => 'Agent builder']));
		$this->engine->method('ensureUniqueTitle')->willReturn('New Conversation');
		$this->engine->method('processMessage')->willReturn(['message' => 'hello', 'messageId' => 'msg-1', 'sources' => [], 'timings' => [], 'usage' => []]);

		$args = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$args): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$args = $passed;
				return $this->entity('conv-new', $passed[0]);
			}
		);

		$response = $this->controller()->sendMessage();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('alice', $args[0]['userId']);
		$this->assertSame('agentsession', $args[3]);
		$this->assertFalse($args[5], 'The new session must not depend on an object-API create grant (_rbac).');

	}//end testSendMessageOpensANonAdminsSessionPastTheObjectApiCreateCheck()

	/**
	 * A new session started from a record page records the record as its
	 * subject when the caller can read it, and not when the read is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/session-about-a-subject/specs/session-surface/spec.md#scenario-a-chat-started-on-a-case-page
	 */
	public function testSendMessageRecordsOnlyAReadableSubject(): void {
		$saved = [];
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id): ?ObjectEntity {
				if ($id === 'case-secret') {
					throw new \OCP\AppFramework\Db\DoesNotExistException('not readable');
				}

				$entity = $this->entity((string)$id, ['name' => 'Zaakassistent']);
				$entity->setRegister('5');
				$entity->setSchema('9');
				return $entity;
			}
		);
		$this->engine->method('ensureUniqueTitle')->willReturn('New Conversation');
		$this->engine->method('processMessage')->willReturn(['message' => 'hello', 'messageId' => 'msg-1']);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$saved): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$saved[] = $passed[0];
				return $this->entity('conv-new', $passed[0]);
			}
		);
		$params = ['agentUuid' => 'agent-1', 'message' => 'hi', 'context' => ['objectUuid' => 'case-1', 'register' => 'zaken', 'schema' => 'zaak', 'appId' => 'dossiq']];
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, mixed $default = null) use (&$params): mixed {
				return ($params[$key] ?? $default);
			}
		);

		$this->assertSame(200, $this->controller()->sendMessage()->getStatus());
		$params['context'] = ['objectUuid' => 'case-secret', 'register' => 'zaken', 'schema' => 'zaak'];
		$this->assertSame(200, $this->controller()->sendMessage()->getStatus());

		$this->assertSame(
			['subject' => ['objectUuid' => 'case-1', 'register' => '5', 'schema' => '9', 'appId' => 'dossiq']],
			$saved[0]['metadata']
		);
		$this->assertArrayNotHasKey('metadata', $saved[1]);

	}//end testSendMessageRecordsOnlyAReadableSubject()

	/**
	 * A missing conversation AND agentUuid is a 400 (resolveConversation's
	 * input-validation guard) and must log at WARNING — not ERROR with a full
	 * stack trace — because it is expected client input error, not a server fault.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageMissingAgentUuidLogsWarningNotError(): void {
		$this->stubParams(['message' => 'hi']);
		$this->engine->expects($this->never())->method('processMessage');
		$this->logger->expects($this->once())->method('warning');
		$this->logger->expects($this->never())->method('error');

		$response = $this->controller()->sendMessage();

		$this->assertSame(400, $response->getStatus());

	}//end testSendMessageMissingAgentUuidLogsWarningNotError()

	/**
	 * A genuine server-side failure (engine throws an uncoded exception, so the
	 * catch block defaults it to 500) must still log at ERROR with the trace —
	 * only the 4xx client-validation branch is downgraded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendMessageServerFailureStillLogsError(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->method('processMessage')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error');
		$this->logger->expects($this->never())->method('warning');

		$response = $this->controller()->sendMessage();

		$this->assertSame(500, $response->getStatus());

	}//end testSendMessageServerFailureStillLogsError()

	/**
	 * A refused pinned credential reaches the person as its own sentence, not a masked error.
	 *
	 * The engine wraps the refusal ("Failed to generate response: ..."); the controller
	 * finds it in the chain and answers with the reason and a stable code.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-a-pinned-credential-goes-first-and-is-never-bypassed-req-agcred-002
	 */
	public function testARefusedPinnedCredentialTellsThePersonWhy(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$refused = new \OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException(provider: 'openai');
		$this->engine->method('processMessage')->willThrowException(
			new \Exception('Failed to generate response: ' . $refused->getMessage(), 403, $refused)
		);

		$response = $this->controller()->sendMessage();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('The credential pinned to this agent cannot be used for this run.', $response->getData()['message']);
		$this->assertSame('pinned_credential_refused', $response->getData()['errorCode']);

	}//end testARefusedPinnedCredentialTellsThePersonWhy()

	/**
	 * The attachments the request names reach the engine, and an attachment the
	 * engine refuses is answered with its sentence, its status and a stable code.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#scenario-a-participant-cannot-attach-a-colleagues-private-file-by-id
	 */
	public function testARefusedAttachmentTellsThePersonWhy(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'Wat staat hierin?', 'attachments' => [['fileId' => 48213]]]);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$seen = null;
		$this->engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args) use (&$seen): array {
				$seen = $args;
				throw new \OCA\Hermiq\Service\Chat\AttachmentRefusedException('This file is not available to you', 400);
			}
		));

		$response = $this->controller()->sendMessage();

		// Positional, in the order of EngineTurnArgs::positional(): attachments is the 14th.
		$this->assertSame([['fileId' => 48213]], $seen[13] ?? null);
		$this->assertSame(400, $response->getStatus());
		$this->assertSame('This file is not available to you', $response->getData()['message']);
		$this->assertSame('This file is not available to you', $response->getData()['error']);
		$this->assertSame('attachment_refused', $response->getData()['errorCode']);

	}//end testARefusedAttachmentTellsThePersonWhy()

	/**
	 * The bypass values the send endpoint accepts as "ask the model again", and some it does not.
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function answerCacheBypassValues(): array {
		return [
			'boolean true' => [true, true],
			'form true' => ['true', true],
			'form one' => ['1', true],
			'absent' => [null, false],
			'false' => ['false', false],
			'anything else' => ['yes', false],
		];

	}//end answerCacheBypassValues()

	/**
	 * "Ask the model again" reaches the engine as the answer-cache bypass; only a true value counts.
	 *
	 * @param mixed $sent     The request value.
	 * @param bool  $expected What the engine receives.
	 *
	 * @return void
	 *
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 */
	#[DataProvider('answerCacheBypassValues')]
	public function testAskingTheModelAgainBypassesTheAnswerCache(mixed $sent, bool $expected): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'Wanneer?', 'answerCacheBypass' => $sent]);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$seen = null;
		$this->engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args) use (&$seen): array {
				$seen = $args;
				return ['message' => 'Op maandag.', 'messageId' => 'msg-1', 'sources' => []];
			}
		));

		$this->controller()->sendMessage();

		// Positional, in the order of EngineTurnArgs::positional(): answerCacheBypass is the 16th, after turnChannel.
		$this->assertSame($expected, $seen[15] ?? null);

	}//end testAskingTheModelAgainBypassesTheAnswerCache()

	/**
	 * compliance-ai-literacy: with the course required and not done, the message
	 * is refused before the engine runs, with the course message and a link.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-an-organisation-admin-sees-completion-and-may-require-the-course-req-ailit-002
	 */
	public function testAPersonWhoSkippedTheCourseIsSentToIt(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->expects($this->never())->method('processMessage');
		$literacy = $this->createMock(\OCA\Hermiq\Service\Literacy\LiteracyRequirement::class);
		$literacy->method('assertMayUseAgents')->willThrowException(new \OCA\Hermiq\Service\Literacy\LiteracyRequiredException());

		$response = $this->controller(literacy: $literacy)->sendMessage();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('Finish the short course Working with AI first.', $response->getData()['message']);
		$this->assertSame('ai_literacy_required', $response->getData()['errorCode']);
		$this->assertStringEndsWith('/apps/hermiq/ai-literacy', $response->getData()['courseUrl']);

	}//end testAPersonWhoSkippedTheCourseIsSentToIt()

	/**
	 * A run refused by the data-use check tells the chat user why, in plain words.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/provider-data-use/spec.md#requirement-an-organisation-can-require-providers-that-never-train-on-its-data-req-notrain-002
	 */
	public function testARunRefusedOnDataUseTellsThePersonWhy(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$refused = new \OCA\Hermiq\Service\AiFeature\DataUseViolationException(organisation: 'Gemeente Voorbeeld', provider: 'openai', dataUse: 'undeclared');
		$this->engine->method('processMessage')->willThrowException(
			new \Exception('Failed to generate response: ' . $refused->getMessage(), 422, $refused)
		);

		$response = $this->controller()->sendMessage();

		$this->assertSame(422, $response->getStatus());
		$this->assertSame(
			'This assistant cannot answer: your organisation only allows AI providers that never train on its data.',
			$response->getData()['message']
		);
		$this->assertSame('data_use_refused', $response->getData()['errorCode']);

	}//end testARunRefusedOnDataUseTellsThePersonWhy()

	/**
	 * A switched-off agent: the chat answers 409 with the sentence the person reads.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-a-switched-off-agent-does-not-run-on-any-path-req-agoff-002
	 */
	public function testASwitchedOffAgentAnswers409(): void {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->method('processMessage')->willThrowException(new \OCA\Hermiq\Service\Agent\AgentSwitchedOffException());

		$response = $this->controller()->sendMessage();

		$this->assertSame(409, $response->getStatus());
		$this->assertSame('This agent is switched off.', $response->getData()['message']);
		$this->assertSame('agent_switched_off', $response->getData()['errorCode']);

	}//end testASwitchedOffAgentAnswers409()

	/**
	 * getHistory without a conversationId is a 400.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testGetHistoryRequiresConversationId(): void {
		$this->stubParams([]);

		$response = $this->controller()->getHistory();

		$this->assertSame(400, $response->getStatus());

	}//end testGetHistoryRequiresConversationId()

	/**
	 * Gate-7 IDOR guard: history of another user's conversation is a 403.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testGetHistoryForeignConversationIsForbidden(): void {
		$this->stubParams(['conversationId' => 'conv-bob']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-bob', ['userId' => 'bob'])
		);

		$response = $this->controller()->getHistory();

		$this->assertSame(403, $response->getStatus());

	}//end testGetHistoryForeignConversationIsForbidden()

	/**
	 * getHistory returns the serialized messages plus the paginated total.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testGetHistoryReturnsMessagesAndTotal(): void {
		$this->stubParams(['conversationId' => 'conv-1']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice'])
		);
		$this->objectService->method('findAll')->willReturn(
			[
				$this->entity('msg-1', ['conversationId' => 'conv-1', 'role' => 'user', 'content' => 'hi']),
				$this->entity('msg-2', ['conversationId' => 'conv-1', 'role' => 'assistant', 'content' => 'hello']),
			]
		);
		$this->objectService->method('searchObjectsPaginated')->willReturn(['results' => [], 'total' => 2]);

		$response = $this->controller()->getHistory();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(2, $response->getData()['total']);
		$this->assertCount(2, $response->getData()['messages']);
		$this->assertSame('msg-1', $response->getData()['messages'][0]['id']);
		$this->assertSame('user', $response->getData()['messages'][0]['role']);

	}//end testGetHistoryReturnsMessagesAndTotal()

	/**
	 * clearHistory archives the conversation by writing the payload-level
	 * metadata.deletedAt marker (the hermiq soft-delete adaptation).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testClearHistoryWritesArchiveMarker(): void {
		$this->stubParams(['conversationId' => 'conv-1']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);

		$saved = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (mixed $object) use (&$saved): ObjectEntity {
				$saved = $object;
				return new ObjectEntity();
			}
		);

		$response = $this->controller()->clearHistory();

		$this->assertSame(200, $response->getStatus());
		$this->assertIsArray($saved);
		$this->assertNotEmpty($saved['metadata']['deletedAt']);
		$this->assertSame('alice', $saved['metadata']['deletedBy']);

	}//end testClearHistoryWritesArchiveMarker()

	/**
	 * An invalid feedback type is a 400 and nothing is persisted.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendFeedbackRejectsInvalidType(): void {
		$this->stubParams(['type' => 'meh']);
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->sendFeedback('conv-1', 'msg-1');

		$this->assertSame(400, $response->getStatus());

	}//end testSendFeedbackRejectsInvalidType()

	/**
	 * A message that does not belong to the conversation is a 404.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendFeedbackChecksMessageBelongsToConversation(): void {
		$this->stubParams(['type' => 'positive']);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$_extend = $options?->extend ?? [];
				$files = $options?->files ?? false;
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'agentsession') {
					return $this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1']);
				}

				return $this->entity(uuid: 'msg-1', payload: ['sessionId' => 'conv-OTHER', 'role' => 'assistant']);
			}
		);
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->sendFeedback('conv-1', 'msg-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('Message not found', $response->getData()['error']);

	}//end testSendFeedbackChecksMessageBelongsToConversation()

	/**
	 * New feedback is persisted with the required hermiq `feedback` shape
	 * (messageId/conversationId/agentId/userId/type/comment).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendFeedbackCreatesFeedbackObject(): void {
		$this->stubParams(['type' => 'negative', 'comment' => 'wrong answer']);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$_extend = $options?->extend ?? [];
				$files = $options?->files ?? false;
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'agentsession') {
					return $this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1']);
				}

				return $this->entity(uuid: 'msg-1', payload: ['sessionId' => 'conv-1', 'role' => 'assistant']);
			}
		);

		// No existing feedback for this message/user.
		$this->objectService->method('findAll')->willReturn([]);

		$saved = null;
		$savedUuid = 'unset';
		$savedRbac = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (mixed $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) use (&$saved, &$savedUuid, &$savedRbac): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved = $object;
				$savedUuid = $uuid;
				$savedRbac = $_rbac;
				$entity = new ObjectEntity();
				$entity->setUuid('fb-1');
				$entity->setObject($object);
				return $entity;
			}
		);

		$response = $this->controller()->sendFeedback('conv-1', 'msg-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertNull($savedUuid, 'A new feedback object must not target an existing uuid.');
		// hermiq#1086: Feedback grants `read` only, so the default save refuses every
		// non-admin. The participation and sessionId checks above are the guard.
		$this->assertFalse($savedRbac, 'Feedback from a non-admin must not depend on an object-API create grant (_rbac).');
		$this->assertSame(
			[
				'messageId' => 'msg-1',
				'conversationId' => 'conv-1',
				'agentId' => 'agent-1',
				'userId' => 'alice',
				'type' => 'negative',
				'comment' => 'wrong answer',
			],
			$saved
		);
		$this->assertSame('negative', $response->getData()['type']);

	}//end testSendFeedbackCreatesFeedbackObject()

	/**
	 * Existing feedback is updated in place (same uuid, new type/comment).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testSendFeedbackUpdatesExistingFeedback(): void {
		$this->stubParams(['type' => 'positive', 'comment' => 'better now']);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$_extend = $options?->extend ?? [];
				$files = $options?->files ?? false;
				$register = $options?->register;
				$schema = $options?->schema;
				if ($schema === 'agentsession') {
					return $this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1']);
				}

				return $this->entity(uuid: 'msg-1', payload: ['sessionId' => 'conv-1', 'role' => 'assistant']);
			}
		);

		$existing = $this->entity(
			'fb-1',
			[
				'messageId' => 'msg-1',
				'conversationId' => 'conv-1',
				'agentId' => 'agent-1',
				'userId' => 'alice',
				'type' => 'negative',
				'comment' => 'wrong answer',
			]
		);
		$this->objectService->method('findAll')->willReturn([$existing]);

		$saved = null;
		$savedUuid = null;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (mixed $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved, &$savedUuid): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved = $object;
				$savedUuid = $uuid;
				$entity = new ObjectEntity();
				$entity->setUuid('fb-1');
				$entity->setObject($object);
				return $entity;
			}
		);

		$response = $this->controller()->sendFeedback('conv-1', 'msg-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('fb-1', $savedUuid, 'Existing feedback must be updated in place.');
		$this->assertSame('positive', $saved['type']);
		$this->assertSame('better now', $saved['comment']);

	}//end testSendFeedbackUpdatesExistingFeedback()

	/**
	 * getChatStats reads every count from the paginated total (org-scoped by
	 * ObjectService multitenancy) — never from raw tables.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-1
	 */
	public function testGetChatStatsUsesPaginatedTotals(): void {
		$this->objectService->method('searchObjectsPaginated')->willReturn(['results' => [], 'total' => 5]);

		$response = $this->controller()->getChatStats();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(
			[
				'total_agents' => 5,
				'total_conversations' => 5,
				'total_messages' => 5,
			],
			$response->getData()
		);

	}//end testGetChatStatsUsesPaginatedTotals()

	/**
	 * `POST /api/chat/warm` with nothing to warm answers 200, not an error.
	 *
	 * The warm-up is an optimisation the following turn does not depend on, so
	 * "there is nothing to warm" is a normal outcome and must be reported as
	 * one. A 4xx here would give the chat a failure to handle for a request it
	 * only made to save time.
	 *
	 * @return void
	 */
	public function testWarmWithoutIdentifiersIsNotAnError(): void {
		$this->stubParams(['agentUuid' => '', 'conversation' => '']);

		$response = $this->controller()->warm();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['warmed' => false], $response->getData());

	}//end testWarmWithoutIdentifiersIsNotAnError()

	/**
	 * A warm-up whose conversation lookup THROWS still answers 200.
	 *
	 * `findConversation()` throws rather than returning null when the
	 * conversation is absent, so this is the live failure path and not a
	 * hypothetical one. The endpoint's contract is that a failed warm-up is
	 * invisible to the chat — if this ever returns 500, every chat that opens
	 * on a stale conversation id starts reporting an error for a request the
	 * user never made.
	 *
	 * @return void
	 */
	public function testWarmSwallowsAFailedLookup(): void {
		$this->stubParams(['agentUuid' => 'agent-1', 'conversation' => 'gone']);
		$this->objectService->method('find')
			->willThrowException(new \RuntimeException('no such conversation'));

		$response = $this->controller()->warm();

		$this->assertSame(200, $response->getStatus());
		$this->assertFalse($response->getData()['warmed']);

	}//end testWarmSwallowsAFailedLookup()

	/**
	 * Run a turn whose engine call throws the given exception, recording every
	 * warning/error log line, and return the response.
	 *
	 * @param \Exception $failure The engine failure.
	 *
	 * @return array{0: int, 1: array<string, mixed>, 2: array<int, string>} Status, data and log lines.
	 */
	private function failedTurn(\Exception $failure): array {
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'hi there']);
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->method('processMessage')->willThrowException($failure);
		$lines = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$lines): void {
				$lines[] = 'warning ' . $message;
			}
		);
		$this->logger->method('error')->willReturnCallback(
			static function (string $message, array $context) use (&$lines): void {
				$lines[] = 'error ' . $message . ' / ' . $context['error'];
			}
		);

		$response = $this->controller()->sendMessage();
		return [$response->getStatus(), $response->getData(), $lines];

	}//end failedTurn()

	/**
	 * Every exception code maps to its status and error sentence; codes outside the
	 * HTTP error range become 500, and 4xx is logged as a warning, 5xx as an error.
	 *
	 * @return void
	 */
	public function testEveryFailureCodeMapsToItsStatusAndSentence(): void {
		$cases = [
			[0, 500, 'Failed to process message'],
			[23, 500, 'Failed to process message'],
			[399, 500, 'Failed to process message'],
			[400, 400, 'Missing conversation or agentUuid'],
			[401, 401, 'Authentication required'],
			[403, 403, 'Access denied'],
			[404, 404, 'Conversation not found'],
			[409, 409, 'This agent is switched off.'],
			[410, 410, 'Failed to process message'],
			[422, 422, 'Message blocked by the organisation\'s guardrail policy'],
			[503, 503, 'AI service not configured'],
			[599, 599, 'Failed to process message'],
			[600, 500, 'Failed to process message'],
		];
		foreach ($cases as [$code, $status, $error]) {
			$this->setUp();
			[$actualStatus, $data, $lines] = $this->failedTurn(new \Exception('why', $code));
			$this->assertSame([$status, ['error' => $error, 'message' => 'why']], [$actualStatus, $data], 'code ' . $code);
			$expected = ($status < 500) ? ['warning [ChatController] Rejected message: why'] : ['error [ChatController] Failed to send message / why'];
			$this->assertSame($expected, $lines, 'code ' . $code);
		}

	}//end testEveryFailureCodeMapsToItsStatusAndSentence()

	/**
	 * A guardrail block carries its stable code; a refusal found deeper in the cause
	 * chain replaces the message and code, the first one found wins, and the literacy
	 * refusal adds the course link.
	 *
	 * @return void
	 */
	public function testTheCauseChainDecidesTheSentenceAndCode(): void {
		[$status, $data] = $this->failedTurn(new \OCA\Hermiq\Service\GuardrailBlockedException(reason: 'pii'));
		$this->assertSame(
			[422, ['error' => 'Message blocked by the organisation\'s guardrail policy', 'message' => 'Message blocked by guardrail policy (pii)', 'errorCode' => 'guardrail_blocked']],
			[$status, $data]
		);

		$this->setUp();
		$switchedOff = new \OCA\Hermiq\Service\Agent\AgentSwitchedOffException();
		$pinned = new \OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException(provider: 'openai');
		$chain = new \Exception('outer', 403, new \Exception('middle', 0, new \Exception('inner', 0, $switchedOff)));
		[$status, $data] = $this->failedTurn($chain);
		$this->assertSame(
			[403, ['error' => 'Access denied', 'message' => 'This agent is switched off.', 'errorCode' => \OCA\Hermiq\Service\Agent\AgentSwitchedOffException::ERROR_CODE]],
			[$status, $data]
		);

		$this->setUp();
		[$status, $data] = $this->failedTurn(new \Exception('outer', 503, $pinned));
		$this->assertSame(
			[503, ['error' => 'AI service not configured', 'message' => 'The credential pinned to this agent cannot be used for this run.', 'errorCode' => 'pinned_credential_refused']],
			[$status, $data]
		);

		$this->setUp();
		$literacy = new \OCA\Hermiq\Service\Literacy\LiteracyRequiredException();
		[$status, $data] = $this->failedTurn(new \Exception('outer', 0, $literacy));
		$this->assertSame(
			[
				500,
				[
					'error' => 'Failed to process message',
					'message' => 'Finish the short course Working with AI first.',
					'errorCode' => \OCA\Hermiq\Service\Literacy\LiteracyRequiredException::ERROR_CODE,
					'courseUrl' => \OCA\Hermiq\Service\Literacy\LiteracyRequiredException::COURSE_PATH,
				],
			],
			[$status, $data]
		);

	}//end testTheCauseChainDecidesTheSentenceAndCode()

	/**
	 * The turn's request parameters reach the engine with their defaults: views and
	 * tools only when they are lists, the RAG settings defaulted, context only when an
	 * array, and attachments re-indexed.
	 *
	 * @return void
	 */
	public function testTheTurnParametersReachTheEngine(): void {
		$seen = [];
		$this->objectService->method('find')->willReturn(
			$this->entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1'])
		);
		$this->engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args) use (&$seen): array {
				$seen[] = [$args[2], $args[3], $args[4], $args[5], $args[6], $args[13]];
				return [];
			}
		));
		$controller = $this->controller();

		$this->stubParams(
			[
				'conversation' => 'conv-1',
				'message' => 'hi',
				'views' => ['v1'],
				'tools' => ['t1'],
				'includeFiles' => false,
				'numSourcesObjects' => 2,
				'context' => ['page' => 'x'],
				'attachments' => ['a' => ['id' => 1], 'b' => ['id' => 2]],
			]
		);
		$controller->sendMessage();

		$this->request = $this->createMock(\OCP\IRequest::class);
		$this->stubParams(['conversation' => 'conv-1', 'message' => 'again', 'views' => 'x', 'tools' => 5, 'context' => 'y', 'attachments' => 'z']);
		$this->controller()->sendMessage();

		$defaults = ['includeObjects' => true, 'includeFiles' => true, 'numSourcesFiles' => 5, 'numSourcesObjects' => 5];
		$this->assertSame(
			[
				['hi', ['v1'], ['t1'], ['includeObjects' => true, 'includeFiles' => false, 'numSourcesFiles' => 5, 'numSourcesObjects' => 2], ['page' => 'x'], [['id' => 1], ['id' => 2]]],
				['again', [], [], $defaults, [], []],
			],
			$seen
		);

	}//end testTheTurnParametersReachTheEngine()
}//end class
