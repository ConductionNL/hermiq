<?php

/**
 * Unit tests for the default confirmation of a granted external write
 * (external-write-approval-default, REQ-APEXT-001).
 *
 * Every case is the same tool call on the same fixture with ONE thing changed
 * (the waiver, the policy, the reach, the scope, the grant, the approval service),
 * so a failure names that one thing.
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
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-granted-external-write-asks-for-confirmation-by-default-req-apext-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use PHPUnit\Framework\TestCase;

/**
 * A granted external write asks a person first, unless waived or classified.
 *
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-granted-external-write-asks-for-confirmation-by-default-req-apext-001
 */
class FacadeToolInvokerExternalWriteTest extends TestCase {

	/**
	 * The dotted id of the tool under test.
	 *
	 * @var string
	 */
	private const TOOL_ID = 'acme.postMessage';

	/**
	 * The LLPhant-side name of the tool under test.
	 *
	 * @var string
	 */
	private const TOOL_NAME = 'acme_postMessage';

	/**
	 * The descriptor of the tool, with overrides.
	 *
	 * @param array<string,mixed> $overrides Keys replacing the external-write defaults.
	 *
	 * @return array<string,mixed>
	 */
	private function descriptor(array $overrides = []): array {
		return array_merge(
			[
				'name' => self::TOOL_NAME,
				'mcpId' => self::TOOL_ID,
				'scope' => 'create',
				'readOnlyHint' => false,
				'reach' => 'external',
			],
			$overrides
		);
	}//end descriptor()

	/**
	 * A facade that records whether it was reached.
	 *
	 * @param bool $invoked Set to true when `invokeTool()` runs (by reference).
	 *
	 * @return ToolRegistryFacade
	 */
	private function facadeRecording(bool &$invoked): ToolRegistryFacade {
		$facade = $this->createMock(originalClassName: ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturnCallback(
			static function () use (&$invoked) {
				$invoked = true;

				return ['result' => ['sent' => true], 'isError' => false];
			}
		);

		return $facade;
	}//end facadeRecording()

	/**
	 * An approval service that expects a confirmation to be raised, or never.
	 *
	 * @param bool $raised Whether a pending tool-call approval must be created.
	 *
	 * @return ApprovalService
	 */
	private function approvals(bool $raised): ApprovalService {
		$approvals = $this->createMock(originalClassName: ApprovalService::class);
		$approvals->method('findApprovedUnconsumedToolCallApproval')->willReturn(null);
		$approvals->method('findPendingApprovalForToolCall')->willReturn(null);
		$approval = new ObjectEntity();
		$approval->setUuid('00000000-0000-0000-0000-0000000000ff');
		$times = $this->never();
		if ($raised === true) {
			$times = $this->once();
		}

		$approvals->expects($times)
			->method('ensurePendingApprovalForToolCall')
			->willReturn($approval);

		return $approvals;
	}//end approvals()

	/**
	 * Build the invoker for one case.
	 *
	 * @param ToolRegistryFacade   $facade     The recording facade.
	 * @param ApprovalService|null $approvals  The approval service, or none.
	 * @param array<string,mixed>  $descriptor The tool's descriptor.
	 * @param array<int,string>    $grants     The agent's grant entries.
	 * @param array<string,string> $policy     The organisation's tool policy.
	 * @param bool                 $granted    Whether the tool is in the resolved set.
	 *
	 * @return FacadeToolInvoker
	 */
	private function invoker(
		ToolRegistryFacade $facade,
		?ApprovalService $approvals,
		array $descriptor,
		array $grants=[self::TOOL_ID],
		array $policy=[],
		bool $granted=true
	): FacadeToolInvoker {
		$search = new ToolSearchService();
		$resolved = [];
		if ($granted === true) {
			$resolved = [$descriptor];
		}

		$search->registerResolved(descriptors: $resolved);
		$resolver = new ToolGrantResolver();

		return new FacadeToolInvoker(
			facade: $facade,
			toolSearchService: $search,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: [self::TOOL_NAME => self::TOOL_ID],
			toolPolicy: $policy,
			descriptorsByName: [self::TOOL_NAME => $descriptor],
			argumentConstraints: $resolver->argumentConstraints(grants: $grants),
			ownerUid: 'alice',
			waivedConstraintSets: $resolver->waivedConstraintSets(grants: $grants)
		);
	}//end invoker()

	/**
	 * A granted external write with no policy entry meets a person first.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-a-granted-external-write-meets-a-person
	 */
	public function testAGrantedExternalWriteMeetsAPerson(): void {
		$invoked = false;
		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $this->approvals(raised: true),
			descriptor: $this->descriptor()
		);

		$decoded = json_decode($invoker->acme_postMessage(text: 'hi'), true);

		$this->assertFalse(condition: $invoked, message: 'A granted external write must not run before a person confirms it.');
		$this->assertTrue(condition: $decoded['isError']);
	}//end testAGrantedExternalWriteMeetsAPerson()

	/**
	 * The same grant with `#noapproval` runs without an approval.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-a-waived-grant-runs-the-external-write
	 */
	public function testAWaivedGrantRunsTheExternalWrite(): void {
		$invoked = false;
		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $this->approvals(raised: false),
			descriptor: $this->descriptor(),
			grants: [self::TOOL_ID . ToolGrantResolver::WAIVER_FRAGMENT]
		);

		$invoker->acme_postMessage(text: 'hi');

		$this->assertTrue(condition: $invoked, message: 'A #noapproval grant must run the external write.');
	}//end testAWaivedGrantRunsTheExternalWrite()

	/**
	 * The organisation's explicit `auto` wins over the default.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-the-organisations-own-classification-wins
	 */
	public function testTheOrganisationsOwnClassificationWins(): void {
		$invoked = false;
		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $this->approvals(raised: false),
			descriptor: $this->descriptor(),
			grants: [self::TOOL_ID],
			policy: [self::TOOL_ID => 'auto']
		);

		$invoker->acme_postMessage(text: 'hi');

		$this->assertTrue(condition: $invoked, message: 'An explicit policy classification must win over the default.');
	}//end testTheOrganisationsOwnClassificationWins()

	/**
	 * A granted external READ is not asked by this rule.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-a-read-or-an-in-instance-write-is-not-asked
	 */
	public function testAGrantedExternalReadIsNotAsked(): void {
		$invoked = false;
		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $this->approvals(raised: false),
			descriptor: $this->descriptor(overrides: ['scope' => 'read', 'readOnlyHint' => true])
		);

		$invoker->acme_postMessage(text: 'hi');

		$this->assertTrue(condition: $invoked);
	}//end testAGrantedExternalReadIsNotAsked()

	/**
	 * A granted write that stays inside the instance is not asked by this rule.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-a-read-or-an-in-instance-write-is-not-asked
	 */
	public function testAGrantedInstanceWriteIsNotAsked(): void {
		$invoked = false;
		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $this->approvals(raised: false),
			descriptor: $this->descriptor(overrides: ['reach' => 'instance'])
		);

		$invoker->acme_postMessage(text: 'hi');

		$this->assertTrue(condition: $invoked);
	}//end testAGrantedInstanceWriteIsNotAsked()

	/**
	 * An un-granted external write still meets the approval gate, not the confirmation.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-un-granted-destructive-tool-invocation-routes-through-the-approval-gate
	 */
	public function testAnUngrantedExternalWriteStillMeetsTheApprovalGate(): void {
		$invoked = false;
		$approvals = $this->createMock(originalClassName: ApprovalService::class);
		$approvals->expects($this->never())->method('ensurePendingApprovalForToolCall');
		$pending = new ObjectEntity();
		$pending->setUuid('appr-pending');
		$approvals->expects($this->once())->method(constraint: 'ensurePendingApprovalForToolInvocation')->willReturn(value: $pending);

		$invoker = $this->invoker(
			facade: $this->facadeRecording(invoked: $invoked),
			approvals: $approvals,
			descriptor: $this->descriptor(),
			grants: [self::TOOL_ID],
			policy: [],
			granted: false
		);

		$decoded = json_decode($invoker->acme_postMessage(text: 'hi'), true);

		$this->assertFalse(condition: $invoked);
		$this->assertSame(expected: 'appr-pending', actual: $decoded['approvalId']);
	}//end testAnUngrantedExternalWriteStillMeetsTheApprovalGate()

	/**
	 * A turn without an approval service has nobody to confirm with and keeps `auto`.
	 *
	 * @return void
	 */
	public function testATurnWithoutAnApprovalServiceIsUnchanged(): void {
		$invoked = false;
		$invoker = $this->invoker(facade: $this->facadeRecording(invoked: $invoked), approvals: null, descriptor: $this->descriptor());

		$invoker->acme_postMessage(text: 'hi');

		$this->assertTrue(condition: $invoked);
	}//end testATurnWithoutAnApprovalServiceIsUnchanged()
}//end class
