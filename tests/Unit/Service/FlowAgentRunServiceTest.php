<?php

/**
 * Unit tests for FlowAgentRunService (flow-agent-listener).
 *
 * Exercises the governed dispatch contract without a live Nextcloud/OpenRegister:
 *   - GATE 1 (kill-switch) halts the run before the agent is ever invoked;
 *   - GATE 2 (human approval) ensures a pending Approval and does not run;
 *   - the happy path resolves the agent, runs via ScheduleService::runAgentAsOwner
 *     (the SAME ScheduleService/Engine path a scheduled run uses), writes the
 *     result back to the triggering object's resultField, and audits the run;
 *   - a run failure is recorded as an 'error' audit entry and never throws;
 *   - malformed payloads (missing subject identity / agent / resultField) are
 *     skipped and logged, never invoking the agent.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\FlowAgentRunService;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Tests\Support\OwnerRunArgs;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the flow-agent-listener FlowAgentRunService.
 *
 * @spec openspec/changes/flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
 */
class FlowAgentRunServiceTest extends TestCase {

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock AgentMapper.
	 *
	 * @var AgentMapper&MockObject
	 */
	private AgentMapper $agentMapper;

	/**
	 * Mock ScheduleService (reused kill-switch check + agent-turn dispatch).
	 *
	 * @var ScheduleService&MockObject
	 */
	private ScheduleService $scheduleService;

	/**
	 * Mock ApprovalService (reused human-approval gate).
	 *
	 * @var ApprovalService&MockObject
	 */
	private ApprovalService $approvalService;

	/**
	 * Mock BudgetService (reused budget hard-cap gate + soft-threshold warning).
	 *
	 * @var BudgetService&MockObject
	 */
	private BudgetService $budgetService;

	/**
	 * Mock AuditTrailMapper (captures explicit per-run entries).
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper $auditTrailMapper;

	/**
	 * Mock AgentVersionService (agent-versioning) — a stable, non-null pin by
	 * default.
	 *
	 * @var AgentVersionService&MockObject
	 */
	private AgentVersionService $agentVersionService;

	/**
	 * Recorded recordObjectEvent() calls: each ['action' => ..., 'context' => ...].
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $auditCalls = [];

	/**
	 * Service under test.
	 *
	 * @var FlowAgentRunService
	 */
	private FlowAgentRunService $service;

	/**
	 * Wire fresh mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectService::class);
		$this->agentMapper = $this->createMock(AgentMapper::class);
		$this->scheduleService = $this->createMock(ScheduleService::class);
		$this->approvalService = $this->createMock(ApprovalService::class);

		// Budget gate is not exercised by the base dispatch tests: never blocked.
		$this->budgetService = $this->createMock(BudgetService::class);
		$this->budgetService->method('isBlocked')->willReturn(false);

		$this->auditCalls = [];
		$this->auditTrailMapper = $this->createMock(AuditTrailMapper::class);
		$this->auditTrailMapper->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event): AuditTrail {
				$this->auditCalls[] = ['action' => $event->action, 'context' => $event->context];
				$entry = new AuditTrail();
				$entry->setAction($event->action);
				$entry->setChanged($event->context);
				return $entry;
			}
		);

		$this->agentVersionService = $this->createMock(AgentVersionService::class);
		$this->agentVersionService->method('versionIdAt')->willReturn('version-1');

		$this->service = new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->auditTrailMapper,
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
		);

	}//end setUp()

	/**
	 * Build the triggering ObjectEntity.
	 *
	 * @param array<string,mixed> $data The object's data.
	 * @param string $organisation The organisation identifier.
	 *
	 * @return ObjectEntity
	 */
	private function object(array $data = [], string $organisation = ''): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('obj-1');
		$entity->setOrganisation($organisation);
		$entity->setObject($data);
		return $entity;
	}//end object()

	/**
	 * Build a default AgentRunRequestedEvent payload, with overrides.
	 *
	 * @param array<string,mixed> $overrides Field overrides.
	 *
	 * @return array<string,mixed>
	 */
	private function payload(array $overrides = []): array {
		$defaults = [
			'subjectUuid' => 'obj-1',
			'subjectRegister' => '1',
			'subjectSchema' => '10',
			'agent' => 'agent-uuid-1',
			'skill' => null,
			'prompt' => 'Classify this',
			'resultField' => 'categorySlug',
			'requiresApproval' => false,
			'mode' => 'async',
			'flowName' => 'classify-tender',
			'correlationId' => 'corr-1',
		];

		return array_merge($defaults, $overrides);
	}//end payload()

	/**
	 * Build a resolvable Agent with the given owner.
	 *
	 * @param string $owner The agent's owner (acting user).
	 *
	 * @return Agent
	 */
	private function agent(string $owner = 'dave'): Agent {
		$agent = new Agent();
		$agent->setUuid('agent-uuid-1');
		$agent->setOwner($owner);
		return $agent;
	}//end agent()

	/**
	 * Happy path: resolves the object + agent, runs via
	 * ScheduleService::runAgentAsOwner, writes the result back to resultField,
	 * and audits an 'ok' entry.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-2
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-3
	 */
	public function testHappyPathWritesResultAndAudits(): void {
		$this->objectService->method('find')->willReturn($this->object(['name' => 'Rex']));
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->once())
			->method('runAgentAsOwner')
			->with(OwnerRunArgs::matches('dave', 'agent-uuid-1', 'Classify this', ''))
			->willReturn('Kennel');

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return new ObjectEntity();
			}
		);

		$ran = $this->service->run($this->payload());

		$this->assertTrue($ran);
		$this->assertSame('Kennel', $saved[0]['categorySlug']);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('ok', $this->auditCalls[0]['context']['status']);
		$this->assertSame('agent-run', $this->auditCalls[0]['action']);
		$this->assertSame('version-1', $this->auditCalls[0]['context']['agentVersion'], 'agent-versioning: the executing agent version must be pinned.');

	}//end testHappyPathWritesResultAndAudits()

	/**
	 * A finished flow run is handed to trace export once, with the audited context, and the run's result is unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/trace-export/spec.md#requirement-export-never-slows-or-changes-a-run-req-trex-003
	 */
	public function testAFinishedFlowRunIsEnqueuedForTraceExport(): void {
		$this->objectService->method('find')->willReturn($this->object(['name' => 'Rex']));
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willReturn('Kennel');
		$this->objectService->method('saveObject')->willReturn(new ObjectEntity());

		$enqueued = [];
		$queue    = $this->createMock(TraceExportQueue::class);
		$queue->expects($this->once())->method('enqueueRun')->willReturnCallback(
			function (array $context, string $trigger, string $organisation = '') use (&$enqueued): bool {
				$enqueued[] = [$context, $trigger, $organisation];
				return true;
			}
		);

		$service = new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->auditTrailMapper,
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
			traceExportQueue: $queue,
		);

		$this->assertTrue($service->run($this->payload()));
		$this->assertSame('flow', $enqueued[0][1]);
		$this->assertSame($this->auditCalls[0]['context'], $enqueued[0][0]);
		$this->assertSame('ok', $enqueued[0][0]['status']);

	}//end testAFinishedFlowRunIsEnqueuedForTraceExport()

	/**
	 * A skill reference is prefixed onto the prompt as a directive (v1 — skills
	 * have no runtime injection parameter yet).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-2
	 */
	public function testSkillReferenceIsPrefixedOntoPrompt(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->once())
			->method('runAgentAsOwner')
			->with(OwnerRunArgs::matches('dave', 'agent-uuid-1', '[skill: classify-tender] Classify this', ''))
			->willReturn('output');

		$this->objectService->method('saveObject')->willReturn(new ObjectEntity());

		$this->service->run($this->payload(['skill' => 'classify-tender']));

	}//end testSkillReferenceIsPrefixedOntoPrompt()

	/**
	 * GATE 1 — an engaged kill-switch halts the run before the agent is ever
	 * invoked, and audits a skipped_killswitch entry.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testKillSwitchHaltsRunBeforeAgent(): void {
		$this->objectService->method('find')->willReturn($this->object([], 'org-x'));
		$this->scheduleService->method('isOrganisationEngaged')->with('org-x')->willReturn(true);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('skipped_killswitch', $this->auditCalls[0]['context']['status']);

	}//end testKillSwitchHaltsRunBeforeAgent()

	/**
	 * GATE 2 — requiresApproval=true (and no bypass) ensures a pending Approval
	 * via ApprovalService and does NOT run the agent; audits awaiting_approval.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testApprovalGateEnsuresPendingAndSkipsRun(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$this->approvalService->expects($this->once())
			->method('ensurePendingApprovalForFlowRun')
			->with($this->anything(), 'dave');

		$ran = $this->service->run($this->payload(['requiresApproval' => true]));

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('awaiting_approval', $this->auditCalls[0]['context']['status']);

	}//end testApprovalGateEnsuresPendingAndSkipsRun()

	/**
	 * The approval bypass (an authorised approval-run) skips GATE 2 and runs the
	 * agent — mirrors ScheduleService::runNow(bypassApprovalGate: true).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testApprovalBypassRunsAgentWithoutGating(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->once())->method('runAgentAsOwner')->willReturn('output');
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForFlowRun');
		$this->objectService->method('saveObject')->willReturn(new ObjectEntity());

		$ran = $this->service->run($this->payload(['requiresApproval' => true]), true);

		$this->assertTrue($ran);

	}//end testApprovalBypassRunsAgentWithoutGating()

	/**
	 * The kill-switch halts a run even for an authorised approval-bypass — mirrors
	 * ScheduleService::dispatch()'s gate ordering (kill-switch is highest priority).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testKillSwitchOverridesApprovalBypass(): void {
		$this->objectService->method('find')->willReturn($this->object([], 'org-x'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(true);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$ran = $this->service->run($this->payload(['requiresApproval' => true]), true);

		$this->assertFalse($ran);

	}//end testKillSwitchOverridesApprovalBypass()

	/**
	 * GATE 2 (cost-guardrails) — a budget-exhausted organisation/agent halts a
	 * flow-triggered run before the agent is ever invoked, and audits a
	 * skipped_budget entry — the identical hard-cap block a scheduled tick applies.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
	 */
	public function testBudgetHardCapHaltsRunBeforeAgent(): void {
		$this->objectService->method('find')->willReturn($this->object([], 'org-x'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->budgetService = $this->createMock(BudgetService::class);
		$this->budgetService->method('isBlocked')->with('org-x', 'agent-uuid-1')->willReturn(true);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');
		$this->service = new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->auditTrailMapper,
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
		);

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('skipped_budget', $this->auditCalls[0]['context']['status']);

	}//end testBudgetHardCapHaltsRunBeforeAgent()

	/**
	 * The budget gate halts a run even for an authorised approval-bypass — mirrors
	 * ScheduleService::dispatch()'s gate ordering (budget is unconditional, like the
	 * kill-switch).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
	 */
	public function testBudgetHardCapOverridesApprovalBypass(): void {
		$this->objectService->method('find')->willReturn($this->object([], 'org-x'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->budgetService = $this->createMock(BudgetService::class);
		$this->budgetService->method('isBlocked')->willReturn(true);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForFlowRun');
		$this->service = new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->auditTrailMapper,
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
		);

		$ran = $this->service->run($this->payload(['requiresApproval' => true]), true);

		$this->assertFalse($ran);
		$this->assertSame('skipped_budget', $this->auditCalls[0]['context']['status']);

	}//end testBudgetHardCapOverridesApprovalBypass()

	/**
	 * The soft-threshold check runs unconditionally (never fatal) on every flow-run
	 * dispatch, with the resolved organisation/agent — a check failure must not block
	 * the run (fail-open, mirrors the kill-switch read contract).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
	 */
	public function testBudgetSoftThresholdCheckFailureNeverBlocksRun(): void {
		$this->objectService->method('find')->willReturn($this->object([], 'org-x'));
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willReturn('output');
		$this->budgetService = $this->createMock(BudgetService::class);
		$this->budgetService->expects($this->once())
			->method('checkAndDeliverWarnings')
			->with('org-x', 'agent-uuid-1')
			->willThrowException(new RuntimeException('delivery backend down'));
		$this->budgetService->method('isBlocked')->willReturn(false);
		$this->objectService->method('saveObject')->willReturn(new ObjectEntity());
		$this->service = new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $this->createMock(LoggerInterface::class),
			auditTrailMapper: $this->auditTrailMapper,
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
		);

		$ran = $this->service->run($this->payload());

		$this->assertTrue($ran, 'A soft-threshold check failure must not block the run.');

	}//end testBudgetSoftThresholdCheckFailureNeverBlocksRun()

	/**
	 * A run failure (the agent turn throws) is recorded as an 'error' audit entry
	 * and never propagates — run() always returns, never throws.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-4
	 */
	public function testRunFailureIsAuditedAndNeverThrows(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willThrowException(new RuntimeException('LLM down'));

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('error', $this->auditCalls[0]['context']['status']);

	}//end testRunFailureIsAuditedAndNeverThrows()

	/**
	 * A flow-triggered run whose agent provider is outside the organisation's model policy is refused by the
	 * same check a scheduled run meets, and the refusal is on the run's audit entry.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-run-time-enforcement-of-the-effective-model-policy
	 */
	public function testAnOutOfPolicyProviderRefusesTheFlowRunAndIsAudited(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willThrowException(
			new \OCA\Hermiq\Service\Llm\ModelPolicyViolationException(
				"Refused by the model-policy check: organisation 'org-a' does not permit provider 'fireworks' model 'm'.",
				422
			)
		);

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('error', $this->auditCalls[0]['context']['status']);
		$this->assertStringContainsString("provider 'fireworks'", (string)json_encode($this->auditCalls[0]['context']));

	}//end testAnOutOfPolicyProviderRefusesTheFlowRunAndIsAudited()

	/**
	 * A payload missing subject identity is skipped without ever touching
	 * ObjectService::find() for the (absent) uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testMissingSubjectIdentityIsSkipped(): void {
		$this->objectService->expects($this->never())->method('find');

		$ran = $this->service->run($this->payload(['subjectUuid' => '']));

		$this->assertFalse($ran);

	}//end testMissingSubjectIdentityIsSkipped()

	/**
	 * When the triggering object cannot be resolved, the run is skipped (the
	 * object may have been deleted since the event was dispatched).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-1
	 */
	public function testMissingTriggeringObjectIsSkipped(): void {
		$this->objectService->method('find')->willReturn(null);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);

	}//end testMissingTriggeringObjectIsSkipped()

	/**
	 * When the agent reference cannot be resolved, the run is skipped without
	 * ever calling ScheduleService::runAgentAsOwner.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-2
	 */
	public function testUnresolvableAgentIsSkipped(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willThrowException(new RuntimeException('not found'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);

	}//end testUnresolvableAgentIsSkipped()

	/**
	 * When the resolved agent has no owner, the run is skipped — there is no
	 * acting user to impersonate.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-agent-listener/tasks.md#task-2-2
	 */
	public function testAgentWithNoOwnerIsSkipped(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent(''));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$ran = $this->service->run($this->payload());

		$this->assertFalse($ran);

	}//end testAgentWithNoOwnerIsSkipped()

	/**
	 * A gated run whose agent cannot be resolved asks for the approval with no
	 * owner, and a failing approval setup is logged and still leaves the run
	 * awaiting approval without running the agent.
	 *
	 * @return void
	 */
	public function testApprovalGateWithoutAgentAndFailingSetupStillAwaitsApproval(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');
		$this->approvalService->expects($this->once())
			->method('ensurePendingApprovalForFlowRun')
			->with($this->anything(), '')
			->willThrowException(new \RuntimeException('approvals register missing'));

		$ran = $this->service->run($this->payload(['requiresApproval' => true]));

		$this->assertFalse($ran);
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame('awaiting_approval', $this->auditCalls[0]['context']['status']);

	}//end testApprovalGateWithoutAgentAndFailingSetupStillAwaitsApproval()

	/**
	 * GATE 1b: an agent whose department is switched off is skipped and audited, never run.
	 *
	 * @return void
	 */
	public function testAgentDepartmentOffSkipsRunAndAudits(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->expects($this->once())->method('isAgentDepartmentOff')->with('agent-uuid-1')->willReturn(true);
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');

		$this->assertFalse($this->service->run($this->payload()));
		$this->assertCount(1, $this->auditCalls);
		$this->assertSame(\OCA\Hermiq\Service\DepartmentSwitch::SKIPPED_STATUS, $this->auditCalls[0]['context']['status']);

	}//end testAgentDepartmentOffSkipsRunAndAudits()

	/**
	 * Any throwable escaping the dispatch is logged and reported as a run that did not execute.
	 *
	 * @return void
	 */
	public function testThrowingDispatchIsLoggedAndReturnsFalse(): void {
		$this->objectService->method('find')->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Hermiq flow-agent run failed: db down', $this->arrayHasKey('exception'));

		$this->assertFalse($this->serviceWith(logger: $logger)->run($this->payload()));

	}//end testThrowingDispatchIsLoggedAndReturnsFalse()

	/**
	 * A payload without a resultField is skipped before the agent is resolved.
	 *
	 * @return void
	 */
	public function testMissingResultFieldIsSkipped(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->agentMapper->expects($this->never())->method('findByUuid');
		$this->scheduleService->expects($this->never())->method('runAgentAsOwner');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Hermiq flow-agent run missing agent reference or resultField; skipping.');

		$this->assertFalse($this->serviceWith(logger: $logger)->run($this->payload(['resultField' => ''])));
		$this->assertSame([], $this->auditCalls);

	}//end testMissingResultFieldIsSkipped()

	/**
	 * A gated run with no agent reference never looks an agent up and asks approval with no owner.
	 *
	 * @return void
	 */
	public function testApprovalGateWithEmptyAgentReferenceSkipsLookup(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->agentMapper->expects($this->never())->method('findByUuid');
		$this->approvalService->expects($this->once())
			->method('ensurePendingApprovalForFlowRun')
			->with($this->anything(), '');

		$this->assertFalse($this->service->run($this->payload(['agent' => '', 'requiresApproval' => true])));
		$this->assertSame('awaiting_approval', $this->auditCalls[0]['context']['status']);

	}//end testApprovalGateWithEmptyAgentReferenceSkipsLookup()

	/**
	 * When the object vanishes between the run and the write-back, nothing is saved,
	 * a warning is logged and the run still counts as ok.
	 *
	 * @return void
	 */
	public function testVanishedObjectSkipsResultWrite(): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls($this->object(), null);
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willReturn('Kennel');
		$this->objectService->expects($this->never())->method('saveObject');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Hermiq flow-agent run: object obj-1 vanished before the result could be written.');

		$this->assertTrue($this->serviceWith(logger: $logger)->run($this->payload()));
		$this->assertSame('ok', $this->auditCalls[0]['context']['status']);

	}//end testVanishedObjectSkipsResultWrite()

	/**
	 * A failing audit write is logged and never fails the run.
	 *
	 * @return void
	 */
	public function testFailingAuditWriteIsLoggedAndNeverFatal(): void {
		$this->objectService->method('find')->willReturn($this->object());
		$this->agentMapper->method('findByUuid')->willReturn($this->agent('dave'));
		$this->scheduleService->method('isOrganisationEngaged')->willReturn(false);
		$this->scheduleService->method('runAgentAsOwner')->willReturn('Kennel');
		$this->objectService->method('saveObject')->willReturn(new ObjectEntity());
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willThrowException(new RuntimeException('audit down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Hermiq could not write flow-agent run audit for object obj-1: audit down', $this->arrayHasKey('exception'));

		$this->assertTrue($this->serviceWith(logger: $logger, audit: $audit)->run($this->payload()));

	}//end testFailingAuditWriteIsLoggedAndNeverFatal()

	/**
	 * Build the service with a given logger and optional audit mapper.
	 *
	 * @param LoggerInterface       $logger The logger.
	 * @param AuditTrailMapper|null $audit  The audit mapper, or the default capturing one.
	 *
	 * @return FlowAgentRunService
	 */
	private function serviceWith(LoggerInterface $logger, ?AuditTrailMapper $audit = null): FlowAgentRunService {
		return new FlowAgentRunService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			logger: $logger,
			auditTrailMapper: ($audit ?? $this->auditTrailMapper),
			redactionService: new RedactionService($this->createMock(IConfig::class)),
			scheduleService: $this->scheduleService,
			approvalService: $this->approvalService,
			budgetService: $this->budgetService,
			agentVersionService: $this->agentVersionService,
			skillVersionService: $this->createMock(SkillVersionService::class),
		);

	}//end serviceWith()
}//end class
