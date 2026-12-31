<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Handoff
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-flow-started-by-an-agent-closes-its-handoff-when-the-flow-run-ends-req-handoff-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Listener\FlowRunTerminalListener;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\Handoff\FlowHandoffs;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\Handoff\TurnHandoffs;
use OCA\Hermiq\Mcp\HermiqToolProvider;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Event\FlowRunTerminalEvent;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A flow an agent queued opens a handoff, and the run's terminal event closes it with the run's items.
 */
#[CoversClass(\OCA\Hermiq\Service\Handoff\FlowHandoffs::class)]
#[CoversClass(\OCA\Hermiq\Service\Handoff\FlowTurn::class)]
#[CoversClass(\OCA\Hermiq\Listener\FlowRunTerminalListener::class)]
#[CoversClass(\OCA\Hermiq\Service\Handoff\TurnHandoffs::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCallReporter::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolDispatch::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusal::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusals::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\GrantArgumentConstraints::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunArgumentInjector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolTraceExtra::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStepRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DryRunPreview::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\HeldMessageDraft::class)]
class FlowHandoffsTest extends TestCase {

	/**
	 * The handoff record.
	 *
	 * @var HandoffService&MockObject
	 */
	private HandoffService&MockObject $handoffs;

	/**
	 * OpenRegister's tool surface.
	 *
	 * @var ToolRegistryFacade&MockObject
	 */
	private ToolRegistryFacade&MockObject $tools;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->handoffs = $this->createMock(HandoffService::class);
		$this->tools = $this->createMock(ToolRegistryFacade::class);
	}//end setUp()

	/**
	 * The service, with the terminal event present or absent.
	 *
	 * @param bool $eventAvailable Whether OpenRegister has the event.
	 *
	 * @return FlowHandoffs
	 */
	private function flows(bool $eventAvailable = true): FlowHandoffs {
		return new FlowHandoffs(
			handoffs: $this->handoffs,
			tools: $this->tools,
			logger: $this->createMock(LoggerInterface::class),
			eventAvailable: $eventAvailable
		);
	}//end flows()

	/**
	 * A queued run in a turn with a conversation opens a flow handoff holding its run id, and the model is told.
	 *
	 * @return void
	 */
	public function testAQueuedRunOpensAFlowHandoff(): void {
		$this->handoffs->expects($this->once())->method('open')
			->with(
				[
					'kind'           => 'flow',
					'agentId'        => 'agent-1',
					'conversationId' => 'conv-1',
					'requestedBy'    => 'anne',
					'label'          => 'flow-vergunningcheck',
					'target'         => 'flow-vergunningcheck',
					'externalRef'    => 'run-42',
				]
			)
			->willReturn(['id' => 'h-1']);

		$result = $this->flows()->afterRunFlow(
			arguments: ['flowId' => 'flow-vergunningcheck'],
			result: ['runUuid' => 'run-42', 'status' => 'queued', 'queued' => true],
			turn: new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne')
		);

		$this->assertSame(
			['runUuid' => 'run-42', 'status' => 'queued', 'queued' => true, 'handoff' => 'h-1', 'note' => FlowHandoffs::RUNNING_NOTE],
			$result
		);
	}//end testAQueuedRunOpensAFlowHandoff()

	/**
	 * Without the terminal event no handoff opens, and the model is told the result will not come back.
	 *
	 * @return void
	 */
	public function testWithoutTheEventNoHandoffOpens(): void {
		$this->handoffs->expects($this->never())->method('open');

		$result = $this->flows(eventAvailable: false)->afterRunFlow(
			arguments: ['flowId' => 'flow-vergunningcheck'],
			result: ['runUuid' => 'run-42', 'status' => 'queued', 'queued' => true],
			turn: new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne')
		);

		$this->assertSame(
			'This OpenRegister cannot report when the flow ends, so its result will not come back here.',
			$result['note']
		);
		$this->assertArrayNotHasKey('handoff', $result);
	}//end testWithoutTheEventNoHandoffOpens()

	/**
	 * A turn without a conversation, a result without a run, or a failing open leaves the result as it is.
	 *
	 * @return void
	 */
	public function testNothingToDeliverToLeavesTheResultAlone(): void {
		$this->handoffs->expects($this->once())->method('open')->willThrowException(new RuntimeException('no register'));
		$flows = $this->flows();
		$queued = ['runUuid' => 'run-42', 'queued' => true];

		$this->assertSame($queued, $flows->afterRunFlow(arguments: [], result: $queued, turn: new FlowTurn(agentId: 'agent-1', conversationId: '', owner: 'anne')));
		$this->assertSame(['error' => 'x'], $flows->afterRunFlow(arguments: [], result: ['error' => 'x'], turn: new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne')));
		$this->assertSame($queued, $flows->afterRunFlow(arguments: [], result: $queued, turn: new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne')));
	}//end testNothingToDeliverToLeavesTheResultAlone()

	/**
	 * A completed run closes its handoff as done with the run's items, read through flowRunStatus.
	 *
	 * @return void
	 */
	public function testACompletedRunClosesWithItsItems(): void {
		$this->handoffs->method('waitingFor')->with('flow', 'run-42')->willReturn('h-1');
		$this->tools->expects($this->once())->method('invokeTool')
			->with('openregister.flowRunStatus', ['runUuid' => 'run-42'])
			->willReturn(['result' => ['found' => true, 'status' => 'completed', 'items' => [['vergunningVereist' => true]]], 'isError' => false]);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'done', ['items' => [['vergunningVereist' => true]]])
			->willReturn(true);

		$this->assertTrue($this->flows()->closeForRun(runUuid: 'run-42', status: 'completed'));
	}//end testACompletedRunClosesWithItsItems()

	/**
	 * A failed or stopped run closes its handoff as failed with the status.
	 *
	 * @return void
	 */
	public function testAFailedRunClosesAsFailed(): void {
		$this->handoffs->method('waitingFor')->willReturn('h-1');
		$this->tools->method('invokeTool')->willReturn(['result' => ['error' => 'gone'], 'isError' => true]);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'failed', ['status' => 'dead_letter', 'outcome' => null])
			->willReturn(true);

		$this->assertTrue($this->flows()->closeForRun(runUuid: 'run-42', status: 'dead_letter'));
	}//end testAFailedRunClosesAsFailed()

	/**
	 * A run that ended at an End step is stored as `stopped`; OpenRegister reads
	 * it as `completed`, and so does the handoff: done, with the run's items.
	 *
	 * @return void
	 */
	public function testARunThatEndedAtAnEndStepClosesAsDone(): void {
		$this->handoffs->method('waitingFor')->willReturn('h-1');
		$this->tools->method('invokeTool')->willReturn([
			'result' => [
				'found' => true,
				'status' => 'stopped',
				'outcome' => 'completed',
				'items' => [['json' => ['uitkomst' => 'vergunning verleend']]],
				'log' => [['transition' => 'e1', 'type' => 'openregister.end', 'status' => 'stopped']],
			],
			'isError' => false,
		]);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'done', ['items' => [['json' => ['uitkomst' => 'vergunning verleend']]]])
			->willReturn(true);

		$this->assertTrue(condition: $this->flows()->closeForRun(runUuid: 'run-42', status: 'stopped'));
	}//end testARunThatEndedAtAnEndStepClosesAsDone()

	/**
	 * The first terminal event of an End step comes before its log entry is
	 * saved: the handoff keeps waiting for the event that settles it.
	 *
	 * @return void
	 */
	public function testAStopNotYetInTheLogKeepsTheHandoffWaiting(): void {
		$this->handoffs->method('waitingFor')->willReturn('h-1');
		$this->tools->method('invokeTool')->willReturn([
			'result' => [
				'found' => true,
				'status' => 'stopped',
				'outcome' => 'stopped',
				'log' => [['transition' => 'w1', 'type' => 'openregister.wait', 'status' => 'completed']],
			],
			'isError' => false,
		]);
		$this->handoffs->expects($this->never())->method('close');

		$this->assertFalse(condition: $this->flows()->closeForRun(runUuid: 'run-42', status: 'stopped'));
	}//end testAStopNotYetInTheLogKeepsTheHandoffWaiting()

	/**
	 * An oversight check that stopped the run is not a clean end: failed.
	 *
	 * @return void
	 */
	public function testAnOversightStopClosesAsFailed(): void {
		$this->handoffs->method('waitingFor')->willReturn('h-1');
		$this->tools->method('invokeTool')->willReturn([
			'result' => [
				'found' => true,
				'status' => 'stopped',
				'outcome' => 'stopped',
				'log' => [['transition' => 'c1', 'status' => 'stopped', 'checkId' => 'four-eyes']],
			],
			'isError' => false,
		]);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-1', 'failed', ['status' => 'stopped', 'outcome' => 'stopped'])
			->willReturn(true);

		$this->assertTrue(condition: $this->flows()->closeForRun(runUuid: 'run-42', status: 'stopped'));
	}//end testAnOversightStopClosesAsFailed()

	/**
	 * A run no agent waits for closes nothing.
	 *
	 * @return void
	 */
	public function testARunNobodyWaitsForClosesNothing(): void {
		$this->handoffs->method('waitingFor')->willReturn(null);
		$this->tools->expects($this->never())->method('invokeTool');
		$this->handoffs->expects($this->never())->method('close');

		$this->assertFalse($this->flows()->closeForRun(runUuid: 'run-7', status: 'completed'));
	}//end testARunNobodyWaitsForClosesNothing()

	/**
	 * The listener closes on the terminal event and ignores every other event.
	 *
	 * @return void
	 */
	public function testTheListenerClosesOnTheTerminalEventOnly(): void {
		$flows = $this->createMock(FlowHandoffs::class);
		$flows->expects($this->once())->method('closeForRun')->with('run-42', 'completed');
		$listener = new FlowRunTerminalListener(flowHandoffs: $flows, logger: $this->createMock(LoggerInterface::class));

		$listener->handle(new FlowRunTerminalEvent(runUuid: 'run-42', status: 'completed'));
		$listener->handle(new Event());
	}//end testTheListenerClosesOnTheTerminalEventOnly()

	/**
	 * The invoker hands a queued runFlow result to the flow handoffs, with the turn's agent, conversation and owner.
	 *
	 * @return void
	 */
	public function testTheInvokerOpensTheHandoffOfAQueuedRun(): void {
		$this->tools->method('invokeTool')->willReturn(['result' => ['runUuid' => 'run-42', 'queued' => true], 'isError' => false]);
		$this->handoffs->expects($this->once())->method('open')
			->with($this->callback(static fn (array $h): bool => $h['agentId'] === 'agent-1' && $h['conversationId'] === 'conv-1' && $h['requestedBy'] === 'alice' && $h['externalRef'] === 'run-42'))
			->willReturn(['id' => 'h-1']);

		$invoker = new FacadeToolInvoker(
			facade: $this->tools,
			agentId: 'agent-1',
			mcpIdByName: ['openregister_runFlow' => 'openregister.runFlow'],
			ownerUid: 'alice',
			handoffs: new TurnHandoffs(flows: $this->flows(), remoteTasks: $this->createMock(RemoteTasks::class)),
			conversationId: 'conv-1'
		);

		$out = json_decode($invoker->openregister_runFlow(flowId: 'flow-vergunningcheck'), true);

		$this->assertSame('h-1', $out['handoff']);
		$this->assertSame(FlowHandoffs::RUNNING_NOTE, $out['note']);
	}//end testTheInvokerOpensTheHandoffOfAQueuedRun()

	/**
	 * A working remote task becomes an a2a handoff through the same hook; another tool's result passes untouched.
	 *
	 * @return void
	 */
	public function testTheHookRoutesRemoteTasksAndLeavesOtherToolsAlone(): void {
		$remote = $this->createMock(RemoteTasks::class);
		$turn = new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne');
		$remote->expects($this->once())->method('afterAsk')
			->with(['status' => 'working', 'taskId' => 't-9'], $turn)
			->willReturn(['status' => 'working', 'taskId' => 't-9', 'handoff' => 'h-2']);
		$hook = new TurnHandoffs(flows: $this->flows(), remoteTasks: $remote);

		$this->assertSame('h-2', $hook->afterToolCall(toolId: 'hermiq.askRemoteAgent', arguments: [], result: ['status' => 'working', 'taskId' => 't-9'], turn: $turn)['handoff']);
		$this->assertSame(['x' => 1], $hook->afterToolCall(toolId: 'hermiq.webFetch', arguments: [], result: ['x' => 1], turn: $turn));
	}//end testTheHookRoutesRemoteTasksAndLeavesOtherToolsAlone()

	/**
	 * askRemoteAgent is a default-denied external tool, and a grant naming one remote agent refuses another before anything is sent.
	 *
	 * @return void
	 */
	public function testAskRemoteAgentIsExternalAndHonoursAGrantForOneAgent(): void {
		$descriptor = null;
		foreach ((new \ReflectionClassConstant(HermiqToolProvider::class, 'TOOL_DESCRIPTORS'))->getValue() as $tool) {
			if ($tool['id'] === 'hermiq.askRemoteAgent') {
				$descriptor = $tool;
			}
		}

		$this->assertSame('external', $descriptor['reach']);
		$this->assertTrue($descriptor['destructiveHint']);
		$this->assertFalse($descriptor['readOnlyHint']);
		$this->assertFalse($descriptor['idempotentHint']);
		$this->assertSame('create', $descriptor['scope']);
		$this->assertSame(['remoteAgent', 'task'], $descriptor['inputSchema']['required']);

		$this->tools->expects($this->never())->method('invokeTool');
		$invoker = new FacadeToolInvoker(
			facade: $this->tools,
			mcpIdByName: ['hermiq_askRemoteAgent' => 'hermiq.askRemoteAgent'],
			argumentConstraints: (new ToolGrantResolver())->argumentConstraints(grants: ['hermiq.askRemoteAgent?remoteAgent=kvk-assistent']),
			ownerUid: 'alice'
		);

		$out = json_decode($invoker->hermiq_askRemoteAgent(remoteAgent: 'other-agent', task: 'x'), true);

		$this->assertSame('grant_constraint_violated', $out['error']);
	}//end testAskRemoteAgentIsExternalAndHonoursAGrantForOneAgent()

	/**
	 * A non-array result is no run, a given label names the handoff, and a
	 * stopped run whose record cannot be read closes as failed.
	 *
	 * @return void
	 */
	public function testAScalarResultALabelAndAnUnreadableStoppedRun(): void {
		$turn = new FlowTurn(agentId: 'agent-1', conversationId: 'conv-1', owner: 'anne');
		$this->assertSame('queued', $this->flows()->afterRunFlow(arguments: [], result: 'queued', turn: $turn));

		$this->handoffs->expects($this->once())->method('open')
			->with($this->callback(static fn (array $h): bool => $h['label'] === 'Permit check' && $h['target'] === 'flow-1'))
			->willReturn(['id' => 'h-2']);
		$this->assertSame('h-2', $this->flows()->afterRunFlow(arguments: ['flowId' => 'flow-1', 'label' => ' Permit check '], result: ['runUuid' => 'run-1'], turn: $turn)['handoff']);

		$this->handoffs->method('waitingFor')->willReturn('h-2');
		$this->tools->method('invokeTool')->willReturn(['isError' => true]);
		$this->handoffs->expects($this->once())->method('close')
			->with('h-2', 'failed', ['status' => 'stopped', 'outcome' => null])
			->willReturn(true);
		$this->assertTrue($this->flows()->closeForRun(runUuid: 'run-1', status: 'stopped'));
	}//end testAScalarResultALabelAndAnUnreadableStoppedRun()
}//end class
