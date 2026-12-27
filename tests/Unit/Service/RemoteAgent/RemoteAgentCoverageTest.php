<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\RemoteAgent
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-an-admin-registers-a-remote-agent-through-an-integriq-source-req-a2a-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\RemoteAgent;

use InvalidArgumentException;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\RemoteAgent\A2aClient;
use OCA\Hermiq\Service\RemoteAgent\RemoteAgentService;
use OCA\Hermiq\Service\RemoteAgent\RemoteAgentUnavailableException;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The remaining paths of the remote agent store, the A2A client and remote tasks.
 */
#[CoversClass(\OCA\Hermiq\Service\RemoteAgent\A2aClient::class)]
#[CoversClass(\OCA\Hermiq\Service\RemoteAgent\RemoteAgentService::class)]
#[CoversClass(\OCA\Hermiq\Service\RemoteAgent\RemoteTasks::class)]
#[UsesClass(\OCA\Hermiq\Service\Handoff\FlowTurn::class)]
#[UsesClass(\OCA\Hermiq\Support\FleetAppId::class)]
class RemoteAgentCoverageTest extends TestCase {

	/**
	 * The answer the CallService fake gives: [status, body, encoding], or a Throwable to throw.
	 *
	 * @var mixed
	 */
	public mixed $answer = [404, '', 'UTF-8'];

	/**
	 * Stored remote agents by uuid.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $agents = [];

	/**
	 * The uuids deleteObject received.
	 *
	 * @var array<int, string>
	 */
	private array $deleted = [];

	/**
	 * OpenRegister's object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The A2A client.
	 *
	 * @var A2aClient
	 */
	private A2aClient $a2a;

	/**
	 * An in-memory store, a source "src-kvk" and a CallService fake.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->objects->method('find')->willReturnCallback(function (string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
			if ($options?->schema === 'source') {
				return ($id === 'src-kvk') ? $this->entity(uuid: 'src-kvk', data: ['name' => 'kvk-a2a']) : null;
			}

			return isset($this->agents[$id]) ? $this->entity(uuid: $id, data: $this->agents[$id]) : null;
		});
		$this->objects->method('findAll')->willReturnCallback(function (array $config): array {
			$found = ['not an entity'];
			foreach ($this->agents as $uuid => $data) {
				$slug = ($config['filters']['slug'] ?? null);
				if ($slug === null || $data['slug'] === $slug) {
					$found[] = $this->entity(uuid: $uuid, data: $data);
				}
			}

			return $found;
		});
		$this->objects->method('saveObject')->willReturnCallback(function (array $object, ?ObjectSaveOptions $options = null): ObjectEntity {
			$uuid = ($options?->uuid ?? 'ra-' . (count($this->agents) + 1));
			$this->agents[$uuid] = $object;
			return $this->entity(uuid: $uuid, data: $object);
		});
		$this->objects->method('deleteObject')->willReturnCallback(function (ObjectDeletion $deletion): bool {
			$this->deleted[] = $deletion->uuid;
			return true;
		});

		$test = $this;
		$callService = new class($test) {
			/**
			 * Constructor.
			 *
			 * @param RemoteAgentCoverageTest $test The test holding the answer.
			 */
			public function __construct(private readonly RemoteAgentCoverageTest $test) {
			}//end __construct()

			/**
			 * The CallService call() shape.
			 *
			 * @param ObjectEntity         $source   The source.
			 * @param string               $endpoint The endpoint.
			 * @param string               $method   The method.
			 * @param array<string, mixed> $config   The config.
			 *
			 * @return ObjectEntity The call log.
			 */
			public function call(ObjectEntity $source, string $endpoint = '', string $method = 'GET', array $config = []): ObjectEntity {
				if ($this->test->answer instanceof Throwable) {
					throw $this->test->answer;
				}

				[$status, $body, $encoding] = $this->test->answer;
				return $this->test->entity(uuid: 'log', data: ['response' => ['statusCode' => $status, 'body' => $body, 'encoding' => $encoding]]);
			}//end call()
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static function (string $id) use ($callService): object {
			if (str_ends_with($id, '\\Service\\CallService') === true) {
				return $callService;
			}

			throw new RuntimeException('not registered');
		});

		$this->a2a = new A2aClient(container: $container, objectService: $this->objects);
	}//end setUp()

	/**
	 * An ObjectEntity mock.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	public function entity(string $uuid, array $data): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);

		return $entity;
	}//end entity()

	/**
	 * A JSON-RPC answer whose result is this.
	 *
	 * @param array<string, mixed> $result The result.
	 *
	 * @return array{0: int, 1: string, 2: string}
	 */
	private static function rpcAnswer(array $result): array {
		return [200, (string) json_encode(['jsonrpc' => '2.0', 'id' => '1', 'result' => $result]), 'UTF-8'];
	}//end rpcAnswer()

	/**
	 * The remote agent service and remote tasks.
	 *
	 * @param HandoffService|null  $handoffs The handoff record.
	 * @param LoggerInterface|null $logger   The logger.
	 *
	 * @return array{0: RemoteAgentService, 1: RemoteTasks}
	 */
	private function services(?HandoffService $handoffs = null, ?LoggerInterface $logger = null): array {
		$remoteAgents = new RemoteAgentService(objectService: $this->objects, a2a: $this->a2a);
		$tasks = new RemoteTasks(
			remoteAgents: $remoteAgents,
			a2a: $this->a2a,
			handoffs: ($handoffs ?? $this->createMock(HandoffService::class)),
			logger: ($logger ?? $this->createMock(LoggerInterface::class))
		);

		return [$remoteAgents, $tasks];
	}//end services()

	/**
	 * A switched-on KvK agent on source src-kvk.
	 *
	 * @return void
	 */
	private function kvkAgent(): void {
		$this->agents['ra-1'] = ['name' => 'KvK-assistent', 'slug' => 'kvk-assistent', 'source' => 'src-kvk', 'enabled' => true];
	}//end kvkAgent()

	/**
	 * A missing name or source is refused before anything is fetched.
	 *
	 * @return void
	 */
	public function testRegisterNeedsANameAndASource(): void {
		[$remoteAgents] = $this->services();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A remote agent needs a name and an integriq source.');
		$remoteAgents->register(input: ['name' => '  ', 'source' => 'src-kvk']);
	}//end testRegisterNeedsANameAndASource()

	/**
	 * A card without a name is refused.
	 *
	 * @return void
	 */
	public function testACardWithoutANameIsRefused(): void {
		$this->answer = [200, '{"description":"x"}', 'UTF-8'];
		[$remoteAgents] = $this->services();

		$this->expectException(RemoteAgentUnavailableException::class);
		$this->expectExceptionMessage('The source did not answer with an agent card.');
		$remoteAgents->register(input: ['name' => 'Kvk', 'source' => 'src-kvk']);
	}//end testACardWithoutANameIsRefused()

	/**
	 * Listing answers only the entities, each with its id.
	 *
	 * @return void
	 */
	public function testListAnswersEveryStoredAgent(): void {
		$this->kvkAgent();
		$this->agents['ra-2'] = ['name' => 'B', 'slug' => 'b', 'source' => 'src-kvk', 'enabled' => false];
		[$remoteAgents] = $this->services();

		$list = $remoteAgents->list();

		$this->assertSame(['ra-1', 'ra-2'], array_column($list, 'id'));
		$this->assertSame('kvk-assistent', $list[0]['slug']);
	}//end testListAnswersEveryStoredAgent()

	/**
	 * Updating changes only the editable fields and keeps enabled a strict boolean.
	 *
	 * @return void
	 */
	public function testUpdateChangesOnlyEditableFields(): void {
		$this->kvkAgent();
		[$remoteAgents] = $this->services();

		$saved = $remoteAgents->update(id: 'ra-1', input: ['name' => 'Nieuw', 'source' => 'src-other', 'enabled' => 'yes']);

		$this->assertSame('ra-1', $saved['id']);
		$this->assertSame('Nieuw', $saved['name']);
		$this->assertSame('src-kvk', $saved['source']);
		$this->assertFalse($saved['enabled']);

		$saved = $remoteAgents->update(id: 'ra-1', input: ['enabled' => true]);
		$this->assertTrue($saved['enabled']);

		$this->assertNull($remoteAgents->update(id: 'ra-gone', input: ['name' => 'x']));
		$this->assertNull($remoteAgents->update(id: '', input: ['name' => 'x']));
	}//end testUpdateChangesOnlyEditableFields()

	/**
	 * Deleting removes a known agent by its uuid and answers false for an unknown one.
	 *
	 * @return void
	 */
	public function testDeleteRemovesAKnownAgent(): void {
		$this->kvkAgent();
		[$remoteAgents] = $this->services();

		$this->assertFalse($remoteAgents->delete(id: 'ra-gone'));
		$this->assertSame([], $this->deleted);
		$this->assertTrue($remoteAgents->delete(id: 'ra-1'));
		$this->assertSame(['ra-1'], $this->deleted);
	}//end testDeleteRemovesAKnownAgent()

	/**
	 * An empty handle finds nothing.
	 *
	 * @return void
	 */
	public function testAnEmptySlugFindsNothing(): void {
		$this->kvkAgent();
		[$remoteAgents] = $this->services();

		$this->assertNull($remoteAgents->findBySlug(slug: ''));
		$this->assertSame('ra-1', $remoteAgents->findBySlug(slug: 'kvk-assistent')['id']);
	}//end testAnEmptySlugFindsNothing()

	/**
	 * An unreachable source answers remote_agent_unreachable; an empty task answers task_missing.
	 *
	 * @return void
	 */
	public function testAskRefusesAnEmptyTaskAndReportsAnUnreachableAgent(): void {
		$this->kvkAgent();
		[, $tasks] = $this->services();

		$this->assertSame('task_missing', $tasks->ask(remoteAgent: 'kvk-assistent', task: '  ')['error']);

		$this->answer = new RuntimeException('connection refused');
		$answer = $tasks->ask(remoteAgent: 'kvk-assistent', task: 'Zoek op');
		$this->assertSame('remote_agent_unreachable', $answer['error']);
		$this->assertSame('The remote agent could not be reached: connection refused', $answer['message']);
	}//end testAskRefusesAnEmptyTaskAndReportsAnUnreachableAgent()

	/**
	 * A failed task answers its state as an error, with a default message when it says nothing.
	 *
	 * @return void
	 */
	public function testATerminalStateIsAnError(): void {
		$this->kvkAgent();
		[, $tasks] = $this->services();

		$this->answer = self::rpcAnswer(['kind' => 'task', 'id' => 't-1', 'status' => ['state' => 'failed']]);
		$this->assertSame(
			['error' => 'remote_task_failed', 'message' => 'The remote agent did not carry out the task.'],
			$tasks->ask(remoteAgent: 'kvk-assistent', task: 'Zoek op')
		);

		$this->answer = self::rpcAnswer(['kind' => 'task', 'id' => '', 'status' => ['state' => 'working', 'message' => ['parts' => [['text' => 'Geen id']]]]]);
		$this->assertSame(
			['error' => 'remote_task_working', 'message' => 'Geen id'],
			$tasks->ask(remoteAgent: 'kvk-assistent', task: 'Zoek op')
		);
	}//end testATerminalStateIsAnError()

	/**
	 * A base64-encoded answer is decoded; an answer without a result is refused; no source id is refused.
	 *
	 * @return void
	 */
	public function testTheClientDecodesBase64AndRefusesAMissingResult(): void {
		$body = (string) json_encode(['jsonrpc' => '2.0', 'result' => ['kind' => 'message', 'parts' => [['text' => 'Hoi']]]]);
		$this->answer = [200, base64_encode($body), 'base64'];
		$this->assertSame(['state' => 'completed', 'text' => 'Hoi', 'taskId' => ''], $this->a2a->getTask(sourceId: 'src-kvk', taskId: 't'));

		$this->answer = [200, '{"jsonrpc":"2.0"}', 'UTF-8'];
		try {
			$this->a2a->getTask(sourceId: 'src-kvk', taskId: 't');
			$this->fail('an answer without result must be refused');
		} catch (RemoteAgentUnavailableException $e) {
			$this->assertSame('The remote agent answered without a result.', $e->getMessage());
		}

		$this->expectException(RemoteAgentUnavailableException::class);
		$this->expectExceptionMessage('its integriq source is not available');
		$this->a2a->getTask(sourceId: '', taskId: 't');
	}//end testTheClientDecodesBase64AndRefusesAMissingResult()

	/**
	 * afterAsk leaves non-working results and incomplete turns alone, and logs a handoff that cannot be opened.
	 *
	 * @return void
	 */
	public function testAfterAskSkipsAndSurvivesAFailingHandoff(): void {
		$handoffs = $this->createMock(HandoffService::class);
		$handoffs->expects($this->once())->method('open')->willThrowException(new RuntimeException('store down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[RemoteTasks] The a2a handoff could not be opened: store down');
		[, $tasks] = $this->services(handoffs: $handoffs, logger: $logger);
		$working = ['status' => 'working', 'remoteAgent' => 'kvk-assistent', 'taskId' => 't-1'];

		$this->assertSame('x', $tasks->afterAsk(result: 'x', turn: new FlowTurn(agentId: 'a', conversationId: 'c', owner: 'o')));
		$this->assertSame($working, $tasks->afterAsk(result: $working, turn: new FlowTurn(agentId: '', conversationId: '', owner: '')));
		$this->assertSame($working, $tasks->afterAsk(result: $working, turn: new FlowTurn(agentId: 'a', conversationId: 'c', owner: 'o')));
	}//end testAfterAskSkipsAndSurvivesAFailingHandoff()

	/**
	 * Polling: an unreachable agent stays waiting, a failed task closes failed, a working one stays waiting.
	 *
	 * @return void
	 */
	public function testPollHandlesUnreachableFailedAndWorkingTasks(): void {
		$this->kvkAgent();
		$handoffs = $this->createMock(HandoffService::class);
		$handoffs->expects($this->once())->method('close')
			->with('h-1', 'failed', ['state' => 'rejected', 'message' => 'Nee'])
			->willReturn(true);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')
			->with('[RemoteTasks] The remote task could not be asked; trying again later', ['handoffId' => 'h-1']);
		[, $tasks] = $this->services(handoffs: $handoffs, logger: $logger);
		$handoff = ['target' => 'kvk-assistent', 'externalRef' => 't-1'];

		$this->answer = [503, '', 'UTF-8'];
		$this->assertSame('unreachable', $tasks->poll(handoffId: 'h-1', handoff: $handoff));

		$this->answer = self::rpcAnswer(['kind' => 'task', 'id' => 't-1', 'status' => ['state' => 'working']]);
		$this->assertSame('waiting', $tasks->poll(handoffId: 'h-1', handoff: $handoff));

		$this->answer = self::rpcAnswer(['kind' => 'task', 'id' => 't-1', 'status' => ['state' => 'rejected', 'message' => ['parts' => [['text' => 'Nee']]]]]);
		$this->assertSame('failed', $tasks->poll(handoffId: 'h-1', handoff: $handoff));
	}//end testPollHandlesUnreachableFailedAndWorkingTasks()
}//end class
