<?php

/**
 * GrantArgumentConstraints: which calls an argument-scoped grant refuses, how the
 * refusal reads to the model and to the trace, and which calls a waiver covers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\Hermiq\Service\Engine\GrantArgumentConstraints;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\ToolCall;
use OCA\Hermiq\Service\Engine\ToolRefusal;
use OCA\Hermiq\Service\Engine\ToolRefusals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GrantArgumentConstraints::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolRefusal::class)]
#[UsesClass(ToolRefusals::class)]
class GrantArgumentConstraintsTest extends TestCase {

	private const PINNED = [
		'openregister.flow.run' => [
			['flowId' => ['mode' => 'pin', 'values' => ['flow-a']]],
		],
	];

	private function constraints(array $constraints = [], array $waived = []): GrantArgumentConstraints {
		return new GrantArgumentConstraints(
			refusals: new ToolRefusals(trace: null, channel: null),
			constraints: $constraints,
			waivedSets: $waived,
		);
	}//end constraints()

	public function testNoConstraintsAtAllEnforcesNothing(): void {
		$this->assertNull($this->constraints()->violationFor('openregister.flow.run', ['flowId' => 'x']));
	}//end testNoConstraintsAtAllEnforcesNothing()

	public function testAToolNoGrantMentionsIsUnconstrained(): void {
		$result = $this->constraints(self::PINNED)->violationFor('openregister.object.search', ['q' => 'x']);

		$this->assertNull($result);
	}//end testAToolNoGrantMentionsIsUnconstrained()

	public function testAPinnedArgumentThatDiffersIsAViolation(): void {
		$result = $this->constraints(self::PINNED)->violationFor('openregister.flow.run', ['flowId' => 'flow-b']);

		$this->assertSame(['argument' => 'flowId', 'mode' => 'pin', 'values' => ['flow-a']], $result);
	}//end testAPinnedArgumentThatDiffersIsAViolation()

	public function testAPinnedArgumentThatMatchesConforms(): void {
		$result = $this->constraints(self::PINNED)->violationFor('openregister.flow.run', ['flowId' => 'flow-a']);

		$this->assertNull($result);
	}//end testAPinnedArgumentThatMatchesConforms()

	public function testAMissingConstrainedArgumentIsAViolation(): void {
		$result = $this->constraints(self::PINNED)->violationFor('openregister.flow.run', []);

		$this->assertSame('flowId', $result['argument']);
	}//end testAMissingConstrainedArgumentIsAViolation()

	public function testAStructuredValueCannotSatisfyAScalarConstraint(): void {
		$result = $this->constraints(self::PINNED)->violationFor('openregister.flow.run', ['flowId' => ['flow-a']]);

		$this->assertNotNull($result);
	}//end testAStructuredValueCannotSatisfyAScalarConstraint()

	public function testAnyAlternativeThatConformsPermitsTheCall(): void {
		$constraints = [
			'openregister.flow.run' => [
				['flowId' => ['mode' => 'pin', 'values' => ['flow-a']]],
				['flowId' => ['mode' => 'set', 'values' => ['flow-b', 'flow-c']]],
			],
		];

		$this->assertNull($this->constraints($constraints)->violationFor('openregister.flow.run', ['flowId' => 'flow-c']));
		$this->assertSame(
			'pin',
			$this->constraints($constraints)->violationFor('openregister.flow.run', ['flowId' => 'zzz'])['mode']
		);
	}//end testAnyAlternativeThatConformsPermitsTheCall()

	public function testARefusalKeepsTheFacadeOutAndNamesTheArgument(): void {
		$violation = ['argument' => 'flowId', 'mode' => 'set', 'values' => ['flow-a', 'flow-b']];
		$call = new ToolCall(toolId: 'openregister.flow.run', arguments: ['flowId' => 'zzz']);

		$decoded = json_decode($this->constraints(self::PINNED)->refuse($call, $violation), true);

		$this->assertFalse($decoded['ok']);
		$this->assertTrue($decoded['isError']);
		$this->assertSame('grant_constraint_violated', $decoded['error']);
		$this->assertSame('openregister.flow.run', $decoded['toolId']);
		$this->assertSame("Argument 'flowId' is not permitted by this agent's grant.", $decoded['message']);
	}//end testARefusalKeepsTheFacadeOutAndNamesTheArgument()

	public function testARefusalIsRecordedInTheTraceWithThePermittedValues(): void {
		$trace = new RunTraceCollector();
		$guard = new GrantArgumentConstraints(refusals: new ToolRefusals(trace: $trace, channel: null));
		$violation = ['argument' => 'flowId', 'mode' => 'set', 'values' => ['flow-a', 'flow-b']];

		$guard->refuse(new ToolCall(toolId: 'openregister.flow.run', arguments: ['flowId' => 'zzz']), $violation);

		$encoded = json_encode($trace->toArray());
		$this->assertStringContainsString('grant_constraint_violated', (string)$encoded);
		$this->assertStringContainsString('flow-b', (string)$encoded);
	}//end testARefusalIsRecordedInTheTraceWithThePermittedValues()

	public function testAComputerActionIsNeverWaived(): void {
		$waived = [];
		foreach (ComputerToolDescriptors::ACTION_IDS as $id) {
			$waived[$id] = [[]];
		}

		$guard = $this->constraints([], $waived);
		foreach (ComputerToolDescriptors::ACTION_IDS as $id) {
			$this->assertFalse($guard->waivable($id, []));
		}
	}//end testAComputerActionIsNeverWaived()

	public function testWithoutWaiversNothingIsWaivable(): void {
		$this->assertFalse($this->constraints()->waivable('openregister.flow.run', ['flowId' => 'flow-a']));
	}//end testWithoutWaiversNothingIsWaivable()

	public function testAToolWithoutAWaivedEntryIsNotWaivable(): void {
		$waived = ['openregister.flow.run' => [['flowId' => ['mode' => 'pin', 'values' => ['flow-a']]]]];

		$this->assertFalse($this->constraints([], $waived)->waivable('openregister.object.delete', []));
	}//end testAToolWithoutAWaivedEntryIsNotWaivable()

	public function testAWaivedEntryCoversOnlyTheInvocationItNames(): void {
		$waived = ['openregister.flow.run' => [['flowId' => ['mode' => 'pin', 'values' => ['flow-a']]]]];
		$guard = $this->constraints([], $waived);

		$this->assertTrue($guard->waivable('openregister.flow.run', ['flowId' => 'flow-a']));
		$this->assertFalse($guard->waivable('openregister.flow.run', ['flowId' => 'flow-b']));
	}//end testAWaivedEntryCoversOnlyTheInvocationItNames()
}//end class
