# Human Approval Gate Specification

**Status**: active (all three changes merged to `development` + live-verified; tenant model = OR org UUID)

**Feature tier**: V1

**OpenSpec changes:**
- `openspec/changes/archive/2026-09-06-human-approval-gate-schema/` — Approval + TenantControl schemas + Schedule.requiresApproval/reviewer/reviewerType (kind: config) — **done**
- `openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/` — dispatcher gate + kill-switch + approve/deny/kill-switch endpoints (kind: code) — **done, live-verified**
- `openspec/changes/archive/2026-09-06-human-approval-gate-ui/` — approval inbox + kill-switch toggle + reviewer picker (kind: code) — **done, Playwright-verified** (kill-switch keys on the OpenRegister organisation UUID, not an NC group)
- `openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/` — routes an un-granted destructive tool invocation through the approval gate (ADR-063 consumer side; kind: code) — **DONE** (adds `sourceType: "tool"` to the Approval state machine)
- `openspec/changes/archive/2026-10-01-approval-verification-contract/` — a signed verdict on a staged batch for another app (integriq), the batch binding stored on the approval, the acting agent passed to integriq's agent tools (hermiq#1045; kind: code) — **done**

## Purpose

Provides a durable human-approval gate and a tenant-wide kill-switch for autonomous agent runs, in
line with the EU AI Act Article 14 human-oversight obligation. Approval is modeled as an OpenRegister
object state machine (pending → approved/denied) enforced synchronously in the dispatch loop, so no
gated action can execute without a recorded human decision, and an org admin can halt all runs for
their tenant instantly.
## Requirements
### Requirement: Approval object state machine enforced before execution
The system MUST model each gated action as an `Approval` OpenRegister object with state `pending`,
`approved`, or `denied`, and the dispatch loop MUST block execution of the gated action until the
`Approval` object reaches `approved`. An agent configured with `requiresApproval` MUST NOT be
reachable as a `sub-agent-delegation` target: a delegation attempt targeting such an agent MUST be
refused outright (no `Approval` object is created and no synchronous wait occurs), while the target
agent MUST remain runnable through its own schedule or flow trigger, which retain the full
pending/approved/denied gate.
<!-- Previous behavior: the gate applied to scheduled and flow/webhook-triggered runs, which support
     pausing and resuming via a pending Approval; delegation (a synchronous, in-turn tool call with
     no pause/resume mechanism) did not exist. -->

#### Scenario: An agent run reaches a gated action awaiting approval
- GIVEN an agent's run reaches a step configured to require human approval
- WHEN the dispatch loop creates an `Approval` object in `pending` state
- THEN the system MUST NOT execute the gated action
- AND execution MUST remain blocked until the `Approval` object's state changes to `approved`
- @e2e exclude needs a model that calls a gated tool on demand; covered by FacadeToolInvokerTest::testUngrantedDestructiveToolRoutesThroughApprovalGate (the tool is never invoked, the call answers pending with its approval id) and ScheduleServiceTest::testApprovalGateCreatesPendingAndSkipsRun (phpunit)

#### Scenario: A delegation targets an approval-gated agent

@e2e exclude covered by DelegationServiceTest::testRequiresApprovalTargetRefusesDelegation (phpunit)

- **GIVEN** target agent B has `requiresApproval` set to true
- **WHEN** any allowed agent calls `hermiq.delegateAgent` targeting agent B
- **THEN** the system MUST refuse the delegation with a `delegation_requires_approval` error
- **AND** the system MUST NOT create a pending `Approval` object for this delegation attempt
- **AND** agent B MUST remain reachable via its own schedule's or flow trigger's existing
  approval gate

### Requirement: Human notified via Talk/Notifications
The system MUST notify the responsible human reviewer through Nextcloud Talk or Nextcloud
Notifications whenever a new `Approval` object enters `pending` state.

#### Scenario: A pending approval is created
- GIVEN a new `Approval` object is created in `pending` state for reviewer R
- WHEN the object is persisted
- THEN the system MUST send R a notification via Nextcloud Talk or Notifications
- AND the notification MUST link to the pending approval for review
- @e2e exclude a notification to another person; covered by ApprovalServiceTest::testEnsurePendingApprovalCreatesAndNotifies and DeliveryServiceTest::testApprovalRequestNotifiesEachReviewer (phpunit)

### Requirement: Org-level kill-switch halts all runs
The system MUST provide a per-organisation kill-switch that, when activated, immediately halts
dispatch of all pending and new agent runs for that organisation until deactivated, including a
delegated sub-agent run (`sub-agent-delegation`) attempted by an already-running agent in that
organisation.

#### Scenario: An org admin activates the kill-switch
- GIVEN organisation A has one or more agent runs in progress or scheduled
- WHEN an org admin activates the kill-switch for organisation A
- THEN the system MUST halt dispatch of all in-progress and newly scheduled runs for organisation A
- AND runs for other organisations MUST continue unaffected
- @e2e exclude covered by ScheduleServiceTest::testKillSwitchHaltsOneOrganisationAndLetsTheOtherRun (phpunit)

#### Scenario: An already-running agent attempts to delegate while the kill-switch is engaged
- **GIVEN** organisation A's kill-switch is engaged while agent A (organisation A) is already
  mid-turn
- **WHEN** agent A's turn calls `hermiq.delegateAgent` targeting an allowed agent
- **THEN** the system MUST refuse the delegation with a `delegation_killswitch` error before
  invoking the target agent
- **AND** agent A's already-in-progress turn MUST be allowed to finish uninterrupted
- @e2e exclude covered by DelegationServiceTest::testKillSwitchRefusesDelegation (phpunit)

#### Scenario: An org admin checks that AI is off
- **GIVEN** the org admin of organisation A engaged its kill-switch on 1 October at 09:00
- **WHEN** an instance admin or the organisation's owner reads the switch of organisation A
- **THEN** the answer says the switch is engaged, with who engaged it and when
- @e2e exclude covered by OrganisationControlControllerTest::testShowSaysWhoEngagedTheSwitchAndWhen (phpunit)

### Requirement: Un-granted destructive tool invocation routes through the approval gate

The system MUST route an agent's attempted invocation of a tool that is NOT covered by an explicit per-agent grant (see `agent-tool-governance`) through this same human-approval gate whenever that tool is classified write/destructive OR its resolved `reach` is `instance` or higher: it MUST create a pending `Approval` object (`sourceType: "tool"`, idempotent on the `agentId` + `toolId` pair) and MUST NOT execute the invocation until that `Approval` reaches `approved`. The two triggers MUST compose as a union, so a tool gated today by its write/destructive classification MUST remain gated whatever its reach. An invocation the agent HAS been explicitly granted proceeds without a new approval (subject to OpenRegister RBAC at invoke time).

The system MUST pass the catalog descriptor to the classification the gate uses, so that a declared `scope`/`destructiveHint`/`readOnlyHint` hint and a declared `reach` are both visible on the gating path and the gate cannot reach a different verdict from default-deny for the same id and descriptor.

The refusal the system returns to the model MUST name the trigger that produced it, including the resolved `reach` when reach is what fired the gate, so a run trace distinguishes a reach-triggered gate from a verb-triggered one rather than reporting an undifferentiated denial.

The system MUST suppress the gate for an invocation whose matching grant entry carries the `#noapproval` waiver, and MUST evaluate that waiver only AFTER the tool has been placed in the agent's resolved set and AFTER argument-constraint enforcement has accepted the invocation's arguments. The waiver MUST NOT add a tool to the resolved set, relax an argument constraint, or affect OpenRegister RBAC.

Unlike the `schedule` and `flow` source types, a `tool` approval resumes NOTHING on decision — the chat turn that attempted the call has already returned. Flipping the status IS the effect: the next invocation attempt of that `(agentId, toolId)` pair finds the decided `Approval` and proceeds, or is blocked permanently by a `denied` one.

<!-- Previous behavior: the gate fired only on the write/destructive classification, evaluated from the
     tool id alone without its descriptor, and there was no way to suppress it for a single grant. -->

#### Scenario: An agent attempts an un-granted destructive tool call

- GIVEN an agent whose grants do not explicitly include a destructive tool
- WHEN the agent's run attempts to invoke that tool
- THEN the system MUST create an `Approval` object in `pending` state for the responsible reviewer
- AND the system MUST NOT invoke the tool until the `Approval` reaches `approved`
- AND a denied `Approval` MUST prevent the invocation from ever executing
@e2e exclude Requires driving a model turn to attempt an un-granted tool call, which no Hermiq UI produces; asserted by unit test on the invoker and by the existing approvals surface coverage.

#### Scenario: An explicitly-granted destructive tool call is not re-gated

- GIVEN an agent whose grants explicitly include a destructive tool (by exact id or write modifier)
- WHEN the agent's run invokes that tool
- THEN the system MUST NOT require a new `Approval` solely because the tool is destructive
- AND OpenRegister RBAC MUST still authorize the invocation at invoke time
@e2e exclude Requires driving a model turn; asserted by unit test on the gate predicate.

#### Scenario: An un-granted external-reach read tool is gated

- **GIVEN** an agent whose grants do not explicitly include a `read`-scoped tool whose resolved
  `reach` is `external`
- **WHEN** the agent's run attempts to invoke that tool
- **THEN** the system MUST create a pending `Approval` object rather than dispatching
- **AND** the refusal returned to the model MUST name `external` as the reach that fired the gate
@e2e exclude Requires driving a model turn against an egress tool; asserted by unit test on the gate predicate and its refusal envelope.

#### Scenario: A low reach does not un-gate a destructive tool

- **GIVEN** an agent whose grants do not include a `delete`-scoped tool whose resolved `reach` is
  `self`
- **WHEN** the agent's run attempts to invoke that tool
- **THEN** the system MUST still create a pending `Approval` object rather than dispatching
@e2e exclude Non-regression assertion on the gate predicate; asserted by unit test comparing pre- and post-change verdicts.

#### Scenario: The gate honours a declared hint that contradicts the verb suffix

- **GIVEN** a 3-segment derived id whose verb reads `get` but whose descriptor declares
  `destructiveHint: true`, not covered by any explicit grant
- **WHEN** the agent's run attempts to invoke it
- **THEN** the system MUST gate the invocation
- **AND** the gate's verdict MUST match the verdict default-deny reaches for the same id and
  descriptor
@e2e exclude Closes a descriptor-not-threaded bypass on an internal call path; asserted by unit test asserting both classification call sites agree.

#### Scenario: A waived grant suppresses the gate for that grant only

- **GIVEN** an agent granted `{toolId}#noapproval` for a tool the gate would otherwise fire on
- **WHEN** the agent invokes `{toolId}` with conforming arguments
- **THEN** the system MUST dispatch the invocation without creating a pending `Approval`
- **AND** an invocation of any other gated tool MUST still create a pending `Approval`
@e2e exclude Requires driving a model turn against a waived tool; asserted by unit test on the gate predicate.

#### Scenario: A waiver does not suppress the gate when the arguments do not conform

- **GIVEN** an agent granted `{toolId}?{argument}=in:{a},{b}#noapproval`
- **WHEN** the agent invokes `{toolId}` with `{argument}` set outside that set
- **THEN** the system MUST refuse the invocation with the existing `grant_constraint_violated`
  outcome before the gate is consulted
- **AND** the system MUST NOT dispatch the invocation
@e2e exclude Requires driving a constrained tool call from a model turn; asserted by unit test on the invoker's ordering of constraint check and gate.

### Requirement: A granted external write asks for confirmation by default (REQ-APEXT-001)

The system MUST classify a tool `confirm` when the organisation's guardrail policy has no classification for it, the agent is granted the tool, the tool is classified write/destructive, AND its resolved `reach` is `external`. The system MUST use OpenRegister's write/destructive and reach classifiers for this, so the default agrees with default-deny and the approval gate for the same id and descriptor.

The system MUST suppress that confirmation for an invocation whose matching grant entry carries the `#noapproval` waiver, under the same ordering and limits as every other waiver (after `deny`, after argument-constraint enforcement, after the owner check; never for a computer action). An explicit organisation classification MUST win over the default. A tool the agent is not granted MUST keep routing through the approval gate unchanged.

#### Scenario: A granted external write meets a person

- **GIVEN** an agent granted a tool whose scope is a write and whose reach is `external`, and no policy classification for it
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST create a pending tool-call `Approval` and MUST NOT invoke the tool
@e2e exclude Requires driving a model turn against an external write tool; asserted by unit test on the invoker.

#### Scenario: A waived grant runs the external write

- **GIVEN** the same agent with the grant entry `{toolId}#noapproval`
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST invoke the tool without creating an `Approval`
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.

#### Scenario: The organisation's own classification wins

- **GIVEN** a granted external write the organisation's policy classifies `auto`
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST invoke the tool without creating an `Approval`
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.

#### Scenario: A read or an in-instance write is not asked

- **GIVEN** a granted read tool with reach `external`, or a granted write tool with reach `instance`
- **WHEN** the agent's run invokes it
- **THEN** the system MUST NOT create an `Approval` because of this requirement
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.

### Requirement: A reviewer sees what a held action will do (REQ-APPREV-001)

The approvals inbox MUST offer "Details" on every pending approval. For a held tool call the details MUST name the tool, say whether it reads, changes, sends or deletes, name its reach, and show its arguments as stored after redaction. For a held run of a schedule, flow or webhook the details MUST list the agent's granted tools with the same labels. The details MUST show why the action was held. Approve and deny MUST be available from the details.

#### Scenario: A reviewer checks a held deletion
@e2e exclude covered by tests/vitest/approval-preview-modal.spec.js 'shows a held deletion with its effect, its reach and the path it would delete' (vitest) and ApprovalPreviewBuilderTest::testAHeldDeletionSaysWhatItDeletesAndHowFarItReaches (phpunit): the dialog shows the tool, 'Deletes', 'Your own files and data' and the stored path, and the builder produces those fields. Opening it from the inbox row is covered by tests/vitest/approval-inbox-rows.spec.js 'opens the details of a row, and closes them again' (vitest).
- GIVEN a reviewer with a pending approval for the agent "Archive helper" to call a tool that deletes a file
- WHEN they open "Details" on it in the approvals inbox
- THEN they see the tool's name, "Deletes", the reach "Your own files", and the file path it would delete

#### Scenario: A reviewer checks a held scheduled run
@e2e exclude covered by tests/vitest/approval-preview-modal.spec.js 'shows a held run with its prompt and each granted tool with its effect and reach' (vitest) and ApprovalPreviewBuilderTest::testAHeldRunListsTheGrantedTools (phpunit): the dialog shows the prompt and each granted tool with what it does and how far it reaches.
- GIVEN a pending approval for the weekly run of "Supplier digest"
- WHEN the reviewer opens "Details"
- THEN they see the prompt, and the tools the agent may use with what each does and how far it reaches

### Requirement: The Talk request names the tool and its reach (REQ-APPREV-002)

When a held tool call is posted to Nextcloud Talk for approval, the message MUST name the tool and its reach.

#### Scenario: A reviewer decides in Talk
- GIVEN a held tool call posted to the reviewers' Talk room
- WHEN the reviewer reads the message
- THEN it names the tool and says how far it reaches before they react
- @e2e exclude Talk delivery, covered by PHPUnit on the message text

### Requirement: Hermiq answers a signed verdict on a toolcall approval (REQ-APVER-001)

The system MUST answer `POST /api/approvals/verify` with `{approvalId, toolId, binding, actingAgent, nonce}` by HTTP 200 and `{verdict, signature}`, where the verdict echoes the five fields, carries `approved`, `reason`, `decidedBy`, `decidedAt`, `expiresAt` and `issuedAt`, and the signature is a base64 Ed25519 detached signature over the verdict's canonical JSON with the key published as the app value `approval_verdict_public_key`. `approved` MUST be true only when the approval is an approved, unexpired `toolcall` approval for that tool, binding and agent, decided by a person who is neither the acting agent nor its principal. When the reason is `unknown` or `binding-mismatch`, `decidedBy`, `decidedAt` and `expiresAt` MUST be null, because the route is public and an approval id alone must not reveal who decided it, or when.

#### Scenario: An approved batch is confirmed

@e2e exclude covered by ApprovalVerdictServiceTest::testAnApprovedBatchIsConfirmedAndSigned (phpunit)

- GIVEN the approval "a1" for `integriq.replayDeadLetters`, binding "b1" and agent "g1", approved by "anna" five minutes ago
- WHEN integriq posts approvalId "a1", toolId `integriq.replayDeadLetters`, binding "b1", actingAgent "g1" and a nonce
- THEN the verdict says `approved: true`, reason `approved`, decidedBy "anna", echoes the nonce
- AND the signature verifies against the published public key

#### Scenario: A verdict for another batch is refused

@e2e exclude covered by ApprovalVerdictServiceTest::testARefusalNamesItsReason (phpunit)

- GIVEN the same approval
- WHEN integriq posts binding "b2"
- THEN the verdict says `approved: false` with reason `binding-mismatch`

#### Scenario: The agent approved its own batch

@e2e exclude covered by ApprovalVerdictServiceTest::testARefusalNamesItsReason (phpunit)

- GIVEN the approval was decided by the agent's acting user
- WHEN integriq asks
- THEN the verdict says `approved: false` with reason `approver-is-agent`

#### Scenario: A mismatched verdict reveals no decision
- GIVEN the approval "a1" for `integriq.replayDeadLetters`, binding "b1" and agent "g1", approved by "anna"
- WHEN a caller posts approvalId "a1" with binding "b2"
- THEN the verdict says `approved: false` with reason `binding-mismatch`
- AND `decidedBy`, `decidedAt` and `expiresAt` are null
- @e2e exclude public JSON contract, covered by PHPUnit ApprovalVerdictServiceTest::testAnIdentityRefusalRevealsNoDecision

### Requirement: A staged batch raises an approval that keeps its binding (REQ-APVER-002)

When an `integriq.*` tool answers `status: staged` with a `proposal` and a `binding`, the system MUST raise one pending `toolcall` approval for that agent and tool that stores the binding, and MUST return its id to the agent as `approvalId` in the tool result.

#### Scenario: An agent stages a dead-letter replay
- GIVEN an agent calls `integriq.replayDeadLetters` for 14 ids
- WHEN integriq answers `status: staged` with binding "b1"
- THEN a pending approval with binding "b1" waits for the reviewer
- AND the agent's tool result carries its `approvalId`
- @e2e exclude covered by FacadeToolInvokerIntegriqTest::testAStagedBatchRaisesAnApprovalAndReturnsItsId (phpunit)

### Requirement: Hermiq passes the acting agent to integriq's agent tools (REQ-APVER-003)

The system MUST set `agentId` to the running agent's id in the arguments of the six integriq agent tools, overwriting any value the model supplies.

#### Scenario: The model names another agent
- GIVEN agent "g1" calls `integriq.runSynchronization` with `agentId: "g2"`
- WHEN Hermiq dispatches the call
- THEN integriq receives `agentId: "g1"`
- @e2e exclude covered by FacadeToolInvokerIntegriqTest::testTheActingAgentIsInjected (phpunit)

### Requirement: Reviewer approval inbox lists pending approvals routed to the user

The system MUST provide an "Approvals" view, reachable from the app navigation, that
lists the pending `Approval` objects for which the current user is the resolved
reviewer (the designated user, or a member of the reviewer group). Each row MUST show
the schedule name, the bound agent, the prompt, and the `requestedAt`, and MUST offer
**Approve** and **Deny** actions. An approval the current user may not decide MUST NOT
be actionable for them.

#### Scenario: A reviewer sees their pending approvals
@e2e exclude covered by ApprovalInboxTest::testListPendingForReviewer (phpunit) and tests/vitest/approval-inbox-rows.spec.js 'draws one row per held run, with its schedule, agent and prompt' (vitest): only approvals routed to the caller are listed, and each row shows the schedule, agent and prompt with its approve and deny actions. The request time column is not asserted.

- **GIVEN** a pending `Approval` whose resolved reviewer is the current user (directly
  or via the reviewer group)
- **WHEN** the user opens the Approvals view
- **THEN** the view MUST list that pending `Approval` with the schedule name, agent,
  prompt, and requested time, and Approve/Deny actions
- **AND** approvals routed to a different reviewer MUST NOT appear as actionable

### Requirement: Dispatcher blocks a gated run and creates a pending Approval

The dispatcher MUST NOT invoke the bound agent when a due schedule (or an on-demand
`runNow`) has `requiresApproval=true`. Instead it MUST create an `Approval`
OpenRegister object in `status=pending` carrying the schedule's `scheduleId`,
`agentId`, `prompt`, and `requestedAt`, inheriting the schedule's `owner` and
`organisation` through `ObjectService`, and MUST return without running the gated
action. The dispatcher MUST resolve the reviewer from the schedule's `reviewer` /
`reviewerType` and copy the resolved `reviewer`/`reviewerType` onto the pending
`Approval`; when the schedule's `reviewer` is empty the dispatcher MUST default the
reviewer to the schedule `owner` (`reviewerType=user`), preserving backward
compatibility. The run MUST execute only after the `Approval` reaches `approved`. The
at-most-once run-state advance MUST still be applied so the schedule does not enqueue
a duplicate pending `Approval` on every subsequent tick.

#### Scenario: A due gated schedule creates a pending approval instead of running

@e2e exclude covered by ScheduleServiceTest::testApprovalGateCreatesPendingAndSkipsRun (phpunit)

- **GIVEN** an enabled `Schedule` with `requiresApproval=true` whose `nextRun` is due
- **WHEN** the dispatcher processes it during a tick
- **THEN** the dispatcher MUST NOT call the OpenRegister agent runtime
- **AND** a new `Approval` object in `status=pending` MUST be created via
  `ObjectService` carrying the schedule's `scheduleId`, `agentId`, `prompt`, and a
  `requestedAt`, with the schedule's `owner`/`organisation` inherited

#### Scenario: The pending approval is routed to the schedule reviewer

- **GIVEN** a due gated `Schedule` whose `reviewer` is a group id and
  `reviewerType=group`
- **WHEN** the dispatcher creates the pending `Approval`
- **THEN** the `Approval` MUST carry that `reviewer`/`reviewerType` so the decision is
  routed to the group (not the owner)
- **AND** when the schedule's `reviewer` is empty, the `Approval` MUST default
  `reviewer` to the schedule owner with `reviewerType=user`
- @e2e exclude covered by ApprovalServiceTest::testAGroupReviewerIsCopiedOntoThePendingApproval and ::testEmptyReviewerDefaultsToOwner (phpunit)

#### Scenario: Run-now on a gated schedule also gates

@e2e exclude covered by ScheduleServiceTest::testRunNowGatesApprovalWhenNotBypassed (phpunit)

- **GIVEN** a `Schedule` with `requiresApproval=true`
- **WHEN** the owner presses "Run now"
- **THEN** the agent MUST NOT run immediately
- **AND** a pending `Approval` MUST be created exactly as for a scheduled tick

### Requirement: Approving an approval executes the gated run

The system MUST allow only the designated **reviewer** (the `Approval.reviewer` user,
or any member of the `Approval.reviewer` group when `reviewerType=group`) or an
instance admin to approve a pending `Approval`; the schedule owner MUST NOT be able to
approve unless they are themselves the reviewer (separation of duties, Art. 14). On approval the
system MUST set the `Approval` to `status=approved` with `decidedAt` and `decidedBy`,
record the decision in the hash-chained `AuditTrail` (after redaction), and then
execute the gated run by reusing the existing `runNow` dispatch path for the bound
schedule. The approve endpoint MUST be IDOR-guarded: it loads the `Approval` with RBAC
and refuses with 404 unless the caller is the resolved reviewer (or reviewer-group
member) or an instance admin.

#### Scenario: The reviewer approves a pending approval

@e2e exclude covered by ApprovalServiceTest::testApproveStampsTheDecisionAndAuditsIt and ::testApproveTransitionsAndRunsBypassed (phpunit) and ApprovalControllerTest::testReviewerApproves (phpunit): the Approval becomes approved with decidedBy and a decidedAt date, one approve entry is written to the audit trail, and the schedule runs through runNow with the gate bypassed. Group reviewers are the inbox's isReviewer and not driven here.

- **GIVEN** a pending `Approval` for schedule S whose reviewer is user R (or group G)
- **WHEN** R (or a member of group G) calls the approve endpoint for that `Approval`
- **THEN** the `Approval` MUST become `status=approved` with `decidedAt`/`decidedBy`
  set and an `AuditTrail` entry recorded
- **AND** schedule S's bound agent MUST then run via the shared `runNow` path

#### Scenario: A non-reviewer cannot approve

@e2e exclude covered by ApprovalControllerTest::testNonReviewerRefused (phpunit)

- **GIVEN** a pending `Approval` whose reviewer is user R
- **WHEN** a different user who is neither R, a member of the reviewer group, nor an
  instance admin (including the schedule owner when owner ≠ reviewer) calls the approve
  endpoint
- **THEN** the system MUST refuse with 404 and MUST NOT run the gated action

### Requirement: Denying an approval prevents the gated run

The designated reviewer (or reviewer-group member) or an instance admin MUST be able
to deny a pending `Approval`, under the same separation-of-duties guard as approve. On
denial the system MUST set the `Approval` to `status=denied` with `decidedAt`,
`decidedBy`, and an optional `reason`, record the decision in the `AuditTrail`, and
MUST NOT execute the gated run now or later. The deny endpoint MUST be IDOR-guarded
identically to approve.

#### Scenario: The reviewer denies a pending approval

@e2e exclude covered by ApprovalServiceTest::testDenyStampsTheDecisionAndAuditsItWithTheReason and ::testDenyTransitionsAndDoesNotRun (phpunit) and ApprovalControllerTest::testReviewerDenies (phpunit): the Approval becomes denied with decidedBy, a decidedAt date and the reason, one deny entry carrying the reason is audited, and nothing resolves the schedule service, so the run never fires.

- **GIVEN** a pending `Approval` for schedule S whose reviewer is user R
- **WHEN** R calls the deny endpoint with a reason
- **THEN** the `Approval` MUST become `status=denied` with `decidedAt`/`decidedBy`/
  `reason` set and an `AuditTrail` entry recorded
- **AND** schedule S's gated agent MUST NOT run as a result of this approval

### Requirement: An admin SHALL be able to switch AI off for one department

The system SHALL let an admin mark Nextcloud groups as departments and let each agent name the
department it runs for. The set of departments SHALL be configuration, never a fixed list in code.
An admin SHALL be able to switch AI off for one department. While a department is off, the system
SHALL refuse every new run of that department's agents and record each refusal in the audit trail.
Runs of other departments SHALL continue. The organisation-wide kill-switch SHALL still stop
everything, whatever the department switches say.

Rows: `co-disable-dept` (hermiq matrix).

#### Scenario: A department that is off refuses its agents' runs
@e2e exclude covered by ScheduleDepartmentGateTest::testAnOffDepartmentHoldsOnlyItsOwnAgents (phpunit): with Sociaal domein off and Burgerzaken on, the gate answers skipped_department_off for the Sociaal domein agent and nothing for the Burgerzaken agent. The dispatcher records that status through the shared recordGateSkip, covered by ScheduleServiceTest::testAnUnreadableAgentDepartmentHoldsTheRun (the status on the schedule); the audit entry of a department skip is asserted for the kill-switch only (testKillSwitchSkipsRun).
- **GIVEN** the departments Burgerzaken and Sociaal domein, each with an agent
- **WHEN** an admin switches AI off for Sociaal domein and both agents are due to run
- **THEN** the Sociaal domein agent's run is refused and the refusal is recorded
- **AND** the Burgerzaken agent's run goes ahead

@e2e exclude a server-side gate with no screen of its own. `ScheduleDepartmentGateTest::testAnOffDepartmentHoldsOnlyItsOwnAgents` (phpunit) sees the Sociaal domein agent's run held as `skipped_department_off` and the Burgerzaken agent's let through. The refusal appears in the evidence file, read back by `DepartmentEvidenceTest::testTheEvidenceListsTheSwitchAndTheRefusedRuns`; the write of the refusal itself is not asserted here.

#### Scenario: The organisation kill-switch wins over a department that is on
@e2e exclude covered by ScheduleDepartmentGateTest::testTheKillSwitchWinsOverADepartmentThatIsOn (phpunit): with the organisation's switch engaged, an agent of a department that is on is answered skipped_killswitch.


- **GIVEN** a department whose AI switch is on
- **WHEN** an admin engages the organisation-wide kill-switch
- **THEN** that department's agents do not run either

@e2e exclude a server-side gate with no screen of its own. `ScheduleDepartmentGateTest::testTheKillSwitchWinsOverADepartmentThatIsOn` (phpunit) engages the kill-switch for an agent whose department is on and sees its run held as `skipped_killswitch`.

#### Scenario: Only an admin switches a department
@e2e exclude covered by DepartmentControlControllerTest::testOnlyAnAdminSwitchesADepartment (phpunit): a user who is not an administrator gets 403 and nothing is saved, so the department keeps its state.
- **WHEN** a user who is not an admin tries to switch a department off
- **THEN** the system refuses the change and the department's state stays as it was

@e2e exclude covered by `DepartmentControlControllerTest::testOnlyAnAdminSwitchesADepartment` (phpunit): a caller who is not an admin gets 403 and nothing is written. The department marker's own guard is `AgentDepartmentGuardListenerTest::testAMemberCannotChangeTheDepartment`.

### Requirement: An admin SHALL be able to download evidence that AI was off for a department

For each department the system SHALL show whether AI is on or off, who switched it off and when,
and how many runs it refused since. An admin SHALL be able to download an evidence file for a
department. The file SHALL list each switch event with who and when, and every run refused while
the department was off, taken from the audit trail.

Rows: `co-disable-dept` (hermiq matrix).

#### Scenario: The evidence file lists the switch and the refused runs
@e2e exclude covered by DepartmentEvidenceTest::testTheEvidenceListsTheSwitchAndTheRefusedRuns and DepartmentControlControllerTest::testTheEvidenceIsADownloadNamedAfterTheDepartment (phpunit): the evidence names the admin and the time of each switch and lists the runs refused while off, taken from the audit entries; the download is named after the department.
- **GIVEN** an admin switched Sociaal domein off at 14:00 and one run was refused at 15:10
- **WHEN** the admin downloads the evidence for Sociaal domein
- **THEN** the file names the admin, the time 14:00, and the run refused at 15:10

@e2e exclude covered by `DepartmentEvidenceTest::testTheEvidenceListsTheSwitchAndTheRefusedRuns` (phpunit): the evidence names the admin, the switch time 14:00 and the run refused at 15:10. The download itself is `DepartmentControlControllerTest::testTheEvidenceIsADownloadNamedAfterTheDepartment`.

#### Scenario: The department list shows who switched it off
@e2e exclude covered by DepartmentEvidenceTest::testTheListShowsWhoSwitchedItOffAndTheRefusedCount (phpunit): the list row says off, who switched it, when, and counts only the refusals since the switch. The approvals page's own rendering of that row is not driven here.
- **WHEN** an admin opens the approvals page while Sociaal domein is off
- **THEN** the department shows "off", the person who switched it off, the time, and the count of refused runs

@e2e exclude covered by `DepartmentEvidenceTest::testTheListShowsWhoSwitchedItOffAndTheRefusedCount` (phpunit, the rows) and the vitest case 'shows a department that is off with who switched it, the refused runs and the evidence link' in tests/vitest/department-switch-list.spec.js (the rendered list).

### Requirement: An agent can ask a person a question with suggested answers (REQ-ASKHOLD-001)

The system MUST offer agents the tool `hermiq.askPerson` with a question, up to four suggested answers and an optional free-text answer. Calling it MUST end the turn. In interactive chat the question MUST show under the answer with a button per suggested answer; choosing one MUST send it as the next message.

#### Scenario: An agent asks which municipality a request is for
@e2e exclude covered by tests/vitest/agent-question-card.spec.js 'shows the question, one button per suggested answer and a text box' and 'emits the chosen suggested answer', tests/vitest/chat-agent-question.spec.js 'sends the chosen answer as the next message' (vitest) and FacadeToolInvokerAskPersonTest (phpunit): the question shows with a button per option and a text box, and the chosen answer is sent as the next message. That the agent then continues with it is the model's turn and is not driven here.
- GIVEN a case handler in chat with an intake agent that cannot tell which municipality a request belongs to
- WHEN the agent calls `hermiq.askPerson` with "Which municipality is this for?" and the options "Utrecht", "Nieuwegein" and "Houten"
- THEN the chat shows the question with three buttons and a text box, and choosing "Houten" sends "Houten" and the agent continues with it

### Requirement: A question in an unattended run goes to the reviewer and the run continues with the answer (REQ-ASKHOLD-002)

The system MUST turn a question asked in a scheduled, flow or webhook run into a pending approval of source type `question`, routed to the run's reviewer or else the agent owner, shown in the approval inbox and in Talk. Answering it MUST re-dispatch the run with the answer added. An unanswered question MUST expire as denied after 7 days.

#### Scenario: A nightly run asks the team lead and continues in the morning
@e2e exclude covered by ApprovalServiceAskAndHoldTest::testAQuestionBecomesOnePendingApprovalForTheSchedulesReviewer and ::testAnsweringDispatchesTheRunAgainWithTheAnswer (phpunit) and ApprovalControllerTest::testAReviewerAnswersAQuestion (phpunit): the question becomes one pending approval for the schedule's reviewer, answering dispatches the run again with the answer in its prompt, and the approval keeps the run id, the answer and the new run id. Choosing the answer in the inbox is the controller call, with the service doubled.
- GIVEN a nightly agent run that asks "Close the three duplicate reports?" with the options "Yes, close them" and "No, keep them"
- WHEN the team lead opens the approval inbox in the morning and chooses "Yes, close them"
- THEN the run is dispatched again with the answer, and its run history links the question, the answer and the new run

### Requirement: Written output can be held until a reviewer releases it (REQ-ASKHOLD-003)

The system MUST let an agent owner set `holdOutput` on an agent or a schedule. With it set, scheduled delivery and outbound message tools MUST create a pending approval of source type `draft` instead of sending. The reviewer MUST be able to release it, edit the message and release it, or discard it with a reason. Recipients MUST NOT be editable. The approval MUST record the original and the sent text.

#### Scenario: A weekly report is checked before it reaches the council
@e2e exclude covered by ApprovalServiceAskAndHoldTest::testHeldOutputBecomesAPendingDraftAndIsNotDelivered and ::testAnEditedReleaseDeliversTheEditAndRecordsBothVersions (phpunit) and tests/vitest/draft-review-modal.spec.js 'edits and releases a report with only its new text' (vitest): held output is a pending draft and nothing is delivered, and an edited release delivers the corrected text and records the original and the sent text. The 'Drafts' heading of the inbox is not asserted here.
- GIVEN a schedule with `holdOutput` that delivers a weekly report by email
- WHEN the run finishes
- THEN no mail is sent, the reviewer's inbox shows the draft under "Drafts", and after correcting one figure and choosing "Edit and release" the mail goes out with the corrected text and the approval shows both versions

#### Scenario: Changed recipients are refused
- GIVEN a held mail draft
- WHEN a release request carries a different recipient
- THEN the answer is HTTP 422 and nothing is sent
- @e2e exclude request tampering, covered by PHPUnit

## User Stories

- As a compliance officer, I want gated agent actions to require explicit human approval so that we meet EU AI Act Article 14 obligations.
- As a reviewer, I want to be notified in Talk or Notifications when my approval is needed so that I don't have to poll a dashboard.
- As an org admin, I want a single kill-switch to halt all autonomous runs for my organisation so that I can respond quickly to an incident.
- As an auditor, I want every approval decision recorded durably so that I can reconstruct who approved what and when.
- As a compliance officer, I want an agent that reaches for a destructive tool it was never granted to be STOPPED and escalated to a human, so that default-deny has teeth at invoke time and not just in the UI.

## Acceptance Criteria

- [ ] `Approval` OR object schema exists with states pending/approved/denied
- [ ] Dispatch loop synchronously blocks gated actions until `Approval` reaches `approved`
- [ ] Denied approvals prevent the gated action from ever executing
- [ ] Pending approvals trigger a Talk or Notifications message to the reviewer
- [ ] Org-level kill-switch halts all runs for that tenant only, without affecting other tenants
- [ ] Approval decisions are recorded in OR AuditTrail
- [x] An un-granted write/destructive tool invocation creates a pending `Approval` (`sourceType: "tool"`, idempotent on agentId+toolId) and is NOT executed; a denied one blocks it permanently; an explicitly-granted one is never re-gated

## Notes

Depends on OpenRegister's `AuditTrail` (hash-chain, GDPR) for recording decisions and on Nextcloud
Talk/Notifications for delivery (ADR-005). Related: ADR-004 (governance via OR AuditTrail), ADR-001
(Option C+ boundary). Nextcloud Talk (spreed) is not installed on the current dev instance per
ADR-001 — Notifications fallback must not be optional.
