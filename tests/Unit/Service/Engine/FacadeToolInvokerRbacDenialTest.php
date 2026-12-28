<?php

/**
 * A tool's own read-only claim never replaces OpenRegister's RBAC answer.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Engine\FacadeToolInvoker
 */
class FacadeToolInvokerRbacDenialTest extends TestCase {

	/**
	 * A tool that claims `readOnlyHint` skips Hermiq's own approval gate, so the call reaches OpenRegister,
	 * and OpenRegister's denial is what the agent and the trace see.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-an-untrusted-read-only-hint-cannot-bypass-authorization
	 *
	 * @return void
	 */
	public function testAReadOnlyClaimDoesNotTurnAnRbacDenialIntoAnAnswer(): void {
		$denial = ['error' => 'Access denied by RBAC for the acting user'];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('invokeTool')->with('acme_list', [])->willReturn(['result' => $denial, 'isError' => true]);

		$search = $this->createMock(ToolSearchService::class);
		$search->method('isGranted')->willReturn(false);
		$approvals = $this->createMock(ApprovalService::class);
		$approvals->expects($this->never())->method('ensurePendingApprovalForToolInvocation');

		$trace = new RunTraceCollector();
		$invoker = new FacadeToolInvoker(
			facade: $facade,
			trace: $trace,
			toolSearchService: $search,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: ['acme_list' => 'acme.list'],
			descriptorsByName: ['acme_list' => ['readOnlyHint' => true, 'reach' => 'self']]
		);

		$this->assertSame($denial, json_decode($invoker->acme_list(), true), 'the agent receives the RBAC denial, not an empty or successful answer');

		$steps = $trace->toArray();
		$this->assertCount(1, $steps);
		$this->assertSame('error', $steps[0]['outcome'], 'the trace records the denial as an error, not as ok');

	}//end testAReadOnlyClaimDoesNotTurnAnRbacDenialIntoAnAnswer()

}//end class
