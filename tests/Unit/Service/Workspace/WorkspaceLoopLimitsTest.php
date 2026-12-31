<?php

/**
 * The workspace git tools leave the tool loop's limits as they were.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Workspace
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-iteration-cap-is-not-raised
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Agent\AgentAvailability;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Pins the per-turn tool-call cap and the runner's per-turn wall clock.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-iteration-cap-is-not-raised
 */
class WorkspaceLoopLimitsTest extends TestCase {

	/**
	 * The tool loop stops after 10 tool calls a turn by default, and no agent can ask for more than 100.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-iteration-cap-is-not-raised
	 *
	 * @return void
	 */
	public function testTheToolCallCapIsUnchanged(): void {
		$this->assertSame(expected: 10, actual: AgentAvailability::DEFAULT_MAX_TOOL_CALLS);
		$this->assertSame(expected: 100, actual: AgentAvailability::MAX_TOOL_CALLS);

		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['maxToolCalls' => 1000]);

		$this->assertSame(expected: 100, actual: (new AgentAvailability())->maxToolCalls(agent: $agent));

	}//end testTheToolCallCapIsUnchanged()

	/**
	 * A turn of the llm-runner still has a wall clock of 120 seconds, in the runner and in its process pool.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-iteration-cap-is-not-raised
	 *
	 * @return void
	 */
	public function testThePerTurnWallClockIsUnchanged(): void {
		$src = dirname(path: __DIR__, levels: 4) . '/exapp/llm-runner/src/';

		$runner = (string)file_get_contents(filename: $src . 'runner.js');
		$this->assertStringContainsString(
			needle: "const DEFAULT_TIMEOUT_MS = Number(process.env.RUNNER_TIMEOUT_MS || '120000')",
			haystack: $runner
		);

		$pool = (string)file_get_contents(filename: $src . 'pool.js');
		$this->assertStringContainsString(needle: 'turnTimeoutMs: options.turnTimeoutMs || 120000,', haystack: $pool);

	}//end testThePerTurnWallClockIsUnchanged()
}//end class
