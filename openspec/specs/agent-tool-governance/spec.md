# Agent Tool Governance Specification

**Status**: in-progress (was: active — backend shipped + unit-verified; frontend source-only, bundle deferred; new change in flight)
**Standards**: EU AI Act (Reg. 2024/1689) Art. 12 (record-keeping) & Art. 14 (human oversight)
**Feature tier**: V1

**OpenSpec changes:**
- `openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/` — the Hermiq consumer side of ADR-063: schema-scoped grants with default-deny, progressive tool disclosure via `hermiq.searchTools`, and the per-agent art.12/14 oversight surface (kind: code) — **DONE**
- `openspec/changes/archive/2026-07-13-hermiq-prefer-tool-hints/` — prefers OpenRegister's now-forwarded `scope`/`destructiveHint`/`readOnlyHint` descriptor hints over the verb-suffix classification heuristic, and fails CLOSED (was fail-open) on a hint-less, non-3-segment id (kind: code) — **DONE**
- `openspec/changes/hydra-console-agent-leaves/` — MODIFIED delta: argument-scoped grant form (e.g. `openregister.runFlow?flowId=…&label=in:a,b,c`) enforced at `FacadeToolInvoker`, flow-run owner attribution (refuse unattributed dispatch), and the one approval-gated command grant with a closed label vocabulary (kind: code) — **in-progress**

## Purpose

Hermiq is the sole agent consumer (ADR-034) of the MCP tool catalog OpenRegister derives under
ADR-063 — a coarse `{appId}.{schema}.{search|get|create|update|delete}` template per opted-in
schema, served through the blessed `ToolRegistryFacade`. A catalog that large breaks three things
on Hermiq's side of the facade, and this capability owns all three:

1. **Progressive disclosure** — a resolved catalog above a configurable threshold is not stuffed
   into the model context; a single `hermiq.searchTools` meta-tool is exposed instead, and full
   descriptors load only for the tools the model selects.
2. **Schema-scoped per-agent grants** — the flat `{appId}.{toolName}` whitelist is unusable for
   hand-curation over a coarse derived catalog, so `Agent.tools` gains a wildcard/verb-subset
   grammar with **default-deny** on write/destructive tools.
3. **The art.12/14 oversight surface** — a per-agent view of who invoked what, when, on which
   data, read from OpenRegister's MCP invocation AuditTrail.

Hermiq CONSUMES the derived catalog; it never derives it and ships no tool code of its own
(ADR-063, gate-27). The authoritative authorization boundary stays OpenRegister RBAC at invoke
time — everything here is a governance/UX layer that only ever NARROWS what an agent can reach.
## Requirements
### Requirement: Progressive tool disclosure for large catalogs
The system MUST NOT place every tool descriptor into the model context when an agent's resolved tool
catalog exceeds a configurable threshold (`IAppConfig('hermiq', 'tools.disclosureThreshold')`,
default **30**); it MUST instead expose a single `hermiq.searchTools` meta-tool and load full
descriptors only for the tools the model selects via that meta-tool (deferred loading). Below the
threshold, all resolved descriptors MAY be placed in context as today.

When embedding generation is available through the OpenRegister vector facade, the
system MUST rank `hermiq.searchTools` matches by embedding similarity between the
query and each resolved descriptor (id + name + description), applying a configurable
similarity floor and the existing result cap; descriptor embeddings MUST be cached
per resolved set and invalidated when the descriptor set or the embedding model
changes. When embedding generation is unavailable, the system MUST rank by the
existing substring match. On both paths the system MUST NOT return, or make
invocable, any tool outside the agent's already-resolved (grant-filtered,
default-denied) set.

#### Scenario: A resolved catalog exceeds the disclosure threshold

@e2e exclude covered by ToolLoopTest::testDisclosureActivatesAboveThreshold (phpunit)

- **GIVEN** an agent whose resolved (grant-filtered) tool catalog contains more tools than the
  configured disclosure threshold
- **WHEN** the engine assembles the agent's turn
- **THEN** the system MUST place only the `hermiq.searchTools` meta-tool (plus any always-on tools)
  into the model context
- **AND** the system MUST NOT place the full set of tool descriptors into the context

#### Scenario: The model searches for and then invokes a deferred tool

@e2e exclude covered by ToolSearchServiceTest::testSearchReturnsOnlyMatchingRegisteredDescriptors and ToolSearchServiceTest::testIsGrantedAndDescriptorReflectRegisteredSet (phpunit)

- **GIVEN** progressive disclosure is active for an agent turn
- **WHEN** the model calls `hermiq.searchTools` with a query
- **THEN** the system MUST return only descriptors from that agent's already-resolved
  (grant-filtered, default-denied) set that match the query
- **AND** the system MUST make the matched tools invocable on a subsequent turn
- **AND** the system MUST NOT return, or make invocable, any tool outside the agent's resolved set

#### Scenario: A paraphrased query finds a granted tool by meaning

@e2e exclude covered by ToolSearchServiceSimilarityTest::testAParaphraseFindsTheToolBestFirst (phpunit)

- **GIVEN** embedding generation is available and a granted tool whose descriptor
  shares no substring with the model's query but matches its meaning
- **WHEN** the model calls `hermiq.searchTools` with that query
- **THEN** the system MUST return that tool's descriptor when its similarity clears
  the configured floor

#### Scenario: Tool search without an embedding backend uses substring matching

@e2e exclude covered by ToolSearchServiceTest::testSearchMatchesByDescription and ToolSearchServiceTest::testUnmatchedQueryReturnsNoMatches (phpunit)

- **GIVEN** no embedding backend is available through the vector facade
- **WHEN** the model calls `hermiq.searchTools`
- **THEN** the system MUST rank by the existing substring match
- **AND** the resolved-set-only restriction MUST hold unchanged

#### Scenario: A small catalog does not trigger disclosure

@e2e exclude covered by ToolLoopTest::testDisclosureDoesNotActivateBelowThreshold (phpunit)

- **GIVEN** an agent whose resolved catalog does not exceed the threshold
- **WHEN** the engine assembles the turn
- **THEN** the system MAY place all resolved descriptors directly into context
- **AND** the `hermiq.searchTools` meta-tool need not be present

### Requirement: Schema-scoped whitelist grants with default-deny for write/destructive tools

The system MUST let a per-agent tool whitelist (`Agent.tools`) be expressed as schema-scoped grants over the derived catalog — an exact tool id, a schema wildcard (`{app}.{schema}.*`), an explicit verb subset (`{app}.{schema}.{verb}`), or a write modifier (`{app}.{schema}.*:write`) — and MUST resolve those grants against the catalog the facade returns. A schema wildcard MUST grant read verbs only; a write or destructive tool MUST be included only when named explicitly or via the write modifier (default-deny).

A grant entry MAY additionally carry argument constraints (`{toolId}?arg=value&other=in:a,b,c`) and MAY end in a `#noapproval` fragment, giving the full grammar `{toolId}[?{constraints}][#noapproval]`. The system MUST split the `#noapproval` fragment off BEFORE splitting on the constraint opener `?`, so that a fragment can never be absorbed into a constraint value or into the base tool id. The fragment MUST NOT participate in grant expansion: a grant resolves to the same catalog id with or without it.

Classification of a tool id as requiring an explicit grant MUST be the UNION of two rules. The first is the existing write/destructive classification, whose precedence is unchanged: (1) the catalog descriptor's declared `scope`/`destructiveHint`/`readOnlyHint` hint, when the descriptor sets one, wins — even over a conflicting verb suffix; (2) otherwise, a 3-segment `{app}.{schema}.{verb}` id classifies from its verb suffix (`create`/`update`/`delete`); (3) otherwise (a hint-less id that is not a 3-segment derived id — a curated or hand-written id) the system MUST classify it write/destructive (fail CLOSED) rather than treat it as read. The second rule is `reach`: a tool whose resolved reach is `instance` or higher MUST also require an explicit grant, whatever its scope. A LOW reach MUST NOT relax the first rule — a tool that is write/destructive under it stays default-denied regardless of reach.

Per-tool annotations (`readOnlyHint`/`destructiveHint`/`scope`/`reach`) MUST be treated as untrusted UX signals used only to RESTRICT — never as the authoritative authorization, which remains OpenRegister RBAC.

`Agent.tools` remains a `string[]` (ADR-035 Decision 4 froze the shape); only the MEANING of each string is extended, so no OpenRegister schema migration is required.

<!-- Previous behavior: classification was the write/destructive rule alone; the grant grammar had no
     fragment, so `#` was unused and a grant ending in `#noapproval` would have been read as part of
     the base id or of the last constraint value. -->

#### Scenario: A schema wildcard grants read verbs only

@e2e exclude covered by ToolGrantResolverTest::testWildcardGrantsReadVerbsOnly (phpunit)

- **GIVEN** an agent whose `Agent.tools` contains `{app}.{schema}.*`
- **WHEN** the resolver expands the grant against the derived catalog
- **THEN** the resolved set MUST include that schema's read tools (`search`, `get`)
- **AND** the resolved set MUST NOT include that schema's write/destructive tools
  (`create`/`update`/`delete`)

#### Scenario: A write tool is granted only when named explicitly

@e2e exclude covered by ToolGrantResolverTest::testExplicitWriteVerbGrantedAlongsideWildcard (phpunit)

- **GIVEN** an agent whose `Agent.tools` contains `{app}.{schema}.*` and `{app}.{schema}.delete`
- **WHEN** the resolver expands the grants
- **THEN** the resolved set MUST include `{app}.{schema}.delete` (named explicitly)
- **AND** the resolved set MUST include the schema's read tools from the wildcard

#### Scenario: An untrusted read-only hint cannot bypass authorization

- **GIVEN** a tool whose annotation claims `readOnlyHint:true` but whose invocation is denied by
  OpenRegister RBAC for the acting user
- **WHEN** the agent invokes that tool
- **THEN** the system MUST let OpenRegister RBAC deny the invocation at invoke time
- **AND** the annotation MUST NOT be used to grant access the RBAC layer would refuse
@e2e exclude covered by tests/Unit/Service/Engine/FacadeToolInvokerRbacDenialTest.php::testAReadOnlyClaimDoesNotTurnAnRbacDenialIntoAnAnswer (phpunit: a tool claiming readOnlyHint reaches the facade, and the facade's RBAC denial is what the agent receives and the trace records as an error)

#### Scenario: A declared hint overrides a conflicting verb suffix

@e2e exclude covered by ToolGrantResolverTest::testHintOverridesConflictingVerbSuffix (phpunit)

- **GIVEN** a 3-segment derived id whose verb suffix would classify it read (e.g. `.get`) but whose
  catalog descriptor declares `destructiveHint: true`
- **WHEN** the resolver classifies the id
- **THEN** the descriptor's `destructiveHint` MUST win — the id is classified write/destructive

#### Scenario: A hint-less curated tool fails closed

@e2e exclude covered by ToolGrantResolverTest::testIsWriteOrDestructiveHintlessClassification and FacadeToolInvokerTest::testUngrantedCuratedTwoSegmentToolNowRoutesThroughApprovalGate (phpunit)

- **GIVEN** a 2-segment curated/hand-written tool id whose catalog descriptor sets none of
  `scope`/`destructiveHint`/`readOnlyHint`
- **WHEN** the resolver classifies the id for an empty-`Agent.tools` ("all tools") default-deny
  resolution, or the id is invoked without being part of an agent's resolved set
- **THEN** the system MUST classify it write/destructive: excluded from the default-deny resolution,
  and routed through the `human-approval-gate` approval gate rather than dispatched directly

#### Scenario: An external-reach read tool is default-denied

- **GIVEN** an agent with an empty `Agent.tools` ("all discovered tools allowed")
- **AND** a catalog tool whose `scope` is `read` and whose resolved `reach` is `external`
- **WHEN** the resolver applies default-deny
- **THEN** the resolved set MUST NOT include that tool
- **AND** the resolved set MUST still include `read`-scoped tools whose reach is `self` or `user`
@e2e exclude Default-deny resolution over a synthesised catalog; asserted by unit test on the grant resolver.

#### Scenario: A low reach does not relax the write/destructive rule

- **GIVEN** a catalog tool whose `scope` is `delete` and whose resolved `reach` is `self`
- **WHEN** the resolver applies default-deny for an empty `Agent.tools`
- **THEN** the resolved set MUST NOT include that tool
- **AND** the verdict MUST be identical to the verdict this resolver produced before reach existed
@e2e exclude Non-regression assertion comparing pre- and post-change classification verdicts; asserted by unit test.

#### Scenario: A waived grant resolves to the same catalog id as an unwaived one

- **GIVEN** two agents, one granted `{toolId}` and the other granted `{toolId}#noapproval`
- **WHEN** the resolver expands each agent's grants against the same catalog
- **THEN** both resolved sets MUST contain exactly `{toolId}`
- **AND** neither resolved set MUST contain an id containing the text `noapproval`
@e2e exclude Resolver-internal expansion assertion on the fragment split order; asserted by unit test.

### Requirement: Per-agent tool-invocation oversight surface (AI Act art.12/14)
The system MUST provide, per agent and tenant-scoped, an oversight view of that agent's tool
invocations — tool id, acting identity, parameter summary, result summary, data touched, and
timestamp — sourced from OpenRegister's MCP invocation audit log, with a retention note and an
export (CSV + JSON). The system MUST NOT fabricate rows when no invocations have been recorded.

#### Scenario: An operator reviews an agent's tool activity

@e2e tests/e2e/spec-coverage/agent-tool-activity.spec.ts
- **GIVEN** an agent that has invoked several tools across past runs
- **WHEN** an authorized operator opens the agent's oversight view
- **THEN** the system MUST list the recorded invocations (newest first) with tool id, acting
  identity, parameter summary, result summary, data touched, and timestamp, scoped to the operator's
  tenant
- **AND** the system MUST offer an export of those rows

#### Scenario: The richer invocation audit shape is not yet available

- **GIVEN** OpenRegister has not yet written the richer per-invocation MCP audit entries
- **WHEN** the oversight view loads
- **THEN** the system MUST degrade to the coarser `run`/tool-call audit entries already available
- **AND** the system MUST indicate the reduced detail rather than erroring or fabricating rows
- @e2e exclude covered by ToolOversightControllerTest::testToolInvocationsDegradesGracefullyWhenRichShapeAbsent (phpunit)

#### Scenario: An agent has no recorded invocations

@e2e tests/e2e/spec-coverage/agent-tool-activity.spec.ts
- **GIVEN** an agent that has never invoked a tool
- **WHEN** the oversight view loads
- **THEN** the system MUST render an empty state
- **AND** the system MUST NOT display any fabricated invocation row

#### Scenario: An operator marks a tool call as misuse

- **GIVEN** an operator on the tool activity of the agent "Woo-triage", which called `hermiq.sendMail` although sending mail is not part of its task
- **WHEN** they select that call, choose "Mark" and enter the reason "Sending mail is not part of this agent's task"
- **THEN** the call shows the label "Misuse" with the operator's name and the date
- **AND** the agent's audit trail records that the operator marked the call, with the reason
- **AND** a mark without a reason is refused
- @e2e exclude covered by ToolCallMarksTest::testAMarkIsRecordedWithTheOperator (phpunit)

### Requirement: The tool-catalogue surface exposes reach alongside scope

The system MUST include each tool's resolved `reach` in the grant-annotated tool catalogue it returns for an agent, alongside the existing `scope` and grant annotation, so that an operator configuring grants can see how far each tool reaches without reading source. The system MUST NOT return a catalogue entry with no `reach`; where a descriptor declares none, the fail-closed `external` value MUST be returned rather than an absent or null field.

#### Scenario: Every catalogue entry carries a reach

- **GIVEN** an agent with a resolved tool catalogue containing both native and derived tools
- **WHEN** an authorized operator reads that agent's tool catalogue
- **THEN** every entry MUST carry a `reach` drawn from the closed vocabulary
- **AND** no entry MUST carry an absent or null `reach`
@e2e exclude covered by tests/Unit/Service/ToolOversight/ToolCatalogViewReachTest.php::testEveryEntryCarriesAReachFromTheClosedVocabulary (phpunit: the catalogue assembler over native, derived and declared-reach descriptors; it fails when an entry loses its reach)

#### Scenario: A tool whose descriptor declares no reach is returned as external

- **GIVEN** a catalogue entry whose descriptor declares no `reach`
- **WHEN** the catalogue is returned
- **THEN** that entry's `reach` MUST be `external`
@e2e exclude covered by tests/Unit/Service/ToolOversight/ToolCatalogViewReachTest.php::testADescriptorWithoutAValidReachIsReturnedAsExternal (phpunit: a descriptor with no reach, a null reach and an out-of-vocabulary reach all come back as external); the live catalogue has no such descriptor, so no browser test can reach it

### Requirement: An agent stops after the tool calls its owner allows (REQ-AGOFF-005)

The system MUST let an agent owner set `maxToolCalls` on an agent, an integer from 1 to 100 with default 10. The system MUST count tool calls within one turn on every provider path and MUST NOT invoke a tool past the cap. The turn MUST end with the model's last answer and the run trace MUST record "Tool call limit reached for this turn".

#### Scenario: A looping agent hits its cap
- GIVEN an agent with `maxToolCalls` 5 that keeps asking for the same search
- WHEN it asks for a sixth tool call in one turn
- THEN the sixth tool is not invoked, the turn ends, and the run trace shows "Tool call limit reached for this turn"
- @e2e exclude engine behaviour, covered by PHPUnit on FacadeToolInvoker and ProviderFactory

#### Scenario: An owner raises the cap on the agent form
@e2e tests/e2e/spec-coverage/agents-switch-off-and-stop.spec.ts
- GIVEN the owner of an agent editing it on the agent form
- WHEN they set "Maximum tool calls per answer" to 25 and save
- THEN the agent page shows 25 and the next turn may make up to 25 tool calls

### Requirement: A failed tool call goes back to the agent as a result, and the turn carries on

The system MUST NOT end an agent's turn because a tool failed, was refused, or returned nothing. Every tool call the engine dispatches (`lib/Service/Engine/FacadeToolInvoker.php`, `dispatchToFacade()` at :1285) MUST return a JSON tool result to the model, which then decides what to do next within the same turn. A failure inside one of hermiq's own tools MUST come back as `{"error": {"code", "message"}}` and MUST NOT throw: `lib/Mcp/HermiqToolProvider.php::invokeTool()` (:793) catches every `Throwable` as `tool_failed` (:883-885) and answers an unknown tool id with `unknown_tool` and the list of available ids (:877-880). A tool the organisation's guardrail policy denies MUST come back as `tool_denied_by_policy` with a readable message (`handleDeniedByPolicy()` at :796), and a tool that needs a human first MUST come back as `approval_required` (:934, :1167). The run trace MUST record each such step with the outcome `error` or `denied`, so the run history shows which call failed while the answer continues. A result that cannot be encoded MUST still reach the model as `{"error":"Tool result could not be encoded"}`.

#### Scenario: A tool throws and the agent answers anyway
- **GIVEN** an agent in a chat turn calls `hermiq.readFile` on a file that cannot be read
- **WHEN** the tool raises an exception
- **THEN** the model receives `{"error": {"code": "tool_failed", "message": "The tool call failed."}}` as the tool result
- **AND** the turn continues, so the agent can try another file or tell the person what went wrong
- **AND** the run trace records the step with the outcome `error`
- @e2e exclude engine behaviour without a page of its own, covered by PHPUnit on FacadeToolInvoker and HermiqToolProvider

#### Scenario: A tool the policy denies is reported, not fatal
- **GIVEN** the organisation's guardrail policy denies a tool the agent calls
- **WHEN** the agent calls it
- **THEN** the tool is not run and the model receives `tool_denied_by_policy` with the message that the policy denies it
- **AND** the run trace records the step with the outcome `denied`
- @e2e exclude engine behaviour, covered by PHPUnit on FacadeToolInvoker

#### Scenario: The model asks for a tool that does not exist
- **GIVEN** a model that names a tool id hermiq does not provide
- **WHEN** the call reaches `HermiqToolProvider::invokeTool()`
- **THEN** the model receives `unknown_tool` with the ids that are available, and can pick one of them
- @e2e exclude engine behaviour, covered by PHPUnit on HermiqToolProvider

### Requirement: An outside agent MUST reach declared tools through a registration

The system MUST publish a tool surface an AI agent outside the instance can call. The
tools it offers MUST be declared by the app that owns the data. hermiq MUST publish
the surface and MUST ship no tool of its own, in the outbound direction as in the
inbound one (ADR-063, gate 27).

An outside agent MUST hold a registration naming the tools it may call. The
registration MUST default-deny every tool that writes, reusing the default-deny rule
this capability already states for per-agent grants rather than stating a second one.

Candidate C-integrations-19 (`integrations.tsv:16`), relevance `should`, driven
passers itop and openproject. OpenProject's evidence: `mount API::Mcp => "/mcp"`,
`app/models/mcp_configuration.rb`, `/admin/mcp_configurations`,
`app/services/mcp_output_filters/`, enterprise. The sweep's note: "Both expose the
product to an agent outside it, not an assistant inside it."

#### Scenario: The owning app declares, hermiq publishes

@e2e tests/e2e/spec-coverage/the-declared-tool-surface-and-the-prompt-library.spec.ts
- **GIVEN** an app declaring two of its tools as reachable by an outside agent
- **WHEN** the surface is read
- **THEN** exactly those two MUST be offered, and hermiq MUST declare no tool of its
  own

#### Scenario: A write tool is denied unless granted

@e2e exclude covered by OutsideAgentGatewayTest::testAWriteToolIsDeniedUnlessGranted (phpunit)

- **GIVEN** a registration that names no tools explicitly
- **WHEN** it calls a tool that writes
- **THEN** the call MUST be refused

### Requirement: Every outside call MUST be authorised as the calling principal

The system MUST authenticate an outside agent as a principal and MUST have every call
authorised by the owning app for that principal, exactly as a call from a person would
be. A registration MUST NOT carry rights of its own and MUST NOT raise what its
principal may do.

Revoking a person's access MUST therefore revoke their agent's on the next call, with
nothing to update in hermiq.

#### Scenario: An agent cannot exceed its principal

- **GIVEN** a registration granted a read tool, whose principal may not read a given
  case
- **WHEN** it calls that tool on that case
- **THEN** the owning app MUST refuse it
- @e2e exclude covered by OutsideAgentGatewayTest::testAGrantedAgentWithoutTheRightIsRefused (phpunit)

#### Scenario: Revocation reaches the agent without an edit

- **GIVEN** a working agent registration
- **WHEN** its principal's access to a case is revoked
- **THEN** the next call on that case MUST be refused, and no hermiq object MUST have
  been edited
@e2e exclude covered by OutsideAgentGatewayTest::testRevocationReachesTheAgentWithoutAnEdit (the same registration is refused by the owning app on the next call; nothing is saved or deleted) (phpunit)

### Requirement: Both gates MUST open before a tool runs

The system MUST check, per call and in this order: that the registration lists the
tool, and that the owning app authorises the act for the calling principal. Both MUST
pass. Neither MUST be treated as sufficient alone.

#### Scenario: A permitted caller without the grant is refused

@e2e exclude covered by OutsideAgentGatewayTest::testAPermittedCallerWithoutTheGrantIsRefused (phpunit)

- **GIVEN** a principal who may write a case and a registration not granted the write
  tool
- **WHEN** the write is attempted
- **THEN** it MUST be refused by the grant check

#### Scenario: A granted agent without the right is refused

@e2e exclude covered by OutsideAgentGatewayTest::testAGrantedAgentWithoutTheRightIsRefused (phpunit)

- **GIVEN** a registration granted every tool and a principal who may not read the
  case
- **WHEN** a read is attempted
- **THEN** it MUST be refused by the owning app

### Requirement: A registration MAY narrow what a tool response carries

The system MUST let a registration declare an allowlist of fields a tool response may
carry. A field outside the allowlist MUST be absent from the response. The filter MUST
narrow only, and MUST NOT rename, reshape or compute a value.

A filter that transformed values would hold a second copy of the owning app's data
model, and a field renamed in that app would then silently produce a wrong shape here.

#### Scenario: A reading agent does not receive every field

@e2e exclude covered by OutsideAgentGatewayTest::testAReadingAgentDoesNotReceiveEveryField (phpunit)

- **GIVEN** a registration allowing three fields of a case
- **WHEN** it reads a case carrying twelve
- **THEN** the response MUST carry those three and no others

#### Scenario: Nothing is renamed on the way out

@e2e exclude covered by OutsideAgentGatewayTest::testNothingIsRenamedOnTheWayOut (phpunit)

- **WHEN** a filtered response is compared to the owning app's own field names
- **THEN** every field present MUST carry the owning app's name for it

### Requirement: An outside agent's calls MUST be recorded like an internal agent's

The system MUST record every call from an outside agent on the same audit trail it
records internal agent runs on, carrying the registration, the calling principal, the
tool and the outcome. The oversight surface this capability already specifies MUST
show them beside internal invocations.

#### Scenario: One place to read who called what

- **GIVEN** calls from an internal agent and from an outside registration
- **WHEN** the oversight surface is read
- **THEN** both MUST appear, each naming its caller

### Requirement: An empty grant list means no tools, with no override

`ToolGrantResolver::resolve()` MUST return an empty whitelist when `Agent.tools` is
empty, unset, or sanitises to nothing. There MUST be no configuration, environment
variable or flag that restores whole-catalog access.

An unconfigured agent previously received every discovered tool minus the write
verbs. Measured 2026-08-16 that was 81 tools and ~101,000 tokens per turn — over half
a 200K context window — taken by 89% of agents on the instance because nobody had
filled the field in.

Two properties make the override unacceptable rather than merely untidy:

1. **It is invisible.** Nothing in the product shows that the variable is set, so an
   agent's true capability cannot be read from the agent.
2. **It is not scoped.** Setting it to unblock one agent widens every unconfigured
   agent on the instance.

"Unconfigured" MUST NOT mean "may use everything discovered here". That is a grant
nobody made, and it widens by itself as apps are installed.

#### Scenario: Empty grants yield nothing

- **GIVEN** an agent whose `tools` is `[]`, null, or all-whitespace entries
- **WHEN** its grants are resolved against a catalog of any size
- **THEN** the resolved whitelist MUST be empty
- @e2e exclude covered by ToolGrantResolverTest::testEmptyGrantsResolveToNoToolsAtAll (phpunit)

#### Scenario: No environment variable can widen it

- **GIVEN** any environment configuration
- **WHEN** an agent with empty grants is resolved
- **THEN** the result MUST still be empty
- **AND** no code path MUST exist that returns the catalog for an empty grant list
- @e2e exclude covered by ToolGrantResolverTest::testEmptyGrantsResolveToNoToolsAtAll (phpunit)

#### Scenario: An unconfigured agent is tool-less, not broken

- **GIVEN** an agent with no configured tools
- **WHEN** the tool loop resolves its functions
- **THEN** it MUST run text-only without raising
- **AND** `resolvesToNothing()` MUST return false, because `ToolLoop` throws on that and an unconfigured agent is a legitimate conversational agent
- @e2e exclude covered by ToolGrantResolverTest::testAnUnconfiguredAgentIsToollessButNotReportedAsBroken (phpunit)

#### Scenario: Configured grants that resolve to nothing are still an error

- **GIVEN** an agent granting `pipelinq.typo.get`, which no catalog id matches
- **WHEN** its grants are resolved
- **THEN** `resolvesToNothing()` MUST return true, because grants were made and none took effect
- @e2e exclude covered by ToolGrantResolverTest::testResolvesToNothingFlagsConfiguredGrantsThatMatchedNothing (phpunit)

### Requirement: No unreachable code may grant tools

When the whole-catalog path is removed, the helper that applied it MUST be removed
with it rather than left unreachable.

`applyDefaultDeny()` is called from exactly one place. An orphaned method that
returns a set of granted tool ids reads to the next maintainer as a supported path,
and is one call site away from becoming one again.

#### Scenario: The whole-catalog helper does not survive as dead code

- **GIVEN** the legacy branch is removed
- **WHEN** the resolver is inspected
- **THEN** no method MUST remain whose purpose is to return the catalog under default-deny
- **AND** the classification helper `isWriteOrDestructive()` MUST remain, because wildcard expansion and the approval gate still use it
- @e2e exclude covered by ToolGrantResolverTest::testNoWholeCatalogHelperSurvivesAndClassificationStays (phpunit)

### Requirement: Affected agents MUST be reportable

An operator MUST be able to list every agent whose `tools` is empty or unset, so the
change surfaces as a decision to make rather than as agents quietly going silent.

The report MUST NOT modify the agents. Back-filling them with the tools they were
implicitly receiving would preserve the behaviour and defeat the change — each would
carry ~101,000 tokens per turn, now recorded as an explicit grant nobody chose.

#### Scenario: The report names unconfigured agents without changing them

- **GIVEN** an instance where some agents have empty or unset `tools`
- **WHEN** the report is run
- **THEN** it MUST list each such agent by name and id
- **AND** every agent's `tools` value MUST be unchanged afterwards
- @e2e exclude covered by ReportToolessAgentsTest::testARunListsTheAgentsAndWritesNothing (phpunit)

### Requirement: The tool catalogue lists every installed app's tools (REQ-SPCOV-007)

Any installed Nextcloud app SHALL be able to add tools by registering an `IMcpToolProvider`.
The system SHALL read those tools through OpenRegister's tool registry without a hermiq
change, and SHALL let an owner grant them to an agent like any other tool. The MCP tools page
SHALL list every available tool with its name and what it does, grouped by the app that
offers it, and SHALL show an empty state when no app offers a tool.

Rows: `tl-catalog`, `dm-app-tools`. Boards: `hermiq/HmMcpTools`, `hermiq/HmEditAgent`.

#### Scenario: A newly installed app's tools appear
- **GIVEN** an app "decidiq" that registers the tool `decidiq.listMeetings`
- **WHEN** an administrator opens the MCP tools page after installing it
- **THEN** the page lists `decidiq.listMeetings` with its description under "decidiq"
- **AND** the agent form offers it as a tool an owner can grant
@e2e exclude Needs an app to be installed during the test; the catalogue read through OpenRegister's tool registry is covered by AgentsControllerTest.

#### Scenario: No app offers a tool
@e2e tests/e2e/spec-coverage/spec-coverage-built-rows.spec.ts
- **GIVEN** no installed app registers a tool provider
- **WHEN** a person opens the MCP tools page
- **THEN** the page shows an empty state that says no tools are installed

### Requirement: An agent reads and updates register records within its grant (REQ-SPCOV-015)

An agent granted the read tools of an OpenRegister schema SHALL be able to search that schema's
records and read one record, as the acting user and only within what that user may see. An
agent granted the write tools of that schema SHALL also be able to create and update its
records. Without a write grant, an update SHALL be refused and the record SHALL stay as it was.

Rows: `tl-register`, `dm-builtin-table`. Board: `hermiq/HmEditAgent`.

#### Scenario: An agent answers from the records it may read
- **GIVEN** an agent granted the read tools of the schema "permit application", acting for a case handler who may see twelve open applications
- **WHEN** the case handler asks "How many permit applications are still open?"
- **THEN** the agent searches the schema and answers "12", and its tool steps show the search
@e2e exclude Needs a real model to choose the search tool; the grant check on register tools is covered by ToolLoopTest.

#### Scenario: An agent updates a record it may write
- **GIVEN** the same agent with a write grant on "permit application" added by its owner
- **WHEN** the case handler asks it to set application 2026-0412 to "Waiting for documents"
- **THEN** the record shows the status "Waiting for documents", and the audit trail names the agent and the case handler
- @e2e exclude needs a live model choosing the update; covered by ToolLoopTest::testARegisterUpdateNeedsTheSchemasWriteGrant (with the schema's write grant the update is offered and goes through; the audit entry is OpenRegister's save path) (phpunit)

#### Scenario: An update without a write grant is refused
- **GIVEN** an agent with only the read tools of "permit application"
- **WHEN** the model calls the update tool for application 2026-0412
- **THEN** the call is refused as not granted, and the record is unchanged
@e2e exclude A server-side refusal of a model's tool call; covered by ToolLoopTest.

### Requirement: A governed tool call names its agent on OpenRegister's audit row

When a run has an agent, `FacadeToolInvoker` MUST run each governed `invokeTool()` call inside OpenRegister's acting-agent frame (`ActingAgentContext::run`) with that agent's id, so every audit row the call writes carries `resultSummary.agentId`. A run without an agent, or an OpenRegister that does not offer the frame, MUST call the tool exactly as before. The frame MUST close when the call returns or throws.

#### Scenario: an agent's tool call

@e2e exclude covered by FacadeToolInvokerActingAgentTest::testTheCallRunsUnderTheRunsAgent (phpunit)

- **GIVEN** a run of agent `agent-uuid-7`
- **WHEN** it calls a tool through the facade
- **THEN** OpenRegister sees `agent-uuid-7` as the acting agent for that call
- **AND** sees no acting agent once the call returned

#### Scenario: agent-less chat

@e2e exclude covered by FacadeToolInvokerActingAgentTest::testAnAgentLessCallOpensNoFrame (phpunit)

- **GIVEN** a chat without an agent
- **WHEN** it calls a tool
- **THEN** no acting-agent frame is opened

### Requirement: A call to a tool the turn did not offer is refused, not a failed turn

When the model calls a function the turn did not offer it (LLPhant: "tried to call X which doesn't exist"), the turn MUST NOT fail. Hermiq MUST record the call as a `tool` step with outcome `refused`, invoke nothing, tell the model once that the tool is not available, and return the model's next answer. When the model calls an unoffered tool again, the turn MUST answer that it cannot do this here. Any other failure MUST fail the turn as before. The called name comes from the model and MUST be cut to tool-id characters before it reaches a step or a log line.

#### Scenario: an agent without the grant asks for the tool anyway

@e2e exclude covered by UnofferedToolCallTest::testTheTurnRefusesTheCallAndAnswers (phpunit)

- **GIVEN** an agent granted only `shillinq.VatReturn.get`
- **WHEN** the model calls `shillinq.vat_return.submit`
- **THEN** the turn answers, with a refused `tool` step named `shillinq.vat_return.submit`
- **AND** the VAT return is unchanged

#### Scenario: the model insists

@e2e exclude covered by UnofferedToolCallTest::testASecondUnofferedCallIsAnsweredAndOtherFailuresStillFail (phpunit)

- **GIVEN** the model was told the tool is not available
- **WHEN** it calls an unoffered tool again
- **THEN** the turn answers that it cannot do this here

## User Stories

- As a municipal CISO, I want to see exactly which tools an agent invoked, when, and on which data,
  so that I can demonstrate EU AI Act Art. 14 human oversight rather than merely assert it.
- As an operator, I want to grant an agent a whole schema's read access in one entry, so that I do
  not hand-curate dozens of derived tool ids.
- As an operator, I want a wildcard to NEVER silently hand an agent `delete`, so that the safe
  choice is the zero-config one.
- As an agent builder, I want a large tool catalog not to blow my model's context, so that accuracy
  and cost stay sane as the fleet grows.
- As a security reviewer, I want tool annotations treated as untrusted, so that a spoofed
  `readOnlyHint` cannot escalate past OpenRegister RBAC.

## Acceptance Criteria

- [x] `Agent.tools` accepts exact ids, `{app}.{schema}.*`, `{app}.{schema}.{verb}`, and
      `{app}.{schema}.*:write`, resolved against the facade's catalog (`ToolGrantResolver`)
- [x] A schema wildcard resolves to read verbs only; write/destructive derived tools require an
      explicit grant (default-deny)
- [x] Classification prefers a catalog descriptor's declared `scope`/`destructiveHint`/`readOnlyHint`
      hint over the id's own verb suffix, even when they conflict (`hermiq-prefer-tool-hints`)
- [x] An empty `Agent.tools` preserves "all discovered tools allowed" for READ-classified ids
      (derived reads, or a hand-written/curated id carrying a read-classifying hint), stripping every
      id classified write/destructive — including a hint-less, non-3-segment id, which now FAILS
      CLOSED instead of silently passing (`hermiq-prefer-tool-hints`)
- [x] Above `tools.disclosureThreshold` (default 30) only `hermiq.searchTools` enters the context;
      the full resolved set is held off-context for deferred loading (`ToolSearchService`)
- [x] `hermiq.searchTools` never returns a tool outside the agent's resolved set, and is handled
      Hermiq-internally (no facade round-trip)
- [x] An un-granted write/destructive invocation routes through the `human-approval-gate` state
      machine instead of executing (see that spec's delta)
- [x] `GET /api/agents/{agentId}/tool-catalog` returns the grant-annotated catalog; `PUT
      .../tool-grants` persists `Agent.tools` via `ObjectService` (single write-path), owner-only
- [x] `GET /api/agents/{agentId}/tool-invocations` returns tenant-scoped rows (newest first) with a
      retention note and CSV/JSON export, degrading gracefully and never fabricating
- [ ] Frontend grant editor + oversight view live-verified in a browser (source shipped; bundle
      deferred — see Notes)

## Notes

- **ADR-063 consumer.** The derived catalog, its per-tool annotations, and the MCP invocation audit
  entry shape are all produced by OpenRegister (`or-mcp-schema-dialect`,
  `or-mcp-derived-tool-provider`, `or-mcp-tool-attribute`). Hermiq reads them through the unchanged
  `ToolRegistryFacade` ABI and OR's `AuditTrailMapper`. Adding a new app/schema to the fleet must
  expose new tools to a Hermiq agent with **zero Hermiq code change** — only a schema opt-in
  upstream plus a grant edit on the agent.
- **Upstream gap CLOSED (write/destructive classification).** OpenRegister's
  `McpProviderBridge::getFunctions()` now forwards the `destructiveHint`/`scope`/`readOnlyHint`
  annotation keys onto the descriptor additively, whenever a provider (a schema's
  `x-openregister-mcp` dialect, or a `#[McpTool(...)]`-annotated service tool) sets them
  (verified against HEAD 2026-07-13 — `openregister` `10e605cea`). `ToolGrantResolver` now prefers
  those hints; the verb-suffix heuristic on a 3-segment derived id is the fallback for un-annotated
  tools, unchanged. A hint-less id that is ALSO not a 3-segment derived id (a 2-segment
  hand-written/curated/legacy id) now FAILS CLOSED — classified write/destructive — a deliberate
  reversal of the prior "never classified this way" behaviour, which left curated write tools
  unable to ever trip default-deny or the approval gate (`hermiq-prefer-tool-hints`).
- **Known upstream limitation (agent principal).** OR's `createToolInvocationEntry()` records the
  ambient Nextcloud **session user**, not an agent principal — the `IMcpToolProvider` ABI does not
  thread an acting-agent identity into `invokeTool()`. The oversight surface therefore CORRELATES
  invocations to an agent via that agent's owner plus its schedules' owners. A first-class
  agent-identity column upstream would make this exact rather than correlated.
- **Frontend bundle deferred.** `src/api/toolOversight.js`, `src/components/ToolGrantEditor.vue`
  and `src/components/ToolInvocationTable.vue` ship as source and are wired into `AgentDetail.vue`;
  they are syntax-checked but not webpack-built or browser-verified in this change.
- Related: **ADR-063** (MCP as platform abstraction), **ADR-034** (Hermiq is the agent consumer),
  **ADR-035 D4** (`Agent.tools` whitelist), **ADR-004** (governance via OR AuditTrail),
  `human-approval-gate` (the destructive-invocation gate), `nc-native-tools` (the provider the
  meta-tool registers through), `run-audit-log` (the degraded oversight fallback).
