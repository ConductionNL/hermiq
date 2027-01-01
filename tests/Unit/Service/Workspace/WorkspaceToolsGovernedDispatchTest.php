<?php

/**
 * A workspace tool call reaches the facade only through the one governed invoker:
 * the organisation's deny and confirm classifications apply to it exactly as they
 * do to any other tool, and nothing is dispatched before a gate has answered.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Workspace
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

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Mcp\WorkspaceToolDescriptors;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use PHPUnit\Framework\TestCase;

/**
 * Workspace tools go through FacadeToolInvoker like every other governed tool.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-workspace-tools-dispatch-through-the-single-governed-path
 */
class WorkspaceToolsGovernedDispatchTest extends TestCase {

	/**
	 * The tool name the model calls.
	 *
	 * @var string
	 */
	private const TOOL = 'hermiq_workspaceWriteFile';

	/**
	 * Every facade call, as [toolId, arguments].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $calls = [];

	/**
	 * An invoker whose only tool is the workspace write, classified as given.
	 *
	 * @param string          $classification The organisation's classification of the tool.
	 * @param ApprovalService $approvals      The approval service.
	 *
	 * @return FacadeToolInvoker
	 */
	private function invoker(string $classification, ApprovalService $approvals): FacadeToolInvoker {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturnCallback(
			function (string $toolId, array $arguments): array {
				$this->calls[] = [$toolId, $arguments];
				return ['result' => ['ok' => true], 'isError' => false];
			}
		);

		return new FacadeToolInvoker(
			facade: $facade,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: [self::TOOL => WorkspaceToolDescriptors::WRITE_FILE],
			toolPolicy: [WorkspaceToolDescriptors::WRITE_FILE => $classification],
			ownerUid: 'alice'
		);
	}//end invoker()

	/**
	 * A denied workspace tool is refused and never reaches the facade; a confirm-classified one
	 * waits for a person; only an unrestricted one is dispatched, under its own tool name.
	 *
	 * @return void
	 */
	public function testAWorkspaceToolMeetsTheSameGatesAsAnyOtherTool(): void {
		$approval = new ObjectEntity();
		$approval->setUuid('appr-1');
		$approval->setObject(['status' => 'pending']);
		$approvals = $this->createMock(ApprovalService::class);
		$approvals->method('ensurePendingApprovalForToolCall')->willReturn($approval);

		$denied = json_decode($this->invoker('deny', $approvals)->{self::TOOL}(path: 'a.txt'), true);
		$held = json_decode($this->invoker('confirm', $approvals)->{self::TOOL}(path: 'a.txt'), true);

		$this->assertTrue($denied['isError']);
		$this->assertSame('tool_denied_by_policy', $denied['error']);
		$this->assertTrue($held['isError']);
		$this->assertSame('approval_required', $held['error']);
		$this->assertSame('appr-1', $held['approvalId']);
		$this->assertSame([], $this->calls, 'nothing is dispatched before a gate has answered');

		$this->assertSame('{"ok":true}', $this->invoker('auto', $approvals)->{self::TOOL}(path: 'a.txt'));
		$this->assertSame([[self::TOOL, ['path' => 'a.txt']]], $this->calls);
	}//end testAWorkspaceToolMeetsTheSameGatesAsAnyOtherTool()
}//end class
