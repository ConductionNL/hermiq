<?php

/**
 * Engine: a finished chat turn is handed to trace export; a dry run is not.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-observability-export-traces/tasks.md#task-4-every-run-writer-and-the-chat-turn-enqueue
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ContextAssembler;
use OCA\Hermiq\Service\Engine\ContextRetrievalHandler;
use OCA\Hermiq\Service\Engine\ConversationManagementHandler;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\MessageHistoryHandler;
use OCA\Hermiq\Service\Engine\ResponseGenerationHandler;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\Hermiq\Tests\Support\EngineTurnArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Hermiq\Service\Engine\Engine::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentAvailability::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\AnswerProvenance::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ContextUsageMeter::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\PromptVariableScope::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnGuardrail::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnReasoning::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\ConversationParticipation::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EngineTurnRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ResponseTurnRun::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EngineTurnLog::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnEnvelopeParts::class)]
final class EngineTraceExportTest extends TestCase {

	/**
	 * An entity fixture.
	 *
	 * @param string               $uuid    The uuid.
	 * @param array<string, mixed> $payload The object.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * An engine over doubles answering "Hallo." with a trace export queue.
	 *
	 * @param TraceExportQueue $queue The queue.
	 *
	 * @return Engine
	 */
	private function engine(TraceExportQueue $queue): Engine {
		$conversation = self::entity('conv-1', ['userId' => 'alice', 'agentId' => 'agent-1', 'title' => 'Bestaand']);
		$agent = self::entity('agent-1', ['name' => 'Helper', 'tools' => []]);

		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('find')->willReturnCallback(
			static fn (int|string $id): ?ObjectEntity => ['conv-1' => $conversation, 'agent-1' => $agent][(string)$id] ?? null
		);
		$objects->method('findAll')->willReturn([1, 2, 3]);

		$context = $this->createMock(ContextRetrievalHandler::class);
		$context->method('retrieveContext')->willReturn(['text' => '', 'sources' => []]);

		$response = $this->createMock(ResponseGenerationHandler::class);
		$response->method('generateResponse')->willReturn('Hallo.');
		$response->lastUsage = ['promptTokens' => 12, 'completionTokens' => 3];

		$history = $this->createMock(MessageHistoryHandler::class);
		$history->method('storeMessage')->willReturnCallback(
			static fn (string $conversationId, string $role, string $content): ObjectEntity => self::entity('msg-' . $role, ['role' => $role, 'content' => $content])
		);
		$history->method('buildTurnHistory')->willReturnCallback(
			static fn (string $conversationId, ObjectEntity $turn, string $text): array => ['history' => [], 'turnText' => $text]
		);

		$assembler = $this->createMock(ContextAssembler::class);
		$assembler->method('assembleForAgent')->willReturn('');

		return new Engine(
			objectService: $objects,
			contextHandler: $context,
			responseHandler: $response,
			conversationHandler: $this->createMock(ConversationManagementHandler::class),
			historyHandler: $history,
			contextAssembler: $assembler,
			logger: new NullLogger(),
			jobList: $this->createMock(IJobList::class),
			traceExportQueue: $queue
		);
	}//end engine()

	/**
	 * A finished turn reaches the queue with its identities, prompt, answer and usage.
	 *
	 * @return void
	 */
	public function testAFinishedTurnIsExported(): void {
		$queue = $this->createMock(TraceExportQueue::class);
		$queue->expects($this->once())->method('enqueueChatTurn')->willReturnCallback(
			function (array $turn, string $organisation): bool {
				$this->assertSame('conv-1', $turn['conversationId']);
				$this->assertSame('alice', $turn['userId']);
				$this->assertSame('agent-1', $turn['agentId']);
				$this->assertSame('Hoi?', $turn['prompt']);
				$this->assertSame('Hallo.', $turn['message']);
				$this->assertSame(['promptTokens' => 12, 'completionTokens' => 3], $turn['usage']);
				$this->assertIsArray($turn['steps']);
				$this->assertIsArray($turn['providerDisclosure']);
				$this->assertLessThanOrEqual($turn['endedAt'], $turn['startedAt']);
				return true;
			}
		);

		$result = $this->engine(queue: $queue)->processMessage(request: EngineTurnArgs::request(conversationId: 'conv-1', userId: 'alice', userMessage: 'Hoi?'));

		$this->assertSame('Hallo.', $result['message']);
	}//end testAFinishedTurnIsExported()

	/**
	 * A dry run is a preview and is not exported.
	 *
	 * @return void
	 */
	public function testADryRunIsNotExported(): void {
		$queue = $this->createMock(TraceExportQueue::class);
		$queue->expects($this->never())->method('enqueueChatTurn');

		$this->engine(queue: $queue)->processMessage(request: EngineTurnArgs::request(conversationId: 'conv-1', userId: 'alice', userMessage: 'Hoi?', dryRun: true));
	}//end testADryRunIsNotExported()
}//end class
