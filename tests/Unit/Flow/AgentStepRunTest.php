<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Flow;

use OCA\Hermiq\Flow\AgentStepRun;
use PHPUnit\Framework\TestCase;

/**
 * An agent step run reads the agent, organisation and output key from the step configuration.
 *
 * @covers \OCA\Hermiq\Flow\AgentStepRun
 */
final class AgentStepRunTest extends TestCase {
	public function testTheAgentIdIsTrimmed(): void {
		$run = new AgentStepRun(['agentId' => '  reporter '], 'alice');

		$this->assertSame('reporter', $run->agentId());
		$this->assertSame('alice', $run->owner);
	}

	public function testTheAgentKeyIsUsedWhenThereIsNoAgentId(): void {
		$this->assertSame('writer', (new AgentStepRun(['agent' => 'writer'], 'alice'))->agentId());
	}

	public function testTheAgentIdWinsOverTheAgentKey(): void {
		$this->assertSame('first', (new AgentStepRun(['agentId' => 'first', 'agent' => 'second'], 'alice'))->agentId());
	}

	public function testWithoutAnAgentTheIdIsEmpty(): void {
		$this->assertSame('', (new AgentStepRun([], 'alice'))->agentId());
	}

	public function testTheOrganisationIsEmptyWhenTheStepNamesNone(): void {
		$this->assertSame('', (new AgentStepRun([], 'alice'))->organisation());
		$this->assertSame('acme', (new AgentStepRun(['organisation' => 'acme'], 'alice'))->organisation());
	}

	public function testTheAnswerIsStoredUnderResultByDefault(): void {
		$this->assertSame('result', (new AgentStepRun([], 'alice'))->outputKey());
		$this->assertSame('summary', (new AgentStepRun(['output' => 'summary'], 'alice'))->outputKey());
	}
}
