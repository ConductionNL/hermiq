<?php

/**
 * Unit tests: every agent-memory tool call shows up in the run trace.
 *
 * A call to `hermiq.rememberMemory`, `hermiq.recallMemory` or
 * `hermiq.forgetMemory` goes through FacadeToolInvoker like any other tool, so
 * the run's trace timeline carries exactly one `tool` step for it, with the
 * same fields as any other tool step, and the facade receives the run's agent
 * id so the memory is keyed to the agent that wrote it.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-memory/spec.md#requirement-memory-tool-governance-is-fully-inherited-not-reimplemented
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A memory tool call is one `tool` step in the run trace.
 *
 * @spec openspec/specs/agent-memory/spec.md#requirement-memory-tool-governance-is-fully-inherited-not-reimplemented
 */
class FacadeToolInvokerMemoryTraceTest extends TestCase {

	/**
	 * The three memory tools, by function name and registry id.
	 *
	 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	public static function memoryTools(): array {
		return [
			'remember' => ['hermiq_rememberMemory', 'hermiq.rememberMemory', ['content' => 'Prefers short answers']],
			'recall'   => ['hermiq_recallMemory', 'hermiq.recallMemory', ['query' => 'answers']],
			'forget'   => ['hermiq_forgetMemory', 'hermiq.forgetMemory', ['id' => 'mem-1']],
		];

	}//end memoryTools()

	/**
	 * A memory tool call appears as exactly one `tool` step, like any other tool.
	 *
	 * @param string               $function  The function name the model calls.
	 * @param string               $toolId    The registry id.
	 * @param array<string, mixed> $arguments The call's arguments.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-memory-tool-governance-is-fully-inherited-not-reimplemented
	 */
	#[DataProvider('memoryTools')]
	public function testAMemoryToolCallIsOneToolStepInTheTrace(string $function, string $toolId, array $arguments): void {
		$seen = [];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('invokeTool')->willReturnCallback(
			static function (string $id, array $args) use (&$seen): array {
				$seen = ['id' => $id, 'args' => $args];
				return ['result' => ['ok' => true], 'isError' => false];
			}
		);

		$trace = new RunTraceCollector();
		$invoker = new FacadeToolInvoker(
			facade: $facade,
			trace: $trace,
			agentId: 'agent-7',
			mcpIdByName: [$function => $toolId]
		);

		$invoker->$function(...$arguments);

		$steps = $trace->toArray();
		$this->assertCount(1, $steps);
		$this->assertSame('tool', $steps[0]['type']);
		$this->assertSame($function, $steps[0]['name']);
		$this->assertSame('ok', $steps[0]['outcome']);
		$this->assertArrayHasKey('startedAt', $steps[0]);
		$this->assertArrayHasKey('endedAt', $steps[0]);
		$this->assertIsInt($steps[0]['durationMs']);

		$this->assertSame($function, $seen['id']);
		$this->assertSame('agent-7', $seen['args']['agentId']);

	}//end testAMemoryToolCallIsOneToolStepInTheTrace()
}//end class
