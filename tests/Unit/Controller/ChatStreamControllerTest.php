<?php

/**
 * Unit tests for ChatStreamController (agent-engine-port, SSE envelope).
 *
 * Strategy (ported from OR's ChatStreamControllerTest): the controller emits
 * SSE frames via `echo` and terminates with `exit;` — both impossible to drive
 * under PHPUnit directly. We subclass it (TestableChatStreamController) and
 * override the protected `emitSseEvent` / `emitAndExit` / `readRequestBody`
 * helpers to capture frames in-memory, inject a JSON body, and throw a
 * sentinel exception instead of exiting. The `terminated` latch makes the
 * capture faithful to production: nothing after the first emitAndExit() frame
 * reaches the wire (production has exited), so the captured array IS the
 * envelope — letting the tests assert the ADR-034 invariants directly:
 * exactly one terminal `final` XOR `error`, error path emits `error` not
 * `final`, zero `token` frames on early exits, `tool_call` before
 * `tool_result` before `final`.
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
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatStreamController;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\RunStepBus;
use OCA\Hermiq\Service\ToolAccessRequestService;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Tests\Support\EngineTurnArgs;
use OCA\OpenRegister\Service\Capability\ToolGrantResolutionException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;

/**
 * Sentinel exception thrown by TestableChatStreamController in place of
 * the production `exit;` so PHPUnit can continue.
 */
class ChatStreamControllerStopSignal extends RuntimeException {
}//end class

/**
 * Subclass that captures SSE frames instead of writing them to stdout,
 * injects the request body, and throws a sentinel instead of calling exit;.
 * The `terminated` latch ignores frames after the first terminal — exactly
 * what production's exit; guarantees on the wire.
 */
class TestableChatStreamController extends ChatStreamController {

	/**
	 * Captured SSE frames in emit order.
	 *
	 * @var array<int, array{type: string, payload: array}>
	 */
	public array $capturedEvents = [];

	/**
	 * Injected JSON request body.
	 *
	 * @var string
	 */
	public string $requestBody = '';

	/**
	 * Whether a terminal frame has been emitted (production exited).
	 *
	 * @var bool
	 */
	private bool $terminated = false;

	/**
	 * Capture the frame unless production would already have exited.
	 *
	 * @param string $eventType Event type.
	 * @param array $payload Frame payload.
	 *
	 * @return void
	 */
	protected function emitSseEvent(string $eventType, array $payload): void {
		if ($this->terminated === true) {
			return;
		}

		$this->capturedEvents[] = ['type' => $eventType, 'payload' => $payload];

	}//end emitSseEvent()

	/**
	 * Capture the terminal frame once, then raise the stop signal.
	 *
	 * @param string $eventType Event type.
	 * @param array $payload Frame payload.
	 *
	 * @return never
	 */
	protected function emitAndExit(string $eventType, array $payload): never {
		if ($this->terminated === false) {
			$this->capturedEvents[] = ['type' => $eventType, 'payload' => $payload];
			$this->terminated = true;
		}

		throw new ChatStreamControllerStopSignal("emitAndExit({$eventType})");
	}//end emitAndExit()

	/**
	 * Inject the request body (php://input is not seedable under PHPUnit).
	 *
	 * @return string The injected body.
	 */
	protected function readRequestBody(): string {
		return $this->requestBody;
	}//end readRequestBody()

	/**
	 * Skip — closing PHPUnit's output buffer would trip its risky detector.
	 *
	 * @return void
	 */
	protected function clearOutputBuffers(): void {
	}//end clearOutputBuffers()

	/**
	 * Skip — header() under PHPUnit warns "headers already sent".
	 *
	 * @return void
	 */
	protected function emitSseHeaders(): void {
	}//end emitSseHeaders()
}//end class

/**
 * Tests for the agent-engine-port ChatStreamController SSE envelope.
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
 */
class ChatStreamControllerTest extends TestCase {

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
	 * Mock user session.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $userSession;

	/**
	 * Wire fresh mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = $this->createMock(Engine::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->userSession = $this->createMock(IUserSession::class);

	}//end setUp()

	/**
	 * Authenticate the session as the given user.
	 *
	 * @param string $uid The user id.
	 *
	 * @return void
	 */
	private function authenticate(string $uid): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);

	}//end authenticate()

	/**
	 * Build the testable controller wired to the current mocks.
	 *
	 * @param string $body The JSON request body to inject.
	 *
	 * @return TestableChatStreamController
	 */
	private function makeController(string $body = ''): TestableChatStreamController {
		// IL10N: pass the format string through with its arguments interpolated,
		// exactly as the real translator does for an untranslated locale — so a
		// test can assert the MESSAGE a user reads, not a mock placeholder.
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		$controller = new TestableChatStreamController(
			$this->createMock(IRequest::class),
			$this->engine,
			$this->objectService,
			$this->userSession,
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			$this->createMock(RunStepBus::class),
			$this->createMock(ToolAccessRequestService::class),
			new AgentAccessService($this->objectService, $this->createMock(LoggerInterface::class), $this->createMock(IGroupManager::class))
		);
		$controller->requestBody = $body;
		return $controller;
	}//end makeController()

	/**
	 * Drive stream() and absorb the sentinel stop signal.
	 *
	 * @param TestableChatStreamController $controller The controller under test.
	 *
	 * @return void
	 */
	private function runStream(TestableChatStreamController $controller): void {
		try {
			$controller->stream();
		} catch (ChatStreamControllerStopSignal) {
			// Expected — production code calls exit; here we capture.
		}

	}//end runStream()

	/**
	 * Frames of one type, in order.
	 *
	 * @param TestableChatStreamController $controller The controller under test.
	 * @param string $type The frame type to filter.
	 *
	 * @return array<int, array{type: string, payload: array}>
	 */
	private function frames(TestableChatStreamController $controller, string $type): array {
		return array_values(
			array_filter(
				$controller->capturedEvents,
				static fn (array $e): bool => $e['type'] === $type
			)
		);

	}//end frames()

	/**
	 * An unauthenticated call emits a single terminal `error` (code
	 * unauthenticated) — zero `final`, zero `token` — and never reaches the
	 * engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testUnauthenticatedEmitsSingleTerminalError(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->engine->expects($this->never())->method('processMessage');

		$controller = $this->makeController();
		$this->runStream($controller);

		$this->assertCount(1, $controller->capturedEvents);
		$this->assertSame('error', $controller->capturedEvents[0]['type']);
		$this->assertSame('unauthenticated', $controller->capturedEvents[0]['payload']['code']);
		$this->assertCount(0, $this->frames($controller, 'final'));
		$this->assertCount(0, $this->frames($controller, 'token'));

	}//end testUnauthenticatedEmitsSingleTerminalError()

	/**
	 * A missing message emits a single terminal `error` (code missing_message)
	 * and never invokes the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testMissingMessageEmitsSingleTerminalError(): void {
		$this->authenticate('alice');
		$this->engine->expects($this->never())->method('processMessage');

		$controller = $this->makeController('{}');
		$this->runStream($controller);

		$this->assertCount(1, $controller->capturedEvents);
		$this->assertSame('error', $controller->capturedEvents[0]['type']);
		$this->assertSame('missing_message', $controller->capturedEvents[0]['payload']['code']);
		$this->assertCount(0, $this->frames($controller, 'final'));

	}//end testMissingMessageEmitsSingleTerminalError()

	/**
	 * Gate-7 IDOR guard: streaming into another user's conversation emits the
	 * `forbidden` error terminal and never invokes the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testForeignConversationEmitsForbidden(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-bob');
				$conversation->setObject(['userId' => 'bob', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->expects($this->never())->method('processMessage');

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-bob"}');
		$this->runStream($controller);

		$errors = $this->frames($controller, 'error');
		$this->assertCount(1, $errors);
		$this->assertSame('forbidden', $errors[0]['payload']['code']);
		$this->assertCount(0, $this->frames($controller, 'final'));

	}//end testForeignConversationEmitsForbidden()

	/**
	 * A successful synchronous turn (non-streaming provider degradation)
	 * emits zero `token` frames plus exactly one terminal `final` carrying
	 * the full text — and zero `error` frames.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testSuccessfulTurnEmitsExactlyOneFinal(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->method('processMessage')->willReturn(
			[
				'message' => 'hello from the engine',
				'messageId' => 'msg-42',
				'sources' => [],
				'timings' => [],
				'usage' => [],
			]
		);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$finals = $this->frames($controller, 'final');
		$this->assertCount(1, $finals, 'Exactly one final frame per successful request.');
		$this->assertCount(0, $this->frames($controller, 'error'), 'A successful turn must emit zero error frames.');
		$this->assertCount(0, $this->frames($controller, 'token'), 'Synchronous degradation emits zero token frames.');
		$this->assertSame('hello from the engine', $finals[0]['payload']['fullText']);
		$this->assertSame('msg-42', $finals[0]['payload']['messageId']);
		$this->assertSame('conv-1', $finals[0]['payload']['conversationUuid']);

		// The final frame is the LAST frame on the wire.
		$last = end($controller->capturedEvents);
		$this->assertSame('final', $last['type']);

	}//end testSuccessfulTurnEmitsExactlyOneFinal()

	/**
	 * The attachment notices of the turn ride on the `final` frame, and no new event type is added.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-a-model-without-the-capability-gets-the-text-and-the-person-is-told-req-catt-005
	 */
	public function testTheAttachmentNoticesRideOnTheFinalFrame(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$notice = 'This model does not read PDFs directly. hermiq used the text of jaarverslag-2025.pdf instead.';
		$this->engine->method('processMessage')->willReturn(
			['message' => 'EUR 412.000', 'messageId' => 'msg-43', 'sources' => [], 'attachmentNotices' => [$notice]]
		);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$finals = $this->frames($controller, 'final');
		$this->assertCount(1, $finals);
		$this->assertSame([$notice], ($finals[0]['payload']['attachmentNotices'] ?? null));
		$types = array_unique(array_column($controller->capturedEvents, 'type'));
		$this->assertSame([], array_values(array_diff($types, ['token', 'tool_call', 'tool_result', 'heartbeat', 'final', 'error'])));

	}//end testTheAttachmentNoticesRideOnTheFinalFrame()

	/**
	 * A turn whose result names no notices sends an empty list, so the page can rely on the key.
	 *
	 * @return void
	 */
	public function testAFinalFrameWithoutNoticesCarriesAnEmptyList(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->method('processMessage')->willReturn(['message' => 'ok', 'messageId' => 'msg-44', 'sources' => []]);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$this->assertSame([], ($this->frames($controller, 'final')[0]['payload']['attachmentNotices'] ?? null));

	}//end testAFinalFrameWithoutNoticesCarriesAnEmptyList()

	/**
	 * "Ask the model again" reaches the engine as the answer-cache bypass; only a JSON true counts.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 */
	public function testAskingTheModelAgainBypassesTheAnswerCache(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$seen = [];
		$this->engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args) use (&$seen): array {
				// Positional, in the order of EngineTurnArgs::positional(): answerCacheBypass is the 15th.
				$seen[] = ($args[15] ?? null);
				return ['message' => 'Op maandag.', 'messageId' => 'msg-46', 'sources' => []];
			}
		));

		foreach (['{"message":"Wanneer?","conversationUuid":"conv-1","answerCacheBypass":true}', '{"message":"Wanneer?","conversationUuid":"conv-1","answerCacheBypass":"true"}', '{"message":"Wanneer?","conversationUuid":"conv-1"}'] as $body) {
			$this->runStream($this->makeController($body));
		}

		$this->assertSame([true, false, false], $seen);

	}//end testAskingTheModelAgainBypassesTheAnswerCache()

	/**
	 * The final frame carries the answer's attachments, such as an image the agent created; none is an empty list.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/image-generation/spec.md#requirement-a-created-image-shows-in-the-answer-req-cimg-004
	 */
	public function testTheFinalFrameCarriesTheAnswersAttachments(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$image = ['fileId' => 902, 'name' => 'image-1.png', 'mimeType' => 'image/png', 'size' => 2048, 'origin' => 'generated'];
		$this->engine->method('processMessage')->willReturnOnConsecutiveCalls(
			['message' => 'Hier is de afvalkalender.', 'messageId' => 'msg-45', 'sources' => [], 'attachments' => [$image]],
			['message' => 'ok', 'messageId' => 'msg-46', 'sources' => []]
		);

		$withImage = $this->makeController('{"message":"teken","conversationUuid":"conv-1"}');
		$this->runStream($withImage);
		$this->assertSame([$image], ($this->frames($withImage, 'final')[0]['payload']['attachments'] ?? null));

		$without = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($without);
		$this->assertSame([], ($this->frames($without, 'final')[0]['payload']['attachments'] ?? null));

	}//end testTheFinalFrameCarriesTheAnswersAttachments()

	/**
	 * A streamed first message opens a non-admin's session past OpenRegister's
	 * create check (hermiq#1086).
	 *
	 * The Session schema lists no `create` grant on purpose (hermiq#319), so the
	 * default `_rbac: true` save is refused for every non-admin and the stream
	 * ended in an error before the first token. The agent access check just above
	 * the save is the guard, so the session is saved with `_rbac: false`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testAFirstMessageOpensANonAdminsSessionPastTheObjectApiCreateCheck(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$agent = new ObjectEntity();
				$agent->setUuid('agent-1');
				$agent->setObject(['name' => 'Agent builder', 'isPrivate' => false]);
				return $agent;
			}
		);
		$this->engine->method('processMessage')->willReturn(
			['message' => 'hello', 'messageId' => 'msg-1', 'sources' => [], 'timings' => [], 'usage' => []]
		);

		$args = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$args): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$args = $passed;
				$session = new ObjectEntity();
				$session->setUuid('conv-new');
				$session->setObject($passed[0]);
				return $session;
			}
		);

		$controller = $this->makeController('{"message":"hi","agentUuid":"agent-1"}');
		$this->runStream($controller);

		$this->assertCount(1, $this->frames($controller, 'final'), json_encode($controller->capturedEvents));
		$this->assertSame('alice', $args[0]['userId']);
		$this->assertSame('agentsession', $args[3]);
		$this->assertFalse($args[5], 'The new session must not depend on an object-API create grant (_rbac).');

	}//end testAFirstMessageOpensANonAdminsSessionPastTheObjectApiCreateCheck()

	/**
	 * A failed turn (engine throws) emits exactly one terminal `error`
	 * (stream_failed) and zero `final` frames — and the wire message is the
	 * generic public string, never the exception text.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testFailedTurnEmitsSingleTerminalErrorNotFinal(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->method('processMessage')->willThrowException(
			new RuntimeException('LLM exploded: apiKey=sk-SECRET')
		);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$errors = $this->frames($controller, 'error');
		$this->assertCount(1, $errors, 'Exactly one error frame per failed request.');
		$this->assertCount(0, $this->frames($controller, 'final'), 'A failed turn must emit zero final frames.');
		$this->assertSame('stream_failed', $errors[0]['payload']['code']);
		$this->assertSame('An internal error occurred.', $errors[0]['payload']['message']);
		$this->assertStringNotContainsString('sk-SECRET', json_encode($controller->capturedEvents));

	}//end testFailedTurnEmitsSingleTerminalErrorNotFinal()

	/**
	 * The ONE exception whose message is not masked: unresolved tool grants.
	 *
	 * It is safe by construction (it carries the agent's own grant ids, which its
	 * owner already reads in the grant editor) and it is the only person who can
	 * fix the misconfiguration — so masking it behind "an internal error occurred"
	 * would leave the fail-loud loud in the log but mute to its only audience.
	 * The ids are named, the message is translated, and the code is distinct so a
	 * client can react to it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-a-turn-that-cannot-be-governed-fails-loudly-and-is-never-silently-tool-less
	 */
	public function testUnresolvedToolGrantsErrorIsSurfacedToTheUserNotMasked(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->method('processMessage')->willThrowException(
			new ToolGrantResolutionException(['openregister.schemas'])
		);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$errors = $this->frames($controller, 'error');
		$this->assertCount(1, $errors);
		$this->assertSame('tool_grants_unresolved', $errors[0]['payload']['code']);
		$this->assertStringContainsString('openregister.schemas', $errors[0]['payload']['message']);
		$this->assertStringNotContainsString('An internal error occurred.', $errors[0]['payload']['message']);
		// The remedy is named, so the reader knows what to do with the finding.
		$this->assertStringContainsString('__none__', $errors[0]['payload']['message']);

	}//end testUnresolvedToolGrantsErrorIsSurfacedToTheUserNotMasked()

	/**
	 * Channel-driven tool activity: every `tool_call` is followed by its
	 * `tool_result` before the single `final` frame (ADR-034 ordering
	 * invariant).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-4-2
	 */
	public function testToolCallThenToolResultPrecedeFinal(): void {
		$this->authenticate('alice');
		$this->objectService->method('find')->willReturnCallback(
			function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);

		// The engine drives the channel mid-turn, then returns the result.
		$this->engine->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			function (
				string $conversationId,
				string $userId,
				string $userMessage,
				array $selectedViews = [],
				array $selectedTools = [],
				array $ragSettings = [],
				array $context = [],
				?StreamYieldChannel $channel = null,
			): array {
				$channel?->emitToolCall(['toolId' => 'decidesk.listMeetings', 'arguments' => []]);
				$channel?->emitToolResult(['toolId' => 'decidesk.listMeetings', 'result' => ['ok' => true]]);
				return [
					'message' => 'used a tool',
					'messageId' => 'msg-7',
					'sources' => [],
					'timings' => [],
					'usage' => [],
				];
			}
		));

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1"}');
		$this->runStream($controller);

		$types = array_column($controller->capturedEvents, 'type');

		$this->assertCount(1, $this->frames($controller, 'final'));
		$this->assertCount(0, $this->frames($controller, 'error'));

		$callPos = array_search('tool_call', $types, true);
		$resultPos = array_search('tool_result', $types, true);
		$finalPos = array_search('final', $types, true);
		$this->assertNotFalse($callPos, 'The tool_call frame must be forwarded.');
		$this->assertNotFalse($resultPos, 'The tool_result frame must be forwarded.');
		$this->assertGreaterThan($callPos, $resultPos, 'tool_result must follow its tool_call.');
		$this->assertGreaterThan($resultPos, $finalPos, 'final must follow the tool_result.');

	}//end testToolCallThenToolResultPrecedeFinal()

	/**
	 * Answer find() with the agent, the readable record `case-1`, or nothing,
	 * and capture what saveObject() is asked to store.
	 *
	 * @param array<int, array<int, mixed>> $finds The find() arguments, appended to.
	 * @param array<string, mixed>|null     $saved The stored payload.
	 *
	 * @return void
	 */
	private function recordWorld(array &$finds, ?array &$saved): void {
		$this->objectService->method('find')->willReturnCallback(
			function (mixed ...$args) use (&$finds): ?ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$finds[] = $args;
				$entity = new ObjectEntity();
				$entity->setUuid((string)$args[0]);
				if ($args[0] === 'agent-1') {
					$entity->setObject(['name' => 'Zaakassistent', 'isPrivate' => false]);
					return $entity;
				}

				if ($args[0] === 'case-1') {
					$entity->setRegister('5');
					$entity->setSchema('9');
					return $entity;
				}

				return null;
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$saved): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$saved = $passed[0];
				$session = new ObjectEntity();
				$session->setUuid('conv-new');
				$session->setObject($passed[0]);
				return $session;
			}
		);
		$this->engine->method('processMessage')->willReturn(['message' => 'ok', 'messageId' => 'msg-1']);

	}//end recordWorld()

	/**
	 * The first turn from a case page records the case as the session's
	 * subject, read under the caller's own rights.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/session-about-a-subject/specs/session-surface/spec.md#scenario-a-chat-started-on-a-case-page
	 */
	public function testAFirstTurnOnACasePageRecordsTheSubject(): void {
		$this->authenticate('alice');
		$finds = [];
		$saved = null;
		$this->recordWorld($finds, $saved);

		$controller = $this->makeController('{"message":"hi","agentUuid":"agent-1","context":{"appId":"dossiq","objectUuid":"case-1","registerSlug":"zaken","schemaSlug":"zaak"}}');
		$this->runStream($controller);

		$this->assertCount(1, $this->frames($controller, 'final'), json_encode($controller->capturedEvents));
		$this->assertSame(
			['subject' => ['objectUuid' => 'case-1', 'register' => '5', 'schema' => '9', 'appId' => 'dossiq']],
			$saved['metadata']
		);
		$this->assertSame('alice', $saved['userId']);
		$this->assertTrue(($finds[1][5] ?? true), 'The subject must be read under the caller\'s RBAC.');

	}//end testAFirstTurnOnACasePageRecordsTheSubject()

	/**
	 * A forged or unreadable record uuid in the context is not recorded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/session-about-a-subject/specs/session-surface/spec.md#requirement-a-session-may-name-the-record-it-is-about
	 */
	public function testAForgedSubjectIsNotRecorded(): void {
		$this->authenticate('alice');
		$finds = [];
		$saved = null;
		$this->recordWorld($finds, $saved);

		$controller = $this->makeController('{"message":"hi","agentUuid":"agent-1","context":{"objectUuid":"case-of-bob"}}');
		$this->runStream($controller);

		$this->assertCount(1, $this->frames($controller, 'final'));
		$this->assertArrayNotHasKey('metadata', $saved);

	}//end testAForgedSubjectIsNotRecorded()

	/**
	 * A later turn in an existing session stores nothing and reads no subject.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/session-about-a-subject/specs/session-surface/spec.md#requirement-a-session-may-name-the-record-it-is-about
	 */
	public function testALaterTurnDoesNotMoveTheSubject(): void {
		$this->authenticate('alice');
		$finds = [];
		$this->objectService->method('find')->willReturnCallback(
			function (mixed ...$args) use (&$finds): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$finds[] = $args;
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1', 'metadata' => ['subject' => ['objectUuid' => 'case-1']]]);
				return $conversation;
			}
		);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->engine->method('processMessage')->willReturn(['message' => 'ok', 'messageId' => 'msg-2']);

		$controller = $this->makeController('{"message":"hi","conversationUuid":"conv-1","context":{"objectUuid":"case-2"}}');
		$this->runStream($controller);

		$this->assertCount(1, $this->frames($controller, 'final'));
		$this->assertSame(['conv-1'], array_column($finds, 0));

	}//end testALaterTurnDoesNotMoveTheSubject()
}//end class
