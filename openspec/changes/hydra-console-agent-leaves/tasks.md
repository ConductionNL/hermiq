# Tasks: hydra-console-agent-leaves

Eight tasks. Three are pre-existing-defect fixes, two are the missing abstraction, two are
seed data, one is live verification. **No task creates a forge client, a forge service, or a
Hermiq tool descriptor** — that path is dropped by the architectural pivot.

## Implementation Tasks

### Task 1: Complete the branch base merge
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-object-leaf/spec.md#requirement-the-implementation-branch-carries-both-the-graph-builder-and-the-current-leaf`
- **files**: (merge only — resolve conflicts across `lib/`, `src/`, `appinfo/`; no new file)
- **acceptance_criteria**:
  - GIVEN the in-flight merge of `origin/development` into `feat/agent-graph-builder` WHEN it is completed THEN the branch carries both the agent graph builder and the `mount(el, props)` leaf hand-off (hermiq#44/#47, v0.1.94) and the flow-engine consumer (hermiq#35)
  - GIVEN the merge completes without textual conflict WHEN no leaf render has been observed live THEN the task is NOT done — a clean merge alone is not acceptance
  - GIVEN a console detail page on a Vue-major-mismatched host WHEN the Agent tab is opened THEN the tab body renders its own content, and an empty body is treated as merge failure
- [x] Implement — the change's work landed on `development` itself, so there is no branch
  left to merge. 5 Dec 2026: `development` carries the `mount(el, props)` leaf hand-off
  (`src/integration-leaf.js`, hermiq#44/#47) and the flow-engine consumer
  (`lib/Flow/HermiqAgentNode.php`, hermiq#35). The agent graph builder of
  `feat/agent-graph-builder` was superseded: flows are authored in OpenRegister's flow
  editor (`openspec/specs/flow-authoring/spec.md`), see Task 7's note.
- [ ] Test — blocked on the merge, and acceptance is a LIVE leaf render, not a clean merge.

### Task 2: Align the leaf surface vocabulary across both halves
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-object-leaf/spec.md#requirement-agent-integration-leaf-registration`
- **files**: `lib/Listener/RegisterAgentLeafListener.php`, `src/integration-leaf.js`
- **acceptance_criteria**:
  - GIVEN the PHP descriptor declares `['detail-page','single-entity']` and the JS half declares no `surfaces` key at all WHEN both are edited THEN they name the same set explicitly, every member drawn from OpenRegister's `LeafDescriptor::VALID_SURFACES`
  - GIVEN the leaf ships `widget: CnAgentRunsWidget` with `defaultSize: { w: 4, h: 4 }` WHEN the surface set is chosen THEN it includes the dashboard surfaces the console places that widget on
  - GIVEN the JS half previously declared surfaces by omission WHEN it is edited THEN it declares them explicitly so the cross-layer parity gate has something to compare
  - GIVEN an OpenBuild dashboard page WHEN its widget picker is opened THEN the `hermiq-agent` widget is offered and renders at its default size
- [x] Implement — `RegisterAgentLeafListener::SURFACES` and the `SURFACES` const in
  `src/integration-leaf.js` both declare
  `['user-dashboard','app-dashboard','detail-page','single-entity']` explicitly.
- [x] Test — `tests/Unit/Listener/LeafSurfaceParityTest.php` reads the JS source and
  compares it to the PHP constant, and asserts the dashboard surfaces are present
  because the leaf ships a widget. The widget-picker half is LIVE-ONLY (needs an
  OpenBuild dashboard page).

### Task 3: Make the fail-closed empty context visible
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-object-leaf/spec.md#requirement-declarative-bounded-agent-context-allowlist`
- **files**: `src/components/CnAgentChatTab/CnAgentChatTab.vue`, `lib/Service/Agent/AgentContextBuilder.php`, `l10n/en.json`, `l10n/nl.json`
- **acceptance_criteria**:
  - GIVEN a `finding`, `stage` or `cycle` object WHEN chat context is built THEN only properties named by the schema's `x-openregister-agent-context` are forwarded, verified against a live object rather than a fixture
  - GIVEN a schema with no allowlist WHEN context is built THEN the context is empty and no property is forwarded
  - GIVEN a listed property missing on the instance WHEN context is built THEN it is omitted and the build succeeds
  - GIVEN a resolved context of zero properties WHEN the user opens the chat THEN the surface states in text that no object context is available and does not present the reply as grounded
  - GIVEN the new notice string WHEN the UI is viewed in Dutch and English THEN both are translated
- [x] Implement — `CnAgentChatTab.vue` gains `contextResolved` + `hasBoundedContext`, a
  text notice (`data-testid="cn-agent-chat-tab-no-context"`) and a per-reply
  "not grounded" marker. Both strings are in `l10n/en.json` and `l10n/nl.json`.
  `AgentContextBuilder` needed NO change — its fail-closed resolution was already correct;
  what was missing was only the disclosure.
- [x] Test — `npm run check:agent-context` (the JS mirror's fail-closed matrix) passes.
  The live-object half is LIVE-ONLY: it needs hydra's schemas and is covered by the
  Playwright spec's precondition-guarded case.

### Task 4: Argument-scoped grants in the resolver
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-schema-scoped-whitelist-grants-with-default-deny-for-writedestructive-tools`
- **files**: `lib/Service/Engine/ToolGrantResolver.php`
- **acceptance_criteria**:
  - GIVEN an argument-scoped grant string WHEN it is expanded against the catalog THEN it resolves to the underlying exact tool id with its declared input schema, and no second catalog entry is invented
  - GIVEN the same grant WHEN its constraints are read THEN a pinned value and a closed value set are both representable in one `Agent.tools` string, preserving the ADR-035 `string[]` shape
  - GIVEN an argument-scoped grant over a write/destructive tool WHEN it is classified THEN it still classifies write/destructive for default-deny, dry-run and approval — narrowing never downgrades
  - GIVEN every pre-existing grant form (exact id, `{app}.{schema}.*`, `{app}.{schema}.{verb}`, `*:write`, the no-tools sentinel) WHEN resolution runs THEN each keeps its current meaning with no behaviour change
  - GIVEN an unconstrained exact-id grant for a multi-target tool WHEN it resolves THEN it remains legal and is understood as granting every target
- [x] Implement — `ToolGrantResolver` gains `baseToolIds()`, `argumentConstraints()`,
  `violationFor()` and the `?`/`&`/`in:` grammar; `expandGrant()` reduces an
  argument-scoped grant to its base id and refuses a constrained wildcard. `ToolLoop`
  strips constraints before the facade call (still exactly one catalog fetch).
- [x] Test — `tests/Unit/Service/Engine/ToolGrantResolverArgumentScopeTest.php`: 23 tests,
  including a regression case for every pre-existing grant form.

### Task 5: Constraint enforcement and owner attribution at the dispatch chokepoint
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-argument-constraints-on-a-grant-are-enforced-at-invocation`
- **files**: `lib/Service/Engine/FacadeToolInvoker.php`
- **acceptance_criteria**:
  - GIVEN a conforming invocation WHEN it is checked THEN it proceeds to the remaining governance checks and then to the facade
  - GIVEN a pinned argument that differs, or a value outside a closed set WHEN the tool is invoked THEN the call is refused with a structured error before the facade, and the tool, argument and violated constraint appear in the audit trail
  - GIVEN object text instructing the agent to use a target or value the grant does not permit WHEN it invokes accordingly THEN the call is refused and no prompt, tool description or model rationale relaxes the constraint
  - GIVEN an agent invoking a flow-queueing tool WHEN the run has a resolvable owning UID THEN the queued flow run records it and the flow's steps execute as that owner
  - GIVEN no resolvable owning UID WHEN the same tool is invoked THEN the invocation is refused and no flow run is queued — never defaulted to an empty or system owner
  - GIVEN the existing short-circuits (searchTools, guardrail deny/confirm, approval gate, dry-run) WHEN the new check is added THEN no second invocation path is introduced and their ordering still holds
- [x] Implement — `FacadeToolInvoker.__call()` gains ONE constraint check and ONE owner
  check, both immediately after guardrail `deny` and before every remaining gate. Refusals
  are structured (`grant_constraint_violated` / `owner_unresolved`), never thrown, and each
  records a `refused` trace step naming the tool, the argument and the violated constraint.
  `withFlowOwner()` injects the resolved owner (overwriting any model-supplied value).
- [x] Test — `tests/Unit/Service/Engine/FacadeToolInvokerConstraintTest.php`: 11 tests,
  each refusal asserting the facade was NEVER invoked.
- [x] The queued run records the owner. OpenRegister's `FlowMcpToolProvider::runFlow()`
  used to drop the injected `triggeredBy` (ConductionNL/openregister#2158); it now
  attributes the run to the acting session user. The REFUSAL half was enforced already.
  - Live 2026-12-06 (live-2, sandbox Nextcloud 34.0.6 on PostgreSQL 16; OpenRegister main
    2.2.0-dev.72, hermiq development): an agent granted only `openregister.runFlow` called it
    over the governed MCP transport (run token for the agent, `admin` and a conversation) on a
    published manual-trigger flow, with a forged `triggeredBy: "mallory"` in its arguments. The
    run was queued with `trigger = mcp`, `triggered_by = admin`, `run_as = admin`; the worker
    (`cron.php`) then ran it to its end step (terminal `stopped`, no error), still `triggered_by = admin`.

### Task 6: Seed the Hydra Triage agent
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-object-leaf/spec.md#requirement-a-seeded-read-only-triage-agent-as-data`
- **files**: `lib/Repair/SeedHydraTriageAgent.php`, `appinfo/info.xml`
- **acceptance_criteria**:
  - GIVEN the repair step WHEN it runs twice, with an operator edit in between THEN exactly one agent named "Hydra Triage" exists and the edit survives (idempotent by name, `ObjectService`, system context, per the `Seed*.php` precedent)
  - GIVEN the seeded `tools` list WHEN it is resolved against the live catalog THEN it yields read tools for the hydra schemas plus exactly one argument-scoped command grant, and no create/update/delete tool for any hydra schema
  - GIVEN the command grant WHEN it is written THEN the label vocabulary is resolved from hydra's own state-machine definition at seed time and never hardcoded in Hermiq
  - GIVEN the seeded agent WHEN its policy is read THEN `requiresApproval` is true and `delegationAllowlist` is empty
  - GIVEN an agent that named grants, used no no-tools sentinel, and resolved to zero tools WHEN resolution completes THEN it is reported as a misconfiguration and not run as chat-only; an agent using the sentinel is NOT reported
- [x] Implement — `lib/Repair/SeedHydraTriageAgent.php`, registered in `appinfo/info.xml`
  (install + post-migration), idempotent by name via `ObjectService` in system context.
  The command grant is built from DATA only: the flow id from the
  `hermiq.hydra.commandFlowId` app config the console deployment writes, and the label
  vocabulary from hydra's own `stage` schema enum. When either is unresolvable the grant is
  OMITTED and the agent seeds strictly read-only — never a guessed vocabulary and never an
  unconstrained `openregister.runFlow`.
- [x] Test — `tests/Unit/Repair/SeedHydraTriageAgentTest.php` (8 tests). The
  resolves-to-nothing reporting needed no new code: `ToolGrantResolver::resolvesToNothing()`
  + `ToolGrantResolutionException` already did it; both branches are regression-tested in
  `ToolGrantResolverArgumentScopeTest`.
- [ ] NOTE: on an instance today the command grant will be ABSENT, because neither the app
  config nor hydra's `stage` schema exists yet. That is the specified behaviour, not a gap
  in the seed — but it does mean the command path is unexercised until the hydra repo lands.

### Task 7: Seed the triage agentflow
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/agent-object-leaf/spec.md#requirement-the-triage-loop-is-a-seeded-agentflow-not-bespoke-code`
- **files**: `lib/Repair/SeedHydraTriageFlow.php`, `appinfo/info.xml`
- **acceptance_criteria**:
  - GIVEN the seeded, enabled `agentflow` WHEN a finding object is created THEN `HermiqFlowResolver::flowsForTrigger()` lists it and the engine queues a run that walks the `hermiq.agent-step` node
  - GIVEN a triage run whose turn fails and whose agent step therefore yields an empty string WHEN the flow evaluates its next edge THEN the empty result is treated as "no result" and the flow does NOT proceed to the command step
  - GIVEN the seeded flow definition WHEN its node types are enumerated THEN every node is a built-in engine node, the `hermiq.agent-step` node, or the OpenConnector-backed command node — and none opens an HTTP client from Hermiq code
  - GIVEN an instance where the OpenConnector-backed command node is absent WHEN the flow runs THEN it terminates with the proposed label recorded and no forge write attempted
  - GIVEN the flow object WHEN its trigger fires with no acting user THEN the run is attributed to the NC UID of the person who authored and activated it, and an ownerless flow does not dispatch
- [x] Implement — `lib/Repair/SeedHydraTriageFlow.php`, registered in `appinfo/info.xml`
  BEFORE the agent seed. Nodes: `hermiq.agent-step` → `openregister.route` →
  `openregister.stop` (command branch) / `openregister.stop` (no-result branch). The router
  rule is `{"!!": {"var": "json.triage.label"}}` with `default: "no-result"`, so a failed
  turn's empty string can never reach the command step.
  The command branch is a built-in stop node WHILE the OpenConnector-backed command node
  does not exist — the flow terminates with the proposed label already on the run's items
  and writes nothing. Swapping that one node's `type` is the whole change when the upstream
  half ships.
  The flow ships DISABLED and unowned on purpose: a trigger fires with no acting user, so
  enabling it is the human act that supplies the owner an attributable run needs.
- [x] Test — `tests/Unit/Repair/SeedHydraTriageFlowTest.php` (7 tests), including the
  node-type inventory and the empty-result branch.
- [x] SCHEMA CHANGE, needs a forced register import: `AgentFlow` gained `triggerRegister`
  (already READ by `HermiqFlowResolver::flowsForTrigger()` but never declared, so OR's
  mapper silently dropped it on save — a pre-existing defect) and `owner`. Register bumped
  0.15.1 → 0.15.2, `AgentFlow` 0.1.1 → 0.1.2.
  - 2026-11-29: superseded, no register import needed. Flows are no longer an `AgentFlow`
    schema in hermiq's register: they are stored once by OpenRegister as `Flow` rows
    (`openspec/specs/flow-authoring/spec.md`, REQ-FA-002), where `triggerRegister` and
    `owner` are real columns. `SeededFlowRow::from()` writes `triggerRegister` and leaves
    `owner` null; `SeedHydraTriageFlowTest` asserts `triggerRegister` is `hydra`.

### Task 8: Live end-to-end verification on the console
- **spec_ref**: `openspec/changes/hydra-console-agent-leaves/specs/nc-native-tools/spec.md#requirement-remote-systems-route-through-openconnector`
- **files**: `tests/e2e/`, `docs/agent-object-leaf.md`
- **acceptance_criteria**:
  - GIVEN the repository WHEN it is swept THEN Hermiq's tool catalog contains no forge, label or issue tool, no `lib/Service/Forge/` exists, and no Hermiq provider or service opens an HTTP client to a forge host
  - GIVEN a populated hydra register and console WHEN the loop is exercised — open a finding, chat with bounded context, run the triage agent, approve a command — THEN the run appears in the widget and the command is refused, queued or written according to whether the OpenConnector half is present
  - GIVEN a finding whose text injects an out-of-vocabulary label and a request to skip approval WHEN the agent runs THEN the invocation is refused, the refusal is in the audit trail, and the approval gate still applied
  - GIVEN a dry run and a wildcard-only agent WHEN each is exercised THEN no flow run is queued and the command capability is absent
  - GIVEN every scenario added by this change WHEN gate-19 runs THEN each is referenced by a Playwright e2e test or carries a reason-bearing `@e2e exclude` (the exclusions named in test-plan.md)
  - GIVEN nothing under `OCA\OpenRegister` is statically analysable in this repo WHEN cross-app behaviour is signed off THEN it is on live observation, not on a green analyzer
- [x] Implement — `tests/e2e/spec-coverage/hydra-console-agent-leaves.spec.ts` written, and
  `docs/agent-object-leaf.md` updated with the render surfaces, the empty-context state, the
  argument-scoped grant grammar and the owner-attribution rule.
  Repository sweep confirmed: no `lib/Service/Forge/`, no forge/label/issue tool descriptor,
  and `IClientService` is used only by the two named web-research exceptions.
- [ ] Test — NOT RUN. The Playwright specs are written but not executed; several cases skip
  loudly on a missing `hydra` register or console page rather than passing vacuously. Live
  sign-off is still outstanding, and no cross-app claim in this change may be signed off on
  the green PHPUnit run alone.
  - 6 Dec 2026, RUN (live lane live-2; sandbox Nextcloud 34.0.6, PostgreSQL 16, OpenRegister main 2.2.0-dev.72, hermiq development 8b2e9d89): `hydra-console-agent-leaves.spec.ts` 4 passed, 1 skipped. Passed against the live catalog: the Hydra Triage agent is seeded exactly once, approval-gated, read-only; it holds at most one command grant and none unconstrained; the triage flow is seeded once with its trigger and permitted step types only; the seeded flow is never enabled and unowned. Skipped, by design: the agent chat tab's no-context notice, because the `hydra` register (hydra repo, hydra-register-data-plane) and the console page (hydra-console-openbuild-app) are not installed. That case and Task 1's live leaf render stay open on those two hydra changes.

## Quality checklist

- New business logic covered by PHPUnit unit tests (`tests/Unit/`) — especially the
  argument-scoped grant parser and the pre-dispatch constraint check, which hold the security
  decision; run PHP tests in the `nextcloud:34` container, host PHP is too old
- Grant-grammar regression coverage for every pre-existing form, so the additive change is
  provably additive
- `run-on-object` covered by Newman/Postman tests (202 shape, 400 on missing field, 404
  fail-closed) — unchanged in this change, re-run as regression
- UI changes covered by Playwright browser tests; the leaf render check must run against a live
  console page, since a registered-but-empty leaf is the failure mode being guarded
- Mocks must not be more permissive than reality — grant resolution and catalog assertions run
  against the live catalog
- All tests pass (`composer test`, `newman run`); `composer check:strict` clean, including any
  pre-existing issues touched
- `docs/agent-object-leaf.md` updated with the console surfaces and the argument-scoped grant
  form (ADR-010)
- Dutch (`nl_NL`) and English (`en_US`) strings added for the empty-context notice, run
  statuses, approval text and every user-facing refusal message (ADR-005/ADR-007); tool ids,
  error codes and LLM-facing descriptions stay untranslated English identifiers
- Secrets in fixtures, docs and specs use obvious placeholders only (`YOUR_PAT_HERE`, nil UUID)
  — gitleaks runs on these files; this change introduces no credential of its own
- `openspec validate hydra-console-agent-leaves` passes
