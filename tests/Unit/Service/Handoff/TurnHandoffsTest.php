<?php

/**
 * Hermiq TurnHandoffsTest.
 *
 * After a tool call, only the run-flow and ask-remote-agent tools hand off; every other result passes through unchanged.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Service\Handoff\FlowHandoffs;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\TurnHandoffs;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Handoff\TurnHandoffs
 */
final class TurnHandoffsTest extends TestCase {

	public function testARunFlowResultGoesToTheFlowHandoffs(): void {
		$turn  = new FlowTurn('agent-1', 'conversation-1', 'alice');
		$flows = $this->createMock(originalClassName: FlowHandoffs::class);
		$flows->expects($this->once())->method('afterRunFlow')
			->with(['flow' => 'f1'], ['ok' => true], $turn)
			->willReturn('from-flows');
		$remote = $this->createMock(originalClassName: RemoteTasks::class);
		$remote->expects($this->never())->method('afterAsk');

		$handoffs = new TurnHandoffs($flows, $remote);

		$this->assertSame('from-flows', $handoffs->afterToolCall(TurnHandoffs::RUN_FLOW, ['flow' => 'f1'], ['ok' => true], $turn));
	}//end testARunFlowResultGoesToTheFlowHandoffs()

	public function testAnAskRemoteAgentResultGoesToTheRemoteTasks(): void {
		$turn  = new FlowTurn('agent-1', 'conversation-1', 'alice');
		$flows = $this->createMock(originalClassName: FlowHandoffs::class);
		$flows->expects($this->never())->method('afterRunFlow');
		$remote = $this->createMock(originalClassName: RemoteTasks::class);
		$remote->expects($this->once())->method('afterAsk')->with('answer', $turn)->willReturn('from-remote');

		$handoffs = new TurnHandoffs($flows, $remote);

		$this->assertSame('from-remote', $handoffs->afterToolCall(TurnHandoffs::ASK_REMOTE_AGENT, [], 'answer', $turn));
	}//end testAnAskRemoteAgentResultGoesToTheRemoteTasks()

	public function testAnyOtherToolResultPassesThroughUnchanged(): void {
		$turn  = new FlowTurn('agent-1', 'conversation-1', 'alice');
		$flows = $this->createMock(originalClassName: FlowHandoffs::class);
		$flows->expects($this->never())->method('afterRunFlow');
		$remote = $this->createMock(originalClassName: RemoteTasks::class);
		$remote->expects($this->never())->method('afterAsk');
		$result = ['rows' => [1, 2]];

		$handoffs = new TurnHandoffs($flows, $remote);

		$this->assertSame($result, $handoffs->afterToolCall('hermiq.somethingElse', [], $result, $turn));
	}//end testAnyOtherToolResultPassesThroughUnchanged()
}//end class
