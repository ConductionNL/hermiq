<?php

/**
 * A governed tool call runs inside OpenRegister's acting-agent frame, so the
 * audit row it writes names this run's agent (openregister#13523).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://hermiq.app
 *
 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-a-governed-tool-call-names-its-agent-on-openregisters-audit-row
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\FacadeCall;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Audit\ActingAgentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Engine\FacadeToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCallReporter::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolDispatch::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunArgumentInjector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolTraceExtra::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStepRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DryRunPreview::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\HeldMessageDraft::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusals::class)]
class FacadeToolInvokerActingAgentTest extends TestCase {

	/**
	 * Dispatch one call and return the acting agent OpenRegister saw during it.
	 *
	 * @param string|null $agentId The run's agent.
	 *
	 * @return string|null
	 */
	private function agentSeenBy(?string $agentId): ?string {
		$seen   = 'not called';
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('invokeTool')->willReturnCallback(
			static function () use (&$seen): array {
				$seen = ActingAgentContext::active();
				return ['result' => ['id' => 'r-1'], 'isError' => false];
			}
		);

		$invoker = new FacadeToolInvoker(facade: $facade, agentId: $agentId);
		$method  = new ReflectionMethod($invoker, 'dispatchToFacade');
		$method->setAccessible(true);
		$method->invoke($invoker, 'demo_list', new FacadeCall(arguments: ['limit' => 2]));

		return $seen;
	}//end agentSeenBy()

	/**
	 * With an agent, OpenRegister sees it for the length of the call only.
	 *
	 * @return void
	 */
	public function testTheCallRunsUnderTheRunsAgent(): void {
		$this->assertSame('agent-uuid-7', $this->agentSeenBy(agentId: 'agent-uuid-7'));
		$this->assertNull(ActingAgentContext::active());
	}//end testTheCallRunsUnderTheRunsAgent()

	/**
	 * Without an agent (agent-less chat) no frame is opened.
	 *
	 * @return void
	 */
	public function testAnAgentLessCallOpensNoFrame(): void {
		$this->assertNull($this->agentSeenBy(agentId: null));
		$this->assertNull($this->agentSeenBy(agentId: ''));
	}//end testAnAgentLessCallOpensNoFrame()

	/**
	 * A tool that throws still closes the frame.
	 *
	 * @return void
	 */
	public function testAThrowingToolClosesTheFrame(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willThrowException(new RuntimeException('boom'));

		$invoker = new FacadeToolInvoker(facade: $facade, agentId: 'agent-uuid-7');
		$method  = new ReflectionMethod($invoker, 'dispatchToFacade');
		$method->setAccessible(true);
		try {
			$method->invoke($invoker, 'demo_list', new FacadeCall(arguments: []));
		} catch (RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertNull(ActingAgentContext::active());
	}//end testAThrowingToolClosesTheFrame()
}//end class
