<?php

/**
 * Hermiq FlowAgentRunService.
 *
 * Turns an OpenRegister `AgentRunRequestedEvent` (ADR-041 cross-app command —
 * dispatched by a declarative `x-openregister-flows` action of `type: "agent"`)
 * into a governed agent run through Hermiq's EXISTING oversight rails:
 *
 *   - GATE 1 (kill-switch): the SAME TenantControl data source a scheduled tick
 *     reads, via `ScheduleService::isOrganisationEngaged()`.
 *   - GATE 2 (budget hard cap, cost-guardrails): the SAME `BudgetService` gate a
 *     scheduled tick applies — blocks a budget-exhausted organisation/agent
 *     unconditionally; a soft-threshold crossing warns without blocking.
 *   - GATE 3 (human approval, Art. 14): the SAME `ApprovalService`, generalised
 *     to a `sourceType: "flow"` Approval carrying this run's resume context.
 *   - The agent turn itself: `ScheduleService::runAgentAsOwner()` — the SAME
 *     method a scheduled run calls, including its feature-flagged dual path
 *     (OpenRegister ChatService by default, or the in-app Engine facade when
 *     `hermiq`.`engine.enabled` is on). A flow-triggered run gets IDENTICAL
 *     governance and engine routing to a scheduled run — this is the concrete
 *     payoff SPECTR-NEXTCLOUD-PLAN.md §5.2 point 2 describes ("the same
 *     ScheduleService/Engine path scheduled runs use").
 *   - The redacted per-run audit write-path (AuditTrailMapper + RedactionService).
 *
 * The result is written back to the triggering object's configured `resultField`
 * via `ObjectService`, as the agent's acting user (its `owner` — the closest
 * existing analogue to the planned per-agent `actingUser` profile field, §6.3,
 * which does not exist yet).
 *
 * This is a recognised ADR-031 imperative exception, exactly like ScheduleService
 * and ApprovalService: a side-effecting governance orchestrator, not a derived
 * value or declarative lifecycle. Hermiq owns no LLM/tool engine of its own.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\Contracts\FlowAgentRunServiceInterface;
use OCA\Hermiq\Service\AgentRun\AgentRunOutcome;
use OCA\Hermiq\Service\AgentRun\FlowRunInput;
use OCA\Hermiq\Service\AgentRun\ResultFieldWrite;
use OCA\Hermiq\Service\Schedule\OwnerRunRequest;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Executes a governed agent run requested by OpenRegister's declarative flow engine.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Coordinates several OR/Hermiq services.
 *
 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
 */
class FlowAgentRunService implements FlowAgentRunServiceInterface {
	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Resolves the triggering object + writes the result field.
	 * @param AgentMapper $agentMapper Resolves the configured agent reference (UUID in v1) to
	 *                                 read its `owner` (the acting-user impersonation
	 *                                 target).
	 * @param LoggerInterface $logger Logs gate skips + run failures (never fatal).
	 * @param AuditTrailMapper $auditTrailMapper OR audit write-path for the redacted per-run entry.
	 * @param RedactionService $redactionService Masks secrets/PII before the audit write.
	 * @param ScheduleService $scheduleService Reused kill-switch check (isOrganisationEngaged) AND
	 *                                         the reused agent-turn dispatch (runAgentAsOwner) —
	 *                                         the SAME ScheduleService/Engine path a scheduled run
	 *                                         uses.
	 * @param ApprovalService $approvalService Reused human-approval gate.
	 * @param BudgetService $budgetService Reused budget hard-cap gate + soft-threshold warning
	 *                                     (cost-guardrails) — the SAME gate a scheduled run
	 *                                     applies.
	 * @param AgentVersionService $agentVersionService Resolves the executing agent's current version
	 *                                                 identifier, pinned onto the run-audit context
	 *                                                 (agent-versioning).
	 * @param SkillVersionService $skillVersionService Resolves the exposed skills' version identifiers,
	 *                                                 pinned onto the run-audit context
	 *                                                 (skill-self-improvement) — never fatal to the run.
	 * @param TraceExportQueue|null $traceExportQueue Hands the finished run to trace export (observability-export-traces).
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI: each parameter is
	 *   a distinct injected collaborator, not a logic-bearing argument list.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly AgentMapper $agentMapper,
		private readonly LoggerInterface $logger,
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly RedactionService $redactionService,
		private readonly ScheduleService $scheduleService,
		private readonly ApprovalService $approvalService,
		private readonly BudgetService $budgetService,
		private readonly AgentVersionService $agentVersionService,
		private readonly SkillVersionService $skillVersionService,
		private readonly ?TraceExportQueue $traceExportQueue = null,
	) {
	}//end __construct()

	/**
	 * Run one flow-triggered agent-run request, applying the synchronous oversight
	 * gates first — mirrors `ScheduleService::dispatch()`'s gate ordering exactly.
	 *
	 * @param array<string,mixed> $payload The AgentRunRequestedEvent payload
	 *                                     (subjectUuid/subjectRegister/subjectSchema/
	 *                                     agent/skill/prompt/resultField/requiresApproval/
	 *                                     mode/flowName/correlationId).
	 * @param bool $bypassApprovalGate When true, skip the requiresApproval gate for
	 *                                 this authorised occurrence (an approval-run).
	 *
	 * @return bool Whether the agent run actually executed (false when gated/skipped/failed).
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The bypass is a genuine two-mode
	 *   authorisation input (normal dispatch vs. an already-approved occurrence),
	 *   mirroring ScheduleService::runNow()'s identical parameter.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	public function run(array $payload, bool $bypassApprovalGate = false): bool {
		try {
			return $this->dispatch(payload: $payload, bypassApprovalGate: $bypassApprovalGate);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq flow-agent run failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}

	}//end run()

	/**
	 * Resolve the triggering object and apply GATE 1 (kill-switch), GATE 2 (budget
	 * hard cap) and GATE 3 (human approval) before ever invoking the agent.
	 *
	 * @param array<string,mixed> $payload The event payload.
	 * @param bool $bypassApprovalGate Skip the requiresApproval gate (approval-run).
	 *
	 * @return bool Whether the agent run executed.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function dispatch(array $payload, bool $bypassApprovalGate): bool {
		$object = $this->resolveSubject(payload: $payload);
		if ($object === null) {
			return false;
		}

		$organisation = (string)($object->getOrganisation() ?? '');
		$agentId = (string)($payload['agent'] ?? '');

		$skipped = $this->skippedStatus(organisation: $organisation, agentId: $agentId);
		if ($skipped !== null) {
			$this->writeRunAudit(object: $object, outcome: new AgentRunOutcome(status: $skipped, summary: '', payload: $payload));
			return false;
		}

		// GATE 3 — HUMAN APPROVAL (Art. 14). A gated, unauthorised occurrence does not run.
		if ($bypassApprovalGate === false && (bool)($payload['requiresApproval'] ?? false) === true) {
			$this->holdForApproval(object: $object, payload: $payload);
			return false;
		}

		return $this->runAgentAndWriteBack(object: $object, input: new FlowRunInput(payload: $payload, organisation: $organisation));
	}//end dispatch()

	/**
	 * The audit status of the first gate that stops the run, or null when none does.
	 *
	 * @param string $organisation The triggering object's organisation.
	 * @param string $agentId      The agent the payload names.
	 *
	 * @return string|null The skipped status, or null to go on to the approval gate.
	 */
	private function skippedStatus(string $organisation, string $agentId): ?string {
		// GATE 1 — KILL-SWITCH (same TenantControl data source ScheduleService reads).
		if ($this->killSwitchOn(organisation: $organisation) === true) {
			return 'skipped_killswitch';
		}

		// GATE 1b — THE AGENT'S DEPARTMENT IS SWITCHED OFF (oversight-switch-ai-off-per-department).
		if ($this->scheduleService->isAgentDepartmentOff(agentId: $agentId) === true) {
			return DepartmentSwitch::SKIPPED_STATUS;
		}

		// GATE 2 — BUDGET HARD CAP (cost-guardrails), applied even to an authorised
		// approval-bypass occurrence.
		if ($this->budgetBlocks(organisation: $organisation, agentId: $agentId) === true) {
			return 'skipped_budget';
		}

		return null;
	}//end skippedStatus()

	/**
	 * Whether the organisation's kill-switch is engaged.
	 *
	 * @param string $organisation The triggering object's organisation, '' when it has none.
	 *
	 * @return bool
	 */
	private function killSwitchOn(string $organisation): bool {
		return $organisation !== '' && $this->scheduleService->isOrganisationEngaged(organisation: $organisation) === true;
	}//end killSwitchOn()

	/**
	 * The triggering object named by the payload, read without RBAC. A payload
	 * without a full subject identity, or naming an object that does not
	 * exist, is logged and skipped.
	 *
	 * @param array<string,mixed> $payload The event payload.
	 *
	 * @return ObjectEntity|null The triggering object, or null to skip the run.
	 */
	private function resolveSubject(array $payload): ObjectEntity|null {
		$subjectUuid = (string)($payload['subjectUuid'] ?? '');
		$subjectRegister = (string)($payload['subjectRegister'] ?? '');
		$subjectSchema = (string)($payload['subjectSchema'] ?? '');

		if ($subjectUuid === '' || $subjectRegister === '' || $subjectSchema === '') {
			$this->logger->warning('Hermiq flow-agent run missing subject identity; skipping.');
			return null;
		}

		$object = $this->objectService->find(
			id: $subjectUuid,
			options: new ObjectFindOptions(register: $subjectRegister, schema: $subjectSchema),
			_rbac: false,
			_multitenancy: false
		);

		if (($object instanceof ObjectEntity) === false) {
			$this->logger->warning(
				sprintf('Hermiq flow-agent run: triggering object %s not found; skipping.', $subjectUuid)
			);
			return null;
		}

		return $object;
	}//end resolveSubject()

	/**
	 * GATE 2: deliver the soft budget warnings (never fatal) and tell whether the
	 * hard cap blocks this run. Mirrors ScheduleService::dispatch()'s identical gate.
	 *
	 * @param string $organisation The object's organisation.
	 * @param string $agentId      The agent reference from the payload.
	 *
	 * @return bool Whether the budget hard cap blocks the run.
	 */
	private function budgetBlocks(string $organisation, string $agentId): bool {
		try {
			$this->budgetService->checkAndDeliverWarnings(organisation: $organisation, agentId: $agentId);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq flow-agent budget soft-threshold check failed: ' . $e->getMessage(),
				['exception' => $e]
			);
		}

		return $this->budgetService->isBlocked(organisation: $organisation, agentId: $agentId) === true;
	}//end budgetBlocks()

	/**
	 * GATE 3: ensure a single pending Approval for this occurrence (idempotent;
	 * a failing setup is logged) and audit the run as awaiting approval.
	 *
	 * @param ObjectEntity        $object  The triggering object.
	 * @param array<string,mixed> $payload The event payload.
	 *
	 * @return void
	 */
	private function holdForApproval(ObjectEntity $object, array $payload): void {
		$agent = $this->resolveAgent(ref: (string)($payload['agent'] ?? ''));
		$agentOwner = '';
		if ($agent !== null) {
			$agentOwner = (string)($agent->getOwner() ?? '');
		}

		try {
			$this->approvalService->ensurePendingApprovalForFlowRun(context: $payload, agentOwner: $agentOwner);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq flow-agent approval gate setup failed: ' . $e->getMessage(),
				['exception' => $e]
			);
		}

		$this->writeRunAudit(object: $object, outcome: new AgentRunOutcome(status: 'awaiting_approval', summary: '', payload: $payload));
	}//end holdForApproval()

	/**
	 * Run the agent turn (via ScheduleService::runAgentAsOwner — the same
	 * ScheduleService/Engine path a scheduled run uses) and write the output back
	 * to the triggering object's configured `resultField`.
	 *
	 * @param ObjectEntity $object The triggering object.
	 * @param FlowRunInput $input The flow payload an agent run starts from, and its organisation.
	 *
	 * @return bool Whether the run completed successfully (result written).
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-4-wire-input-output-filters-into-scheduleservice-runagentasowner
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
	 */
	private function runAgentAndWriteBack(ObjectEntity $object, FlowRunInput $input): bool {
		$payload = $input->payload;
		$organisation = $input->organisation;
		$agentRef = (string)($payload['agent'] ?? '');
		$prompt = (string)($payload['prompt'] ?? '');
		$skill = $payload['skill'] ?? null;

		if ($agentRef === '' || (string)($payload['resultField'] ?? '') === '') {
			$this->logger->warning('Hermiq flow-agent run missing agent reference or resultField; skipping.');
			return false;
		}

		$actingUser = $this->actingOwner(agentRef: $agentRef);
		if ($actingUser === null) {
			return false;
		}

		$effectivePrompt = $this->effectivePrompt(prompt: $prompt, skill: $skill);

		$startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$status = 'ok';
		$summary = '';

		try {
			// Reused verbatim — same impersonation + feature-flagged engine branch
			// (OR ChatService / in-app Engine) a scheduled run dispatches through.
			$ownerRun = new OwnerRunRequest(owner: $actingUser, agentId: $agentRef, prompt: $effectivePrompt);
			$ownerRun->organisation = $organisation;
			$ownerRun->anchor = $object;
			$summary = $this->dispatchAndWrite(ownerRun: $ownerRun, payload: $payload);
		} catch (Throwable $e) {
			$status = 'error';
			$summary = 'error: ' . $e->getMessage();
			$this->logger->warning(
				sprintf('Hermiq flow-agent run failed for object %s: %s', (string)$object->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}//end try

		$this->writeRunAudit(
			object: $object,
			outcome: new AgentRunOutcome(
				status: $status,
				summary: $summary,
				payload: $payload,
				startedAt: $startedAt
			)
		);

		return $status === 'ok';
	}//end runAgentAndWriteBack()

	/**
	 * Run the agent as its owner and write the output to the payload's `resultField`.
	 *
	 * @param OwnerRunRequest      $ownerRun The run, anchored on the triggering object.
	 * @param array<string, mixed> $payload  The flow payload (resultField, subjectRegister, subjectSchema).
	 *
	 * @return string The agent's output.
	 *
	 * @throws Throwable When the run or the write fails.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function dispatchAndWrite(OwnerRunRequest $ownerRun, array $payload): string {
		$output = $this->scheduleService->runAgentAsOwner(request: $ownerRun);
		$this->writeResultField(
			write: new ResultFieldWrite(
				resultField: (string)($payload['resultField'] ?? ''),
				value: $output,
				subjectUuid: (string)$ownerRun->anchor?->getUuid(),
				subjectRegister: (string)($payload['subjectRegister'] ?? ''),
				subjectSchema: (string)($payload['subjectSchema'] ?? '')
			)
		);

		return $output;
	}//end dispatchAndWrite()

	/**
	 * The uid the run acts as: the owner of the resolved agent, or null (logged) when the agent
	 * cannot be resolved or has no owner.
	 *
	 * @param string $agentRef The agent reference of the flow payload.
	 *
	 * @return string|null The owner uid, or null when the run must be skipped.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function actingOwner(string $agentRef): ?string {
		$agent = $this->resolveAgent(ref: $agentRef);
		if ($agent === null) {
			$this->logger->warning(
				sprintf('Hermiq flow-agent run: agent "%s" could not be resolved; skipping.', $agentRef)
			);
			return null;
		}

		$actingUser = (string)($agent->getOwner() ?? '');
		if ($actingUser === '') {
			$this->logger->warning(
				sprintf('Hermiq flow-agent run: agent "%s" has no owner to act as; skipping.', $agentRef)
			);
			return null;
		}

		return $actingUser;
	}//end actingOwner()

	/**
	 * The prompt sent to the agent: the payload prompt, led by the skill reference when one is named.
	 *
	 * @param string $prompt The payload prompt.
	 * @param mixed  $skill  The payload skill reference, if any.
	 *
	 * @return string The prompt to run.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function effectivePrompt(string $prompt, mixed $skill): string {
		$effectivePrompt = $prompt;
		if (is_string($skill) === true && trim($skill) !== '') {
			// V1: skills become `hermiq.skill.{slug}` TOOLS once installed on the agent
			// (skills-catalog) — there is no runtime skill-injection parameter on
			// ScheduleService::runAgentAsOwner()/ChatService::processMessage() yet, so
			// the reference is surfaced to the model as a prompt directive. Full skill
			// routing lands with the per-agent capability profile (SPECTR-NEXTCLOUD-PLAN.md §6.3).
			$effectivePrompt = sprintf('[skill: %s] %s', trim($skill), $prompt);
		}

		return $effectivePrompt;
	}//end effectivePrompt()

	/**
	 * Resolve the configured agent reference. UUID only in v1 — OpenRegister's
	 * `Agent` entity has no `slug` field yet, so the plan's "agent-uuid-or-slug"
	 * config surface resolves as UUID until OR adds one.
	 *
	 * @param string $ref The configured agent reference.
	 *
	 * @return Agent|null The resolved agent, or null when unresolvable.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function resolveAgent(string $ref): ?Agent {
		if ($ref === '') {
			return null;
		}

		try {
			return $this->agentMapper->findByUuid($ref);
		} catch (Throwable $e) {
			return null;
		}

	}//end resolveAgent()

	/**
	 * Write the agent's output to the triggering object's configured `resultField`,
	 * via OpenRegister's single write-path — a read-modify-write on the whole object,
	 * mirroring how ScheduleService persists its own schedule fields.
	 *
	 * @param ResultFieldWrite $write The agent's answer and the field on the subject object it is written to.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function writeResultField(ResultFieldWrite $write): void {
		$resultField = $write->resultField;
		$value = $write->value;
		$subjectUuid = $write->subjectUuid;
		$subjectRegister = $write->subjectRegister;
		$subjectSchema = $write->subjectSchema;
		$fresh = $this->objectService->find(
			id: $subjectUuid,
			options: new ObjectFindOptions(register: $subjectRegister, schema: $subjectSchema),
			_rbac: false,
			_multitenancy: false
		);

		if (($fresh instanceof ObjectEntity) === false) {
			$this->logger->warning(
				sprintf('Hermiq flow-agent run: object %s vanished before the result could be written.', $subjectUuid)
			);
			return;
		}

		$data = $fresh->getObject();
		$data[$resultField] = $value;

		$this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $subjectRegister, schema: $subjectSchema),
				uuid: $subjectUuid
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end writeResultField()

	/**
	 * Write a redacted, explicit per-run AuditTrail entry on the triggering object
	 * via OpenRegister — mirrors ScheduleService::writeRunAudit()'s
	 * redaction-before-persist contract. Non-fatal by design.
	 *
	 * @param ObjectEntity $object The triggering object.
	 * @param AgentRunOutcome $outcome How one agent run ended, as its audit entry records it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function writeRunAudit(ObjectEntity $object, AgentRunOutcome $outcome): void {
		try {
			$context = $this->auditContext(outcome: $outcome);
			$this->auditTrailMapper->recordObjectEvent(
				event: new ObjectAuditEvent(object: $object, action: 'agent-run', context: $context)
			);
			$this->traceExportQueue?->enqueueRun(context: $context, trigger: 'flow');
		} catch (Throwable $e) {
			$this->warnAuditFailed(object: $object, error: $e);
		}
	}//end writeRunAudit()

	/**
	 * Log that a run's audit entry could not be written; the run itself is never failed for it.
	 *
	 * @param ObjectEntity $object The triggering object.
	 * @param Throwable    $error  What went wrong.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function warnAuditFailed(ObjectEntity $object, Throwable $error): void {
		$this->logger->warning(
			sprintf(
				'Hermiq could not write flow-agent run audit for object %s: %s',
				(string)$object->getUuid(),
				$error->getMessage()
			),
			['exception' => $error]
		);
	}//end warnAuditFailed()

	/**
	 * The context of one agent run's audit entry: how it ended, when, and which agent and
	 * skill versions ran.
	 *
	 * @param AgentRunOutcome $outcome How one agent run ended, as its audit entry records it.
	 *
	 * @return array<string, mixed> The audit context.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function auditContext(AgentRunOutcome $outcome): array {
		$endedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$started = ($outcome->startedAt ?? $endedAt);
		$run     = $this->runFields(outcome: $outcome, times: ['startedAt' => $started, 'endedAt' => $endedAt]);

		return array_merge($run, $this->versionPins(agentId: $run['agentId'], started: $started));
	}//end auditContext()

	/**
	 * How one agent run ended, for its audit entry: status, agent, flow, correlation, timing and the redacted summary.
	 *
	 * @param AgentRunOutcome                                                  $outcome How the run ended.
	 * @param array{startedAt: DateTimeImmutable, endedAt: DateTimeImmutable} $times   When it started and ended.
	 *
	 * @return array<string, mixed> Those fields of the audit context.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function runFields(AgentRunOutcome $outcome, array $times): array {
		return [
			'status' => $outcome->status,
			'agentId' => (string)($outcome->payload['agent'] ?? ''),
			'flowName' => (string)($outcome->payload['flowName'] ?? ''),
			'correlationId' => (string)($outcome->payload['correlationId'] ?? ''),
			'startedAt' => $times['startedAt']->format('c'),
			'endedAt' => $times['endedAt']->format('c'),
			// REDACTION-BEFORE-PERSIST: mask secrets/PII before the append-only write.
			'summary' => $this->redactionService->redact($outcome->summary),
		];
	}//end runFields()

	/**
	 * The agent config version that ran and the skills it exposed, each pinned as of the run's
	 * start (null or empty when unresolvable; never fatal to the run).
	 *
	 * @param string            $agentId The agent UUID.
	 * @param DateTimeImmutable $started When the run started.
	 *
	 * @return array<string, mixed> The version pins.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	private function versionPins(string $agentId, DateTimeImmutable $started): array {
		$skillsUsed = $this->scheduleService->getLastRunSkillsUsed();

		return [
			'agentVersion' => $this->agentVersionService->versionIdAt(agentUuid: $agentId, at: $started),
			'skillsUsed' => $skillsUsed,
			'skillVersions' => $this->skillVersionService->pinsFor(skillUuids: $skillsUsed, at: $started),
		];
	}//end versionPins()
}//end class
