<?php

/**
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/remote-agents/spec.md#scenario-an-approval-before-the-task-leaves
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A remote-agent task the organisation's guardrail policy classifies as confirm waits for a reviewer.
 */
#[CoversClass(\OCA\Hermiq\Service\Engine\FacadeToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\OutboundToolRule::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ConfirmRefusal::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FunctionInfoBuilder::class)]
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
class FacadeToolInvokerRemoteAgentApprovalTest extends TestCase {

	/**
	 * The facade calls made.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/**
	 * An invoker for `hermiq.askRemoteAgent`.
	 *
	 * @param array<string, string> $policy The organisation's classification.
	 *
	 * @return FacadeToolInvoker
	 */
	private function invoker(array $policy): FacadeToolInvoker {
		$facade = $this->createMock(type: ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturnCallback(
			function (string $toolId): array {
				$this->calls[] = $toolId;
				return ['result' => ['status' => 'completed'], 'isError' => false];
			}
		);
		$approval = new ObjectEntity();
		$approval->setUuid('appr-7');
		$approval->setObject(['status' => 'pending']);
		$approvals = $this->createMock(type: ApprovalService::class);
		$approvals->method('ensurePendingApprovalForToolCall')->willReturn($approval);

		return new FacadeToolInvoker(
			facade: $facade,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: ['hermiq_askRemoteAgent' => 'hermiq.askRemoteAgent'],
			toolPolicy: $policy,
			askFirst: []
		);
	}//end invoker()

	/**
	 * A confirm classification creates an approval and sends nothing to the remote agent.
	 *
	 * @return void
	 */
	public function testAConfirmClassifiedTaskWaitsForAnApproval(): void {
		$invoker = $this->invoker(policy: ['hermiq.askRemoteAgent' => 'confirm']);
		$result = json_decode(
			$invoker->hermiq_askRemoteAgent(remoteAgent: 'kvk-assistent', task: 'Details of KvK-nummer 12345678'),
			true
		);

		self::assertSame(expected: 'approval_required', actual: $result['error']);
		self::assertSame(expected: 'appr-7', actual: $result['approvalId']);
		self::assertSame(expected: [], actual: $this->calls);
	}//end testAConfirmClassifiedTaskWaitsForAnApproval()

	/**
	 * Without the confirm classification the same call is sent at once, so the approval above is the policy's doing.
	 *
	 * @return void
	 */
	public function testAnUnclassifiedTaskIsSentAtOnce(): void {
		$result = json_decode(
			$this->invoker(policy: [])->hermiq_askRemoteAgent(remoteAgent: 'kvk-assistent', task: 'Details of KvK-nummer 12345678'),
			true
		);

		self::assertSame(expected: ['status' => 'completed'], actual: $result);
		self::assertSame(expected: ['hermiq_askRemoteAgent'], actual: $this->calls);
	}//end testAnUnclassifiedTaskIsSentAtOnce()
}//end class
