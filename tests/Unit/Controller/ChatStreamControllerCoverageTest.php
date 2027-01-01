<?php

/**
 * Coverage tests for ChatStreamController's turn scope and its SSE wire helpers.
 *
 * The scope a turn is about reaches the engine as a RAG setting, and a malformed
 * scope ends the stream with the scope's error code. The wire helpers (frame
 * encoding, transaction finalisation, request-body read, buffer clearing) are
 * exercised directly on the real controller.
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

use OCA\Hermiq\Controller\ChatStreamController;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\EngineInterface;
use OCA\Hermiq\Kernel\Contracts\RunStepBusInterface;
use OCA\Hermiq\Kernel\Contracts\ToolAccessRequestServiceInterface;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Tests\Support\EngineTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Signal thrown in place of exit by the capturing controller.
 */
class ChatStreamCoverageStop extends RuntimeException {
}//end class

/**
 * A controller that records frames instead of writing them and throws instead of exiting.
 */
class ChatStreamCoverageController extends ChatStreamController {

	/**
	 * Frames emitted, in order.
	 *
	 * @var array<int, array{type: string, payload: array<string, mixed>}>
	 */
	public array $frames = [];

	/**
	 * The request body the turn reads.
	 *
	 * @var string
	 */
	public string $body = '';

	/**
	 * Whether the terminal frame was recorded (the stop signal re-enters stream()'s catch).
	 *
	 * @var bool
	 */
	private bool $terminated = false;

	/**
	 * Record a frame.
	 *
	 * @param string $eventType Frame type.
	 * @param array<string, mixed> $payload Frame payload.
	 *
	 * @return void
	 */
	protected function emitSseEvent(string $eventType, array $payload): void {
		$this->frames[] = ['type' => $eventType, 'payload' => $payload];
	}//end emitSseEvent()

	/**
	 * Record the terminal frame and stop.
	 *
	 * @param string $eventType Frame type.
	 * @param array<string, mixed> $payload Frame payload.
	 *
	 * @return never
	 */
	protected function emitAndExit(string $eventType, array $payload): never {
		if ($this->terminated === false) {
			$this->frames[] = ['type' => $eventType, 'payload' => $payload];
			$this->terminated = true;
		}

		throw new ChatStreamCoverageStop($eventType);
	}//end emitAndExit()

	/**
	 * The injected body.
	 *
	 * @return string
	 */
	protected function readRequestBody(): string {
		return $this->body;
	}//end readRequestBody()

	/**
	 * Keep PHPUnit's buffers.
	 *
	 * @return void
	 */
	protected function clearOutputBuffers(): void {
	}//end clearOutputBuffers()

	/**
	 * No headers under PHPUnit.
	 *
	 * @return void
	 */
	protected function emitSseHeaders(): void {
	}//end emitSseHeaders()
}//end class

/**
 * Turn-scope and wire-helper coverage for the SSE chat endpoint.
 */
#[CoversClass(\OCA\Hermiq\Controller\ChatStreamController::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\TurnScope::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\TurnScopeException::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\ChatRefusalFrame::class)]
#[UsesClass(\OCA\Hermiq\Service\Chat\SessionSubject::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\StreamYieldChannel::class)]
#[UsesClass(\OCA\Hermiq\Controller\Support\SseDataLine::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunTraceCollector::class)]
#[UsesTrait(\OCA\Hermiq\Service\Engine\SanitizesForSaveTrait::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EngineTurnRequest::class)]
#[UsesClass(\OCA\Hermiq\Controller\Support\SseDataLine::class)]
class ChatStreamControllerCoverageTest extends TestCase {

	private EngineInterface&MockObject $engine;
	private ObjectService&MockObject $objectService;
	private IDBConnection&MockObject $db;
	private LoggerInterface&MockObject $logger;

	/**
	 * Fresh collaborator mocks per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->engine = $this->createMock(EngineInterface::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->db = $this->createMock(IDBConnection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Constructor arguments for a controller run by 'alice'.
	 *
	 * @return array<int, mixed>
	 */
	private function args(): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		return [
			$this->createMock(IRequest::class),
			$this->engine,
			$this->objectService,
			$session,
			$this->db,
			$this->logger,
			$l10n,
			$this->createMock(RunStepBusInterface::class),
			$this->createMock(ToolAccessRequestServiceInterface::class),
			$this->createMock(AgentAccessServiceInterface::class),
		];
	}//end args()

	/**
	 * A capturing controller with the given body, run to its terminal frame.
	 *
	 * @param string $body The JSON request body.
	 *
	 * @return ChatStreamCoverageController
	 */
	private function runTurn(string $body): ChatStreamCoverageController {
		$controller = new ChatStreamCoverageController(...$this->args());
		$controller->body = $body;
		try {
			$controller->stream();
		} catch (ChatStreamCoverageStop) {
			// The controller would exit here.
		}

		return $controller;
	}//end runTurn()

	/**
	 * Invoke a non-public method of the real controller.
	 *
	 * @param string $method The method name.
	 * @param array<string, mixed> $arguments Named arguments.
	 *
	 * @return mixed
	 */
	private function invoke(string $method, array $arguments = []): mixed {
		$controller = new ChatStreamController(...$this->args());
		$reflection = new ReflectionMethod(ChatStreamController::class, $method);
		return $reflection->invoke($controller, ...$arguments);
	}//end invoke()

	public function testAMalformedScopeEndsTheStreamWithTheScopeCode(): void {
		$this->engine->expects($this->never())->method('processMessage');

		$controller = $this->runTurn('{"message":"hi","conversationUuid":"conv-1","scope":{"type":"mailbox","fileId":3}}');

		$this->assertCount(1, $controller->frames);
		$this->assertSame('error', $controller->frames[0]['type']);
		$this->assertSame('scope_invalid', $controller->frames[0]['payload']['code']);
	}//end testAMalformedScopeEndsTheStreamWithTheScopeCode()

	public function testAFileScopeReachesTheEngineAsARagSetting(): void {
		$this->objectService->method('find')->willReturnCallback(
			static function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$this->engine->expects($this->once())->method('processMessage')
			->with(EngineTurnArgs::matches(
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				['scope' => ['type' => 'file', 'fileId' => 7]]
			))
			->willReturn(['message' => 'ok', 'messageId' => 'm-1', 'sources' => []]);

		$controller = $this->runTurn('{"message":"hi","conversationUuid":"conv-1","scope":{"type":"file","fileId":"7"}}');

		$last = end($controller->frames);
		$this->assertSame('final', $last['type'], json_encode($controller->frames));
	}//end testAFileScopeReachesTheEngineAsARagSetting()

	/**
	 * A question the agent asks the person during the turn rides on the `final` frame.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-an-agent-can-ask-a-person-a-question-with-suggested-answers-req-askhold-001
	 */
	public function testTheQuestionTheAgentAskedRidesOnTheFinalFrame(): void {
		$this->objectService->method('find')->willReturnCallback(
			static function (): ObjectEntity {
				$conversation = new ObjectEntity();
				$conversation->setUuid('conv-1');
				$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);
				return $conversation;
			}
		);
		$asked = ['text' => 'Which year?', 'options' => ['2025', '2026'], 'allowOther' => false];
		$this->engine->expects($this->once())->method('processMessage')->willReturnCallback(EngineTurnArgs::spread(
			static function (...$args) use ($asked): array {
				foreach ($args as $arg) {
					if ($arg instanceof RunTraceCollector) {
						$arg->recordQuestion(question: $asked);
					}
				}

				return ['message' => 'ok', 'messageId' => 'm-1', 'sources' => [], 'question' => null];
			}
		));

		$controller = $this->runTurn('{"message":"hi","conversationUuid":"conv-1"}');

		$last = end($controller->frames);
		$this->assertSame('final', $last['type'], json_encode($controller->frames));
		$this->assertSame($asked, $last['payload']['question']);
	}//end testTheQuestionTheAgentAskedRidesOnTheFinalFrame()

	public function testShutdownRollsBackAnOpenTransactionOnError(): void {
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->invoke('safeShutdown', ['rollback' => true]);
	}//end testShutdownRollsBackAnOpenTransactionOnError()

	public function testShutdownCommitsAnOpenTransactionOnSuccess(): void {
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->invoke('safeShutdown', ['rollback' => false]);
	}//end testShutdownCommitsAnOpenTransactionOnSuccess()

	public function testShutdownLeavesNoTransactionAlone(): void {
		$this->db->method('inTransaction')->willReturn(false);
		$this->db->expects($this->never())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->invoke('safeShutdown', ['rollback' => false]);
	}//end testShutdownLeavesNoTransactionAlone()

	public function testShutdownSwallowsAndLogsAFailedFinalisation(): void {
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->method('commit')->willThrowException(new RuntimeException('connection lost'));
		$this->logger->expects($this->once())->method('warning')->with(
			'[ChatStreamController] Shutdown finalisation failed',
			$this->callback(
				static fn (array $context): bool => $context['rollback'] === false && $context['error'] === 'connection lost'
			)
		);

		$this->invoke('safeShutdown', ['rollback' => false]);
	}//end testShutdownSwallowsAndLogsAFailedFinalisation()

	public function testAFrameIsWrittenAsAnSseEvent(): void {
		$this->expectOutputString("event: token\ndata: {\"delta\":\"é/x\"}\n\n");

		$this->invoke('emitSseEvent', ['eventType' => 'token', 'payload' => ['delta' => 'é/x']]);
	}//end testAFrameIsWrittenAsAnSseEvent()

	public function testTheRequestBodyIsEmptyOutsideAnHttpRequest(): void {
		$this->assertSame('', $this->invoke('readRequestBody'));
	}//end testTheRequestBodyIsEmptyOutsideAnHttpRequest()

	public function testClearingOutputBuffersDiscardsEveryLayer(): void {
		// Run in a child PHP process: clearing every layer would also close the buffer PHPUnit keeps around each test.
		$script = tempnam(sys_get_temp_dir(), 'obclear');
		file_put_contents(
			$script,
			'<?php require ' . var_export(dirname(__DIR__, 2) . '/bootstrap-unit.php', true) . ';'
			. ' $controller = (new ReflectionClass(' . var_export(ChatStreamController::class, true) . '))->newInstanceWithoutConstructor();'
			. ' ob_start(); echo "discarded"; ob_start(); echo "also discarded";'
			. ' (new ReflectionMethod(' . var_export(ChatStreamController::class, true) . ", 'clearOutputBuffers'))->invoke(\$controller);"
			. ' fwrite(STDOUT, "level=" . ob_get_level());'
		);
		$output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
		unlink($script);

		$this->assertSame('level=0', $output);
	}//end testClearingOutputBuffersDiscardsEveryLayer()

	/**
	 * The three SSE headers are sent; isolated so no test output precedes them.
	 *
	 *
	 * @return void
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTheSseHeadersAreSent(): void {
		$this->invoke('emitSseHeaders');
		$this->assertFalse(headers_sent());
	}//end testTheSseHeadersAreSent()
}//end class
