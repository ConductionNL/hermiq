<?php

/**
 * FacadeToolInvoker edge paths: encoding failures, absent services, web-research
 * targets, handoffs and dry-run previews.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Approval\DraftRelease;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\TurnHandoffs;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\FacadeToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ConfirmRefusal::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunTraceCollector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCallReporter::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolDispatch::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusal::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusals::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\WouldHaveCalled::class)]
#[UsesClass(\OCA\Hermiq\Service\Handoff\FlowTurn::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DryRunPreview::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\GrantArgumentConstraints::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\HeldMessageDraft::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunArgumentInjector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolTraceExtra::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStepRecord::class)]
final class FacadeToolInvokerCoverageTest extends TestCase {

	/**
	 * A byte sequence that is not UTF-8, so json_encode refuses it.
	 */
	private const BAD_UTF8 = "\xB1\x31";

	/**
	 * A facade answering one fixed envelope, counting its calls.
	 *
	 * @param array<string, mixed> $envelope The envelope.
	 * @param int                  $calls    How often it must be called.
	 *
	 * @return ToolRegistryFacade
	 */
	private function facade(array $envelope=['result' => ['ok' => true], 'isError' => false], int $calls=1): ToolRegistryFacade {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->exactly($calls))->method('invokeTool')->willReturn($envelope);
		return $facade;
	}//end facade()

	/**
	 * The trace step of the only call.
	 *
	 * @param RunTraceCollector $trace The trace.
	 *
	 * @return array<string, mixed>
	 */
	private static function step(RunTraceCollector $trace): array {
		return $trace->toArray()[0];
	}//end step()

	/**
	 * A held message tool whose descriptor's `editable` is not a list keeps the default editable fields.
	 *
	 * @return void
	 */
	public function testAHeldDraftWithAMalformedEditableListUsesTheDefault(): void {
		$approval = new ObjectEntity();
		$approval->setUuid('appr-1');
		$approvals = $this->createMock(ApprovalService::class);
		$approvals->expects($this->once())->method('ensurePendingToolDraft')
			->with('agent-1', 'acme.notify', ['to' => 'x'], DraftRelease::DEFAULT_EDITABLE)
			->willReturn($approval);

		$invoker = new FacadeToolInvoker(
			facade: $this->facade(calls: 0),
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: ['acme_notify' => 'acme.notify'],
			descriptorsByName: ['acme_notify' => ['sendsMessage' => true, 'editable' => 'subject', 'annotations' => ['readOnlyHint' => true]]],
			holdOutput: true
		);

		$decoded = json_decode($invoker->acme_notify(to: 'x'), true);

		$this->assertStringContainsString('appr-1', (string)json_encode($decoded));
	}//end testAHeldDraftWithAMalformedEditableListUsesTheDefault()

	/**
	 * Search results that cannot be encoded answer an empty match list.
	 *
	 * @return void
	 */
	public function testUnencodableSearchResultsAnswerNoMatches(): void {
		$search = $this->createMock(ToolSearchService::class);
		$search->method('search')->willReturn([['id' => self::BAD_UTF8]]);

		$invoker = new FacadeToolInvoker(facade: $this->facade(calls: 0), toolSearchService: $search);

		$this->assertSame('{"matches":[],"count":0}', $invoker->hermiq_searchTools(query: 'mail'));
	}//end testUnencodableSearchResultsAnswerNoMatches()

	/**
	 * A read-only tool that stays with the user needs no grant, so the approval gate is not consulted and the call runs.
	 *
	 * @return void
	 */
	public function testAReadOnlyToolSkipsTheApprovalGate(): void {
		$search = $this->createMock(ToolSearchService::class);
		$search->method('isGranted')->willReturn(false);
		$approvals = $this->createMock(ApprovalService::class);
		$approvals->expects($this->never())->method('ensurePendingApprovalForToolInvocation');

		$invoker = new FacadeToolInvoker(
			facade: $this->facade(),
			toolSearchService: $search,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: ['acme_list' => 'acme.list'],
			descriptorsByName: ['acme_list' => ['readOnlyHint' => true, 'reach' => 'self']]
		);

		$this->assertSame(['ok' => true], json_decode($invoker->acme_list(), true));
	}//end testAReadOnlyToolSkipsTheApprovalGate()

	/**
	 * With turn handoffs, a successful result goes through them with the turn.
	 *
	 * @return void
	 */
	public function testASuccessfulResultPassesThroughTheHandoffs(): void {
		$handoffs = $this->createMock(TurnHandoffs::class);
		$handoffs->expects($this->once())->method('afterToolCall')->willReturnCallback(
			function (string $toolId, array $arguments, mixed $result, FlowTurn $turn): array {
				$this->assertSame('openregister.runFlow', $toolId);
				$this->assertSame(['flowId' => 'f-1'], $arguments);
				$this->assertSame(['agent-1', 'conv-1', 'alice'], [$turn->agentId, $turn->conversationId, $turn->owner]);
				return $result + ['handoff' => 'h-1'];
			}
		);

		$invoker = new FacadeToolInvoker(
			facade: $this->facade(),
			agentId: 'agent-1',
			mcpIdByName: ['openregister_runFlow' => 'openregister.runFlow'],
			descriptorsByName: ['openregister_runFlow' => ['annotations' => ['readOnlyHint' => true]]],
			ownerUid: 'alice',
			handoffs: $handoffs,
			conversationId: 'conv-1'
		);

		$this->assertSame(['ok' => true, 'handoff' => 'h-1'], json_decode($invoker->openregister_runFlow(flowId: 'f-1'), true));
	}//end testASuccessfulResultPassesThroughTheHandoffs()

	/**
	 * Web-research targets: an empty query and a host-less URL add none, a long query is capped.
	 *
	 * @return void
	 */
	public function testWebResearchTargets(): void {
		$names = ['hermiq_webSearch' => 'hermiq.webSearch', 'hermiq_webFetch' => 'hermiq.webFetch'];
		$descriptors = ['hermiq_webSearch' => ['annotations' => ['readOnlyHint' => true]], 'hermiq_webFetch' => ['annotations' => ['readOnlyHint' => true]]];
		$cases = [
			['hermiq_webSearch', ['query' => '   '], null],
			['hermiq_webFetch', ['url' => 'not a url'], null],
			['hermiq_webSearch', ['query' => str_repeat('a', 250)], str_repeat('a', 200) . '…'],
		];
		foreach ($cases as [$name, $arguments, $target]) {
			$trace = new RunTraceCollector();
			$invoker = new FacadeToolInvoker(facade: $this->facade(), trace: $trace, mcpIdByName: $names, descriptorsByName: $descriptors);
			$invoker->$name(...$arguments);

			$this->assertSame($target, (self::step(trace: $trace)['target'] ?? null), $name);
		}
	}//end testWebResearchTargets()

	/**
	 * An approved typing action without a redaction service records a placeholder,
	 * and arguments that cannot be encoded still correlate by agent and tool.
	 *
	 * @return void
	 */
	public function testTypedTextIsAPlaceholderWithoutRedaction(): void {
		$approved = new ObjectEntity();
		$approved->setUuid('appr-2');
		$approvals = $this->createMock(ApprovalService::class);
		$approvals->expects($this->once())->method('findApprovedUnconsumedToolCallApproval')
			->with(hash('sha256', 'agent-1|hermiq.computerType'))
			->willReturn($approved);
		$trace = new RunTraceCollector();

		$invoker = new FacadeToolInvoker(
			facade: $this->facade(),
			trace: $trace,
			approvalService: $approvals,
			agentId: 'agent-1',
			mcpIdByName: ['hermiq_computerType' => 'hermiq.computerType']
		);
		$invoker->hermiq_computerType(target: 'ct-1', text: 'geheim' . self::BAD_UTF8);

		$this->assertSame('«redacted»', self::step(trace: $trace)['computer']['text']);
	}//end testTypedTextIsAPlaceholderWithoutRedaction()

	/**
	 * A dry run without a classifier treats the tool as side-effecting and, without a
	 * redaction service, records only placeholders.
	 *
	 * @return void
	 */
	public function testADryRunWithoutClassifierOrRedactionHidesTheArguments(): void {
		$trace = new RunTraceCollector();
		$invoker = new FacadeToolInvoker(facade: $this->facade(calls: 0), trace: $trace, dryRun: true, classifier: null);

		$decoded = json_decode($invoker->acme_write(body: 'geheim'), true);

		$this->assertTrue($decoded['preview']);
		$this->assertSame('would-have-called', self::step(trace: $trace)['outcome']);
		$this->assertSame(['body' => '«redacted»'], self::step(trace: $trace)['arguments']);

		$redaction = $this->createMock(RedactionService::class);
		$redaction->expects($this->never())->method('redact');
		$trace = new RunTraceCollector();
		$invoker = new FacadeToolInvoker(facade: $this->facade(calls: 0), trace: $trace, dryRun: true, classifier: null, redactionService: $redaction);
		$invoker->acme_write(body: self::BAD_UTF8);

		$this->assertSame(['body' => '«redacted»'], self::step(trace: $trace)['arguments'], 'Unencodable arguments are never recorded raw.');
	}//end testADryRunWithoutClassifierOrRedactionHidesTheArguments()

	/**
	 * A redaction that breaks the JSON is kept as one opaque string, and a preview whose
	 * tool id cannot be encoded answers the bare preview marker.
	 *
	 * @return void
	 */
	public function testABrokenRedactionIsKeptOpaqueAndAnUnencodablePreviewIsBare(): void {
		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturn('{"body":"[REDACTED]"');
		$trace = new RunTraceCollector();
		$invoker = new FacadeToolInvoker(
			facade: $this->facade(calls: 0),
			trace: $trace,
			dryRun: true,
			classifier: null,
			mcpIdByName: ['acme_write' => 'acme.write' . self::BAD_UTF8],
			redactionService: $redaction
		);

		$this->assertSame('{"preview":true}', $invoker->acme_write(body: 'geheim'));
		$this->assertSame(['_redacted' => '{"body":"[REDACTED]"'], self::step(trace: $trace)['arguments']);
	}//end testABrokenRedactionIsKeptOpaqueAndAnUnencodablePreviewIsBare()
}//end class
