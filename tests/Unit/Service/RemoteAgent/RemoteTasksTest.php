<?php

/**
 * Unit tests for RemoteTasks, the paths the coverage test leaves out.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\RemoteAgent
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
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-a-remote-task-travels-through-integriq-and-may-finish-later-req-a2a-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\RemoteAgent;

use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\RemoteAgent\A2aClient;
use OCA\Hermiq\Service\RemoteAgent\RemoteAgentService;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the completed, working and settled paths of a remote task.
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-a-remote-task-travels-through-integriq-and-may-finish-later-req-a2a-003
 */
class RemoteTasksTest extends TestCase {

	/**
	 * The registered remote agents.
	 *
	 * @var RemoteAgentService&MockObject
	 */
	private RemoteAgentService $remoteAgents;

	/**
	 * The A2A client.
	 *
	 * @var A2aClient&MockObject
	 */
	private A2aClient $a2a;

	/**
	 * The handoff record.
	 *
	 * @var HandoffService&MockObject
	 */
	private HandoffService $handoffs;

	/**
	 * The service under test.
	 *
	 * @var RemoteTasks
	 */
	private RemoteTasks $tasks;

	/**
	 * Set up the service with mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->remoteAgents = $this->createMock(RemoteAgentService::class);
		$this->a2a = $this->createMock(A2aClient::class);
		$this->handoffs = $this->createMock(HandoffService::class);
		$this->tasks = new RemoteTasks(
			remoteAgents: $this->remoteAgents,
			a2a: $this->a2a,
			handoffs: $this->handoffs,
			logger: $this->createStub(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * Find the agent by its trimmed handle.
	 *
	 * @param array<string, mixed>|null $agent The agent to find.
	 *
	 * @return void
	 */
	private function findAgent(?array $agent): void {
		$this->remoteAgents->method('findBySlug')->willReturn($agent);
	}//end findAgent()

	/**
	 * A switched-off or unknown agent is refused and nothing is sent.
	 *
	 * @return void
	 */
	public function testSwitchedOffOrUnknownAgentIsRefused(): void {
		$this->a2a->expects($this->never())->method('sendMessage');

		$this->findAgent(['slug' => 'kvk', 'name' => 'KvK', 'source' => 's', 'enabled' => false]);
		$off = $this->tasks->ask(remoteAgent: 'kvk', task: 'Zoek op');
		$this->assertSame('remote_agent_unavailable', $off['error']);
		$this->assertSame('No switched-on remote agent "kvk".', $off['message']);
	}//end testSwitchedOffOrUnknownAgentIsRefused()

	/**
	 * A completed answer comes back as text at once.
	 *
	 * @return void
	 */
	public function testCompletedAnswerComesBackAtOnce(): void {
		$this->findAgent(['slug' => 'kvk', 'name' => 'KvK', 'source' => 'src-1', 'enabled' => true]);
		$this->a2a->expects($this->once())->method('sendMessage')
			->with('src-1', 'Zoek op', $this->matchesRegularExpression('/^[0-9a-f]{32}$/'))
			->willReturn(['state' => 'completed', 'text' => 'Gevonden', 'taskId' => 't-1']);

		$this->assertSame(
			['status' => 'completed', 'remoteAgent' => 'kvk', 'answer' => 'Gevonden'],
			$this->tasks->ask(remoteAgent: 'kvk', task: 'Zoek op')
		);
	}//end testCompletedAnswerComesBackAtOnce()

	/**
	 * A task still working is answered with its id and the agent's label.
	 *
	 * @return void
	 */
	public function testWorkingTaskIsAnsweredWithItsId(): void {
		$this->findAgent(['slug' => 'kvk', 'name' => 'KvK-assistent', 'source' => 'src-1', 'enabled' => true]);
		$this->a2a->method('sendMessage')->willReturn(['state' => 'working', 'text' => '', 'taskId' => 't-9']);

		$this->assertSame(
			['status' => 'working', 'remoteAgent' => 'kvk', 'label' => 'KvK-assistent', 'taskId' => 't-9'],
			$this->tasks->ask(remoteAgent: 'kvk', task: 'Zoek op')
		);
	}//end testWorkingTaskIsAnsweredWithItsId()

	/**
	 * A working task in a complete turn opens an a2a handoff and tells the model.
	 *
	 * @return void
	 */
	public function testAfterAskOpensAnA2aHandoffForAWorkingTask(): void {
		$this->handoffs->expects($this->once())->method('open')
			->with(
				[
					'kind' => 'a2a',
					'agentId' => 'agent-1',
					'conversationId' => 'conv-1',
					'requestedBy' => 'alice',
					'label' => 'KvK-assistent',
					'target' => 'kvk',
					'externalRef' => 't-9',
				]
			)
			->willReturn(['id' => 'h-42']);

		$result = $this->tasks->afterAsk(
			result: ['status' => 'working', 'remoteAgent' => 'kvk', 'label' => 'KvK-assistent', 'taskId' => 't-9'],
			turn: new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'alice')
		);

		$this->assertSame('h-42', $result['handoff']);
		$this->assertSame(RemoteTasks::WORKING_NOTE, $result['note']);
		$this->assertSame('t-9', $result['taskId']);
	}//end testAfterAskOpensAnA2aHandoffForAWorkingTask()

	/**
	 * Polling closes the handoff done with the answer when the task completed.
	 *
	 * @return void
	 */
	public function testPollClosesADoneHandoffWhenTheTaskCompleted(): void {
		$this->findAgent(['slug' => 'kvk', 'name' => 'KvK', 'source' => 'src-1', 'enabled' => true]);
		$this->a2a->expects($this->once())->method('getTask')->with('src-1', 't-9')
			->willReturn(['state' => 'completed', 'text' => 'Klaar']);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'done', ['answer' => 'Klaar'])
			->willReturn(true);

		$this->assertSame(
			'done',
			$this->tasks->poll(handoffId: 'h-1', handoff: ['target' => 'kvk', 'externalRef' => 't-9'])
		);
	}//end testPollClosesADoneHandoffWhenTheTaskCompleted()

	/**
	 * Polling closes the handoff failed when the remote agent was removed.
	 *
	 * @return void
	 */
	public function testPollFailsTheHandoffWhenTheAgentWasRemoved(): void {
		$this->findAgent(null);
		$this->a2a->expects($this->never())->method('getTask');
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'failed', ['message' => 'The remote agent was removed.'])
			->willReturn(true);

		$this->assertSame(
			'failed',
			$this->tasks->poll(handoffId: 'h-1', handoff: ['target' => 'gone', 'externalRef' => 't-9'])
		);
	}//end testPollFailsTheHandoffWhenTheAgentWasRemoved()
}//end class
