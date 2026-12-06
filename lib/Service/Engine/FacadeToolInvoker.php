<?php

/**
 * Hermiq Facade Tool Invoker.
 *
 * The `$instance` object attached to every LLPhant `FunctionInfo` the ToolLoop
 * builds. LLPhant dispatches tool calls as `$instance->{$functionName}(...$args)`
 * (see `FunctionInfo::callWithArguments()`); this class catches that dispatch via
 * `__call()` and routes it to `ToolRegistryFacade::invokeTool()` — the documented
 * OR public surface — instead of a concrete `ToolInterface` method.
 *
 * Also absorbs OR's `StreamingToolInstanceWrapper`: when a `StreamYieldChannel`
 * is attached, each invocation fans a `tool_call` frame out before the facade
 * call and a `tool_result` frame after it, so SSE consumers see per-tool
 * progress exactly as they did on the OR path. With no channel the invocation
 * is a plain blocking call (load-bearing for `POST /api/chat/send`).
 *
 * run-trace-observability: when a `RunTraceCollector` is attached, each
 * invocation is additionally timed as one `tool` step (name = the registry id
 * the LLM called; outcome `ok`/`error` from the facade's `isError` flag) —
 * never the raw arguments or result, only name/timing/outcome (no secret-leak
 * surface reintroduced into the audit trail).
 *
 * agent-tool-governance-and-disclosure adds two more short-circuits BEFORE the
 * facade dispatch:
 *
 * - `hermiq.searchTools` (progressive disclosure's meta-tool) is
 *   Hermiq-INTERNAL — resolved directly against the run's `ToolSearchService`
 *   (design.md §2: "the invocation never leaves Hermiq" — no facade round-trip).
 * - A write/destructive-classified tool (`ToolGrantResolver::isWriteOrDestructive()`)
 *   NOT part of this run's resolved (grant-filtered, default-denied) set —
 *   `ToolSearchService::isGranted()` — routes through the existing
 *   `human-approval-gate` `Approval` state machine instead of executing: a
 *   pending `Approval` is created (or an already-decided one is consulted) and
 *   `ToolRegistryFacade::invokeTool()` is NOT called until it is `approved`; a
 *   `denied` `Approval` blocks the invocation permanently. This is a
 *   defense-in-depth check at the point of actual invocation — independent of
 *   whether `ToolLoop` already excluded the tool from the model's context.
 *
 * agent-guardrails adds a THIRD, higher-priority short-circuit, checked before
 * the grant/approval-gate one above: the effective `GuardrailPolicy`'s
 * per-tool `toolPolicy` classification (`auto`|`confirm`|`deny`, resolved ONCE
 * per turn by `ToolLoop` into the `$toolPolicy` map this class receives).
 * `deny` refuses the call outright (a `tool` trace step, outcome `denied`) and
 * never reaches the grant/approval-gate check or the facade. `confirm` refuses
 * the FIRST attempt and creates a pending `Approval` (`sourceType: "toolcall"`,
 * design.md Decision 4) — a subsequent, argument-IDENTICAL retry within the
 * approval's validity window is the one and only invocation that proceeds
 * (`consumedAt` then blocks any further replay). A tool absent from the
 * `toolPolicy` map is `auto` — falls through unchanged to the pre-existing
 * grant/approval-gate check, zero behavior change.
 *
 * web-research-tool extends `dispatchToFacade()`'s trace step with an OPTIONAL
 * redacted `target` for exactly `hermiq.webSearch`/`hermiq.webFetch` — "which
 * external host did this agent reach" is itself the compliance-relevant fact for an
 * outbound web call (`run-audit-log` MODIFIED requirement). This reuses the
 * `$extra` parameter `RunTraceCollector::endStep()` already gained for
 * run-replay-and-dry-run's redacted `would-have-called` arguments (design.md's
 * original plan — a dedicated fourth `?string $target` parameter — is superseded by
 * that already-shipped, more general mechanism; no `RunTraceCollector` change is
 * needed). `resolveWebResearchTarget()` reduces a `webFetch` URL to host+path with
 * the query string dropped ENTIRELY (never selectively masked — simpler and safer
 * than `RedactionService::redactQueryString()`'s per-field masking, since a fetch
 * URL's query string is exactly where a secret-shaped value could accidentally end
 * up) and passes a `webSearch` query through as-is (not a URL, so there is no
 * host/path to reduce), capped defensively. Every other tool's step is unaffected.
 *
 * run-replay-and-dry-run adds a FOURTH check, at the single point every
 * governance path above eventually funnels into when it does NOT refuse —
 * `dispatchToFacade()`, the only place `ToolRegistryFacade::invokeTool()` is
 * ever actually called. When `$dryRun` is true and `ToolClassificationService`
 * classifies the tool as side-effecting (fail-safe closed default — see that
 * class), the facade is NEVER invoked: a `tool` trace step with
 * `outcome='would-have-called'` and REDACTED arguments is recorded instead,
 * and a synthetic, clearly-labelled result is returned to the LLM so a
 * multi-step plan can keep reasoning. A read-only-classified tool is still
 * invoked for real (accurate preview data). This is deliberately the ONE
 * narrow exception to this class's "never the raw arguments" trace rule
 * (`run-trace-observability` Risk 4) — see `RedactionService`.
 *
 * hydra-console-agent-leaves adds a FIFTH check, immediately after the guardrail
 * `deny` short-circuit and BEFORE everything else — argument-constraint
 * enforcement for `ToolGrantResolver`'s argument-scoped grants, plus owner
 * attribution for a tool that queues a flow run.
 *
 * - **Constraints.** A grant of the form `{toolId}?arg=value&other=in:a,b,c`
 *   narrows a single multi-target tool (one that selects its target from an
 *   argument) to one specific capability. The grant is parsed at turn assembly by
 *   `ToolGrantResolver::argumentConstraints()` and handed to this class as a
 *   `toolId => alternative constraint sets` map; a call whose arguments satisfy
 *   none of the alternatives is REFUSED with a structured
 *   `grant_constraint_violated` result — never an exception — and never reaches
 *   the facade. The refusal's trace step names the tool, the offending argument
 *   and the constraint it violated, because "which constraint stopped it" is the
 *   compliance-relevant fact. The constraint set is the AUTHORITATIVE statement of
 *   what the agent may ask for: the arguments derive from object text other agents
 *   wrote, so no prompt, tool description or model rationale can widen it.
 * - **Attribution.** A tool that QUEUES A FLOW RUN (`openregister.runFlow`) is
 *   refused outright when this run has no resolvable owning Nextcloud UID
 *   (`owner_unresolved`), and carries the owner into the call when it does. A
 *   flow's terminal step may command an external system, so an unattributed run of
 *   one is an unattributed command; refusing is deliberately chosen over
 *   defaulting to an empty or system owner, because the situations a default would
 *   rescue are exactly the ones where nobody could be held to the command.
 *
 * Both are placed in this same `__call()` chain on purpose. A second invocation
 * path is what the class docblock above warns against, and a guard that can be
 * routed around is not a guard.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-2-thread-the-collector-through-enginetoolloopfacadetoolinvoker
 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-3
 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-4
 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-5-tool-classification-autodeny-enforced-in-facadetoolinvoker
 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-7-confirm-tool-retry-and-consume-flow-in-facadetoolinvoker
 * @spec openspec/changes/archive/2026-07-13-run-replay-and-dry-run/tasks.md#task-2-facadetoolinvoker-dry-run-neutralisation-with-redacted-would-have-called-steps
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-argument-constraints-on-a-grant-are-enforced-at-invocation
 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-a-flow-invoked-as-an-agent-tool-is-attributed-to-an-owning-uid
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Closure;
use DateTimeImmutable;
use OCA\Hermiq\Mcp\BrowserToolDescriptors;
use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\Hermiq\Mcp\CustomToolDescriptors;
use OCA\Hermiq\Service\Approval\DraftRelease;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Mcp\CodeSandboxToolDescriptors;
use OCA\Hermiq\Service\CodeSandbox\CodeRunTrace;
use OCA\Hermiq\Service\CodeSandbox\ToolInstallTrace;
use OCA\Hermiq\Service\Handoff\FlowTurn;
use OCA\Hermiq\Service\Handoff\TurnHandoffs;
use OCA\Hermiq\Service\ComputerUse\ComputerActionRecord;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\Research\ResearchTool;
use OCA\Hermiq\Service\ToolClassificationService;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Audit\ActingAgentContext;
// 🔴 THESE TWO USED TO NEED NO IMPORT. `ToolGrantResolver` and
// `ToolReachResolver` lived in this very namespace until ADR-099 §5 moved the
// capability grammar to OpenRegister, so PHP resolved them for free. A
// relocation that only rewrote the files carrying an explicit `use` would have
// left this class referencing two classes that no longer exist here — and PHP
// would not have said so until the line ran, at which point it is a fatal in
// the middle of a tool call rather than a failure to load.
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;

/**
 * Dispatches LLPhant tool calls onto the OR tool-registry facade.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Complexity is the sum of several
 *   independent governance short-circuits (searchTools, guardrail deny/confirm,
 *   argument-constraint enforcement, owner attribution, approval-gate, dry-run
 *   neutralisation, agent-memory-tools' agentId injection), each a small,
 *   single-purpose, independently-tested method; the total tracks the number of
 *   governance concerns this one dispatch chokepoint threads through, not
 *   incidental complexity.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   Same cause: every collaborator is one
 *   governance concern this single chokepoint must consult before dispatch.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)     Same cause again, and the length is
 *   overwhelmingly the docblocks: each governance short-circuit documents WHY it refuses
 *   where it does, which is the only place that reasoning is recorded. Splitting the class
 *   to satisfy the metric would create the second dispatch path this class exists to prevent.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
 */
class FacadeToolInvoker {

	/**
	 * The `hermiq.searchTools` meta-tool's registry id and LLPhant-safe name
	 * (dots become underscores — `McpProviderBridge::safeFunctionName()`).
	 *
	 * @var array<int, string>
	 */
	private const SEARCH_TOOLS_NAMES = ['hermiq.searchTools', 'hermiq_searchTools'];

	/**
	 * The `hermiq.askPerson` tool's registry id and LLPhant-safe name (oversight-ask-and-hold).
	 *
	 * @var array<int, string>
	 */
	private const ASK_PERSON_NAMES = ['hermiq.askPerson', 'hermiq_askPerson'];

	/**
	 * Message tools an agent's `holdOutput` holds as drafts (oversight-ask-and-hold),
	 * next to any tool whose descriptor declares `sendsMessage`.
	 */
	private const HELD_MESSAGE_TOOLS = ['hermiq.sendMail'];

	/**
	 * The three agent-memory-tools registry ids that need to know which agent is
	 * running. `HermiqToolProvider::invokeTool(toolId, arguments)` has no other way
	 * to learn this: the `IMcpToolProvider` ABI threads no acting-agent identity
	 * into `invokeTool()` itself (documented on that class — the same limitation
	 * `agent-tool-governance-and-disclosure`'s oversight surface already works
	 * around by correlating via ownership instead), yet `Memory`/`UserProfile`
	 * objects are keyed by `agentId`. This class already holds `$agentId` for the
	 * approval gate, so injecting it into `$arguments` here — for exactly these
	 * three ids, mirroring this class's existing `SEARCH_TOOLS_NAMES` special-case
	 * — is the minimal, non-ABI-breaking fix; every other tool's arguments are
	 * untouched.
	 *
	 * @var array<int, string>
	 */
	private const MEMORY_TOOL_IDS = ['hermiq.rememberMemory', 'hermiq.recallMemory', 'hermiq.forgetMemory'];

	/**
	 * The `hermiq.delegateAgent` registry id (sub-agent-delegation), which needs the
	 * SAME "which agent is running" identity `MEMORY_TOOL_IDS` already gets injected
	 * for — `DelegationService::delegate()` treats this run-injected `agentId` as the
	 * ONLY trusted "calling agent" identity (never a value the LLM could supply
	 * itself), exactly mirroring `MEMORY_TOOL_IDS`' rationale above.
	 *
	 * @var string
	 */
	private const DELEGATE_AGENT_TOOL_ID = 'hermiq.delegateAgent';

	/**
	 * `hermiq.delegateAgents` (delegation-runs-in-parallel): the same trusted
	 * calling-agent identity as `DELEGATE_AGENT_TOOL_ID`.
	 *
	 * @var string
	 */
	private const DELEGATE_AGENTS_TOOL_ID = 'hermiq.delegateAgents';

	/**
	 * The six integriq agent tools (approval-verification-contract, hermiq#1045)
	 * that get the running agent's id as `agentId`, overwriting whatever the model
	 * sent: integriq records it on a staged batch and names it as `actingAgent`
	 * when it asks Hermiq for a verdict.
	 *
	 * @var array<int, string>
	 */
	private const INTEGRIQ_AGENT_TOOL_IDS = [
		'integriq.runSynchronization',
		'integriq.replayDeadLetters',
		'integriq.discardDeadLetters',
		'integriq.testSynchronization',
		'integriq.testSource',
		'integriq.listDeadLetters',
	];

	/**
	 * The two web-research-tool ids whose trace step carries an additional redacted
	 * `target` (see class docblock and `resolveWebResearchTarget()`).
	 *
	 * @var array<int, string>
	 */
	private const WEB_RESEARCH_TOOL_IDS = ['hermiq.webSearch', 'hermiq.webFetch'];

	/**
	 * The NC-native write tools that need the run's agent identity injected, for
	 * the SAME reason `MEMORY_TOOL_IDS` does: the ADR-088 mark records WHICH agent
	 * authored the artefact, and that identity must come from the run — never from
	 * a value the LLM could supply for itself.
	 *
	 * The note tools are deliberately ABSENT. A note is marked with a system tag,
	 * and a tag is a shared label that cannot carry per-agent data — so there is
	 * nothing for an injected agent id to do there, and injecting it anyway would
	 * imply an attribution the artefact does not actually carry. For notes the
	 * agent attribution lives only in the trace step, beside the file id.
	 *
	 * @var array<int, string>
	 */
	private const ARTEFACT_WRITE_TOOL_IDS = [
		'hermiq.createCalendarEvent',
		'hermiq.upsertContact',
		'hermiq.createTask',
		'hermiq.completeTask',
		// Tools-post-a-talk-message: the message is posted as THIS agent's bot,
		// and only where that bot is a member, so the agent must come from the run.
		'hermiq.sendTalkMessage',
	];

	/**
	 * The maximum characters of a `webSearch` query recorded as its trace target —
	 * a defensive bound against trace bloat, not a spec requirement (a search query
	 * is not itself a URL, so there is no host+path to reduce it to).
	 *
	 * @var int
	 */
	private const MAX_SEARCH_QUERY_TARGET_LENGTH = 200;

	/**
	 * Registry ids of tools that QUEUE A FLOW RUN and therefore require a
	 * resolvable owning Nextcloud UID before they may be dispatched
	 * (hydra-console-agent-leaves).
	 *
	 * The list is deliberately explicit rather than derived from a hint: a hint is
	 * an untrusted UX signal (`ToolGrantResolver` class docblock), and "does this
	 * call end up commanding something on somebody's behalf" is not a question a
	 * provider's own annotation may answer for us.
	 *
	 * @var array<int, string>
	 */
	private const FLOW_QUEUEING_TOOL_IDS = ['openregister.runFlow'];

	/**
	 * The argument the owning UID is carried in for a flow-queueing tool.
	 *
	 * OpenRegister's `FlowRunService::queue()` already accepts an optional `$user`
	 * it records as the run's `triggeredBy`; `FlowMcpToolProvider::runFlow()` simply
	 * does not pass one (ConductionNL/openregister#2158). Injecting the resolved
	 * owner under this key means the attribution lands the moment that upstream gap
	 * closes, with no Hermiq change — and until then the REFUSAL half of this rule
	 * is what actually holds the line, which is why refusing (not defaulting) is the
	 * specified behaviour.
	 *
	 * @var string
	 */
	private const FLOW_OWNER_ARGUMENT = 'triggeredBy';

	/**
	 * The argument a custom tool receives this run's agent and conversation in
	 * (CustomToolInvoker::TURN_ARGUMENT), so a tool that waits for its workflow's
	 * result can open the handoff the result comes back to (flows-hand-off-and-wait D4).
	 */
	private const CUSTOM_TOOL_TURN_ARGUMENT = 'hermiqTurn';

	/**
	 * The stop rule of this turn (agents-switch-off-and-stop).
	 *
	 * @var TurnGuard
	 */
	private readonly TurnGuard $turnGuard;

	/**
	 * Constructor.
	 *
	 * @param ToolRegistryFacade $facade The OR public tool read/invoke surface.
	 * @param StreamYieldChannel|null $channel Optional streaming channel for
	 *                                         tool_call/tool_result frames.
	 * @param RunTraceCollector|null $trace Optional run-trace collector; when
	 *                                      supplied, each invocation is timed
	 *                                      as a `tool` step
	 *                                      (run-trace-observability).
	 * @param ToolSearchService|null $toolSearchService Per-run resolved-set + `searchTools`
	 *                                                  ranking
	 *                                                  (agent-tool-governance-and-disclosure);
	 *                                                  null disables both the meta-tool
	 *                                                  short-circuit and the
	 *                                                  approval-gate's grant-membership
	 *                                                  check (agent-less chat).
	 * @param ApprovalService|null $approvalService Human-approval gate; null disables the
	 *                                              destructive-invocation short-circuit
	 *                                              (existing callers, unchanged
	 *                                              behaviour).
	 * @param string|null $agentId The acting agent's UUID; null disables
	 *                             the approval gate (no reviewer/owner
	 *                             to route to).
	 * @param array<string,string> $mcpIdByName Map of LLPhant-safe function name to the
	 *                                          dotted `mcpId` — resolves the id the
	 *                                          approval gate classifies/checks (LLPhant
	 *                                          calls back with the safe name, which may
	 *                                          have dots replaced by underscores).
	 * @param array<string,string> $toolPolicy The effective GuardrailPolicy's
	 *                                         `toolId => classification` map
	 *                                         (agent-guardrails), resolved
	 *                                         ONCE per turn by
	 *                                         `ToolLoop::resolveToolPolicy()`.
	 *                                         A tool absent from this map is
	 *                                         `auto` (zero behavior change);
	 *                                         an empty map (no
	 *                                         `GuardrailPolicyService`, or no
	 *                                         policy configured) disables
	 *                                         this short-circuit entirely.
	 * @param bool $dryRun Whether this turn is a
	 *                     dry-run preview
	 *                     (run-replay-and-dry-run):
	 *                     when true, a
	 *                     side-effecting tool is
	 *                     neutralised at
	 *                     `dispatchToFacade()`
	 *                     instead of actually
	 *                     invoked. False (every
	 *                     pre-existing caller)
	 *                     is byte-for-byte
	 *                     unchanged behavior.
	 * @param ToolClassificationService|null $classifier Resolves whether a tool is
	 *                                                   side-effecting or
	 *                                                   read-only
	 *                                                   (run-replay-and-dry-run);
	 *                                                   only consulted when
	 *                                                   `$dryRun` is true.
	 *                                                   Defaults to a fresh
	 *                                                   instance (stateless, no
	 *                                                   dependencies) so callers
	 *                                                   never need to construct
	 *                                                   one just to leave dry-run
	 *                                                   off.
	 * @param array<string,array<string,mixed>> $descriptorsByName Map of LLPhant-safe function
	 *                                                             name to its full catalog
	 *                                                             descriptor
	 *                                                             (run-replay-and-dry-run), so
	 *                                                             the classifier can consult a
	 *                                                             tool's declared `scope`/
	 *                                                             `destructiveHint`/`readOnlyHint`
	 *                                                             when available. Empty for
	 *                                                             existing callers — the
	 *                                                             classifier then falls back
	 *                                                             to id-only classification.
	 * @param RedactionService|null $redactionService Masks secrets/PII in a
	 *                                                `would-have-called`
	 *                                                step's arguments
	 *                                                before they reach the
	 *                                                trace
	 *                                                (run-replay-and-dry-run,
	 *                                                the ONE exception to
	 *                                                this class's "never
	 *                                                raw arguments" rule).
	 *                                                Null falls back to a
	 *                                                fully-opaque
	 *                                                placeholder rather
	 *                                                than ever risking an
	 *                                                unredacted value
	 *                                                (fail-safe).
	 * @param array<string,array<int,array>> $argumentConstraints Per-tool ALTERNATIVE argument-constraint
	 *                                                            sets from an argument-scoped grant
	 *                                                            (`ToolGrantResolver::argumentConstraints()`,
	 *                                                            hydra-console-agent-leaves). Each inner
	 *                                                            entry is an `argument => {mode, values}`
	 *                                                            map. A tool absent from this map is
	 *                                                            unconstrained; an empty map (every
	 *                                                            pre-existing caller) disables the check
	 *                                                            entirely — zero behaviour change.
	 * @param string|null $ownerUid The owning Nextcloud UID this run acts as
	 *                              (hydra-console-agent-leaves). Required
	 *                              before a flow-queueing tool may be
	 *                              dispatched; null or empty REFUSES that
	 *                              tool rather than defaulting the owner.
	 *                              Every other tool is unaffected, so
	 *                              existing callers that omit it are
	 *                              unchanged.
	 * @param array<string,array<int,array>> $waivedConstraintSets The subset of those alternative sets
	 *                                                             belonging to grant entries that carried
	 *                                                             a `#noapproval` fragment
	 *                                                             (`ToolGrantResolver::waivedConstraintSets()`,
	 *                                                             agent-capability-reach). Shaped
	 *                                                             identically so the same pure checker
	 *                                                             decides conformance. Empty (every
	 *                                                             pre-existing caller) waives nothing.
	 * @param int|null     $maxToolCalls Tool calls this turn may make (agents-switch-off-and-stop);
	 *                                   null, every pre-existing caller, is no cap.
	 * @param Closure|null $agentStillOn Fresh read of the agent's switch before each call;
	 *                                   null is always on.
	 * @param array<int,string> $askFirst Registry ids the person who started the run asks to
	 *                                    approve first (personal-preferences, ask before sending);
	 *                                    empty, every pre-existing caller, asks nothing extra.
	 * @param bool $holdOutput Whether the agent's owner holds its outbound messages as drafts
	 *                         for review (oversight-ask-and-hold); false sends as before.
	 * @param TurnHandoffs|null $handoffs Opens the handoff of work a tool started and did not wait
	 *                                    for (flows-hand-off-and-wait); null opens none.
	 * @param string            $conversationId The conversation of this turn; '' opens no handoff.
	 * @param string $runId The run a computer action's approval is scoped to (tools-browser-and-computer-use);
	 *                      empty, every pre-existing caller, offers no run-scoped pre-authorisation.
	 * @param string|null  $projectKey The session's project (memory-project-scopes), injected
	 *                                 into the memory tools; null, every pre-existing caller,
	 *                                 is a session without a project (shared memory only).
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI + per-run governance
	 *   context; every parameter is independently optional/nullable for backward
	 *   compatibility with existing (pre-governance) call sites.
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)    Dry-run preview (run-replay-and-dry-run)
	 *   is a cross-cutting mode threaded through the engine as a flag by design.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-4
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-5-tool-classification-autodeny-enforced-in-facadetoolinvoker
	 * @spec openspec/changes/archive/2026-07-13-run-replay-and-dry-run/tasks.md#task-2-facadetoolinvoker-dry-run-neutralisation-with-redacted-would-have-called-steps
	 */
	public function __construct(
		private readonly ToolRegistryFacade $facade,
		private readonly ?StreamYieldChannel $channel = null,
		private readonly ?RunTraceCollector $trace = null,
		private readonly ?ToolSearchService $toolSearchService = null,
		private readonly ?ApprovalService $approvalService = null,
		private readonly ?string $agentId = null,
		private readonly array $mcpIdByName = [],
		private readonly array $toolPolicy = [],
		private readonly bool $dryRun = false,
		private readonly ?ToolClassificationService $classifier = new ToolClassificationService(),
		private readonly array $descriptorsByName = [],
		private readonly ?RedactionService $redactionService = null,
		private readonly array $argumentConstraints = [],
		private readonly ?string $ownerUid = null,
		private readonly array $waivedConstraintSets = [],
		?int $maxToolCalls = null,
		?Closure $agentStillOn = null,
		private readonly array $askFirst = [],
		private readonly bool $holdOutput = false,
		private readonly ?TurnHandoffs $handoffs = null,
		private readonly string $conversationId = '',
		private readonly string $runId = '',
		private readonly ?string $projectKey = null,
	) {
		$this->turnGuard = new TurnGuard(maxToolCalls: $maxToolCalls, agentStillOn: $agentStillOn);
	}//end __construct()

	/**
	 * Whether this turn was stopped: its agent was switched off, or it used every
	 * tool call its owner allows (agents-switch-off-and-stop).
	 *
	 * @return bool True once a tool call was refused for either reason.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-a-run-in-progress-stops-when-its-agent-is-switched-off-req-agoff-003
	 */
	public function isStopped(): bool {
		return $this->turnGuard->isStopped();
	}//end isStopped()

	/**
	 * How this run refuses a tool call: traced, shown on the stream, and returned to the model.
	 *
	 * @return ToolRefusals The refusals over this run's trace and stream.
	 */
	private function refusals(): ToolRefusals {
		return new ToolRefusals(trace: $this->trace, channel: $this->channel);
	}//end refusals()

	/**
	 * Catch LLPhant's `$instance->{$functionName}(...$args)` dispatch and route
	 * it through `ToolRegistryFacade::invokeTool()` — unless it is the
	 * `hermiq.searchTools` meta-tool (handled internally) or an un-granted
	 * destructive tool (routed through the human-approval gate instead).
	 *
	 * PHP collects named arguments into `$arguments` with string keys — exactly
	 * the decoded-arguments object shape `invokeTool()` expects. The facade's
	 * `{result, isError}` envelope is JSON-encoded for the LLM's tool-result
	 * message (LLPhant expects a string return it can feed back as a tool turn).
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded tool result for the follow-up LLM turn.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-4
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-5-tool-classification-autodeny-enforced-in-facadetoolinvoker
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-7-confirm-tool-retry-and-consume-flow-in-facadetoolinvoker
	 */
	public function __call(string $name, array $arguments): string {
		// Agents-switch-off-and-stop: before anything else, the turn may be over.
		$stopReason = $this->turnGuard->admit();
		if ($stopReason !== null) {
			$this->trace?->recordStop(reason: $stopReason);
			return $this->turnGuard->refusal(reason: $stopReason);
		}

		return $this->route(name: $name, arguments: $arguments);
	}//end __call()

	/**
	 * Route one admitted tool call through the governance gates to the facade.
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded tool result for the follow-up LLM turn.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-5-tool-classification-autodeny-enforced-in-facadetoolinvoker
	 */
	private function route(string $name, array $arguments): string {
		if ($this->isSearchToolsCall(name: $name) === true) {
			return $this->handleSearchTools(arguments: $arguments);
		}

		if (in_array($name, self::ASK_PERSON_NAMES, true) === true) {
			return (new AskPersonCall(turnGuard: $this->turnGuard, trace: $this->trace, channel: $this->channel))->answer(arguments: $arguments);
		}

		// Agent-guardrails: the GuardrailPolicy's per-tool classification is
		// checked BEFORE the pre-existing grant/approval-gate check below — a
		// `deny`/`confirm` classification takes precedence over whatever the
		// tool's write/destructive grant status would otherwise allow.
		if ($this->classifyTool(name: $name) === 'deny') {
			return $this->handleDeniedByPolicy(name: $name, arguments: $arguments);
		}

		return $this->routeUndenied(name: $name, arguments: $arguments);
	}//end route()

	/**
	 * Whether this call sends a message that the agent's `holdOutput` holds:
	 * `hermiq.sendMail`, or a tool whose descriptor declares `sendsMessage`.
	 *
	 * @param string $name The tool function name the LLM called.
	 *
	 * @return bool True when the call is held.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private function holdsMessage(string $name): bool {
		if ($this->holdOutput === false) {
			return false;
		}

		if (in_array($this->resolveToolId(name: $name), self::HELD_MESSAGE_TOOLS, true) === true) {
			return true;
		}

		return (($this->descriptorFor(name: $name)['sendsMessage'] ?? false) === true);
	}//end holdsMessage()

	/**
	 * Hold a message tool call as a draft Approval; it runs on release.
	 *
	 * Without an approval service or agent it is refused, never sent: holding
	 * is the owner's instruction, so it fails closed.
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded outcome for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private function holdMessageDraft(string $name, array $arguments): string {
		$call = new ToolCall(toolId: $this->resolveToolId(name: $name), arguments: $arguments);
		if ($this->approvalService === null || $this->agentId === null) {
			return $this->refusals()->unavailable(call: $call);
		}

		$approval = $this->approvalService->ensurePendingToolDraft(
			agentId: $this->agentId,
			toolId: $call->toolId,
			arguments: $arguments,
			editable: $this->editableArguments(name: $name)
		);

		return $this->refusals()->confirm(call: $call, confirm: self::heldDraft(approvalId: (string)$approval->getUuid()));
	}//end holdMessageDraft()

	/**
	 * The arguments of a message tool a reviewer may edit, from its descriptor.
	 *
	 * @param string $name The tool function name the LLM called.
	 *
	 * @return list<string> The editable argument names.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private function editableArguments(string $name): array {
		$editable = $this->descriptorFor(name: $name)['editable'] ?? DraftRelease::DEFAULT_EDITABLE;
		if (is_array($editable) === false) {
			$editable = DraftRelease::DEFAULT_EDITABLE;
		}

		return array_values(array_filter($editable, 'is_string'));
	}//end editableArguments()

	/**
	 * The `held` outcome the model reads after its message was held as a draft.
	 *
	 * @param string $approvalId The draft Approval.
	 *
	 * @return ConfirmRefusal The outcome.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private static function heldDraft(string $approvalId): ConfirmRefusal {
		$held = new ConfirmRefusal(
			status: 'held',
			message: 'Draft held for review. A reviewer reads it before it is sent; do not send it again.'
		);
		$held->approvalId = $approvalId;
		$held->outcome = 'held';

		return $held;
	}//end heldDraft()

	/**
	 * Whether a call is the tool-search tool and tool search is available.
	 *
	 * @param string $name The tool function name the LLM called.
	 *
	 * @return bool True for a tool-search call.
	 */
	private function isSearchToolsCall(string $name): bool {
		return $this->toolSearchService !== null && in_array($name, self::SEARCH_TOOLS_NAMES, true) === true;

	}//end isSearchToolsCall()

	/**
	 * Route a call the organisation does not deny through the grant gates: its
	 * argument constraints, then the flow owner.
	 *
	 * Hydra-console-agent-leaves: an argument-scoped grant's constraints are
	 * checked here — after guardrail `deny` (so a denied tool is still denied
	 * for the usual reason) and before every remaining gate, so a
	 * permitted-but-misparameterised call is refused with its OWN error and
	 * never creates a pointless pending approval for a command it may not make.
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded tool result for the follow-up LLM turn.
	 */
	private function routeUndenied(string $name, array $arguments): string {
		$violation = $this->constraintViolationFor(name: $name, arguments: $arguments);
		if ($violation !== null) {
			return $this->handleConstraintViolation(
				call: new ToolCall(toolId: $this->resolveToolId(name: $name), arguments: $arguments),
				violation: $violation
			);
		}

		if ($this->refusesForUnresolvedOwner(name: $name) === true) {
			return $this->handleOwnerUnresolved(name: $name, arguments: $arguments);
		}

		return $this->routeGranted(name: $name, arguments: $arguments);

	}//end routeUndenied()

	/**
	 * Route a granted call through the human gates — `confirm` unless waived, then the
	 * approval gate, then the person's own ask-before-sending — to the facade.
	 *
	 * Agent-capability-reach: an owner may waive the human confirmation for
	 * ONE grant entry with a `#noapproval` fragment. It is consulted HERE
	 * and nowhere earlier — after `deny` (a waiver never overrides an
	 * organisation's hard refusal), after the constraint check (so the
	 * invocation has already been shown to fall inside the exact grant that
	 * carries the waiver), and after the owner check. Everything a waiver
	 * could weaken has already been decided by the time it is read.
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded tool result for the follow-up LLM turn.
	 */
	private function routeGranted(string $name, array $arguments): string {
		if ($this->classifyTool(name: $name) === 'confirm' && $this->waivable(name: $name, arguments: $arguments) === false) {
			return $this->handleConfirmClassifiedInvocation(name: $name, arguments: $arguments);
		}

		if ($this->requiresApprovalGate(name: $name) === true) {
			return $this->handleGatedInvocation(name: $name, arguments: $arguments);
		}

		// The person who started the run asked to approve anything sent on their
		// behalf. Read after every other gate: it only adds a question, and an
		// owner's waiver never answers it for them (personal-preferences).
		if (in_array($this->resolveToolId(name: $name), $this->askFirst, true) === true) {
			return $this->handleConfirmClassifiedInvocation(name: $name, arguments: $arguments);
		}

		return $this->dispatchToFacade(name: $name, call: new FacadeCall(arguments: $arguments));

	}//end routeGranted()

	/**
	 * Whether an owner's `#noapproval` waiver answers this confirmation. A computer
	 * action is never waived: every one meets a person (tools-browser-and-computer-use D5).
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	private function waivable(string $name, array $arguments): bool {
		if (in_array($this->resolveToolId(name: $name), ComputerToolDescriptors::ACTION_IDS, true) === true) {
			return false;
		}

		return $this->isWaived(name: $name, arguments: $arguments);
	}//end waivable()

	/**
	 * The argument constraint this call violates, if any (hydra-console-agent-leaves).
	 *
	 * Returns null — "nothing to enforce" — for every tool no argument-scoped grant
	 * mentions, which is every tool for every pre-existing caller.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array{argument:string, mode:string, values:array<int,string>}|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ToolGrantResolver::violationFor()` is a PURE
	 *   function over the grant grammar, exactly like the `isWriteOrDestructive()` this class
	 *   already calls statically. Injecting the resolver would add a collaborator that carries
	 *   no state and would let a caller substitute a more permissive grammar into a security
	 *   check — the opposite of what the seam is for.
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-argument-constraints-on-a-grant-are-enforced-at-invocation
	 */
	private function constraintViolationFor(string $name, array $arguments): ?array {
		if ($this->argumentConstraints === []) {
			return null;
		}

		$toolId = $this->resolveToolId(name: $name);
		$sets = ($this->argumentConstraints[$toolId] ?? []);
		if ($sets === []) {
			return null;
		}

		return ToolGrantResolver::violationFor(constraintSets: $sets, arguments: $arguments);
	}//end constraintViolationFor()

	/**
	 * Refuse a call whose arguments fall outside this agent's argument-scoped
	 * grant: the facade is never invoked, a structured `grant_constraint_violated`
	 * result goes back to the model, and a `tool` trace step with outcome
	 * `refused` records the tool, the offending argument and the constraint it
	 * violated.
	 *
	 * The permitted VALUES are recorded alongside the violation on purpose: an
	 * audit line saying only "an argument was wrong" cannot answer whether the
	 * boundary held, which is the whole question a reader of the trail is asking.
	 * They are the grant's own configured vocabulary, never user data, so there is
	 * nothing here to redact.
	 *
	 * @param ToolCall $call The refused call.
	 * @param array{argument:string, mode:string, values:array<int,string>} $violation The violated constraint.
	 *
	 * @return string JSON-encoded refusal for the follow-up LLM turn.
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#scenario-a-pinned-argument-that-differs-is-refused-before-dispatch
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#scenario-text-the-model-read-cannot-widen-the-constraint
	 */
	private function handleConstraintViolation(ToolCall $call, array $violation): string {
		$argument = $violation['argument'];

		$refusal = new ToolRefusal(
			call: $call,
			envelope: [
				'ok' => false,
				'isError' => true,
				'error' => 'grant_constraint_violated',
				'toolId' => $call->toolId,
				'argument' => $argument,
				'message' => "Argument '" . $argument . "' is not permitted by this agent's grant.",
			]
		);
		$refusal->traceExtra = [
			'error' => 'grant_constraint_violated',
			'argument' => $argument,
			'constraint' => ['mode' => $violation['mode'], 'permitted' => $violation['values']],
		];

		return $this->refusals()->refuse(refusal: $refusal);
	}//end handleConstraintViolation()

	/**
	 * Whether this call queues a flow run but has no resolvable owning UID, and
	 * must therefore be refused (hydra-console-agent-leaves).
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#scenario-an-unresolvable-owner-refuses-the-invocation
	 */
	private function refusesForUnresolvedOwner(string $name): bool {
		if ($this->queuesFlowRun(name: $name) === false) {
			return false;
		}

		return (trim((string)$this->ownerUid) === '');
	}//end refusesForUnresolvedOwner()

	/**
	 * Whether `$name` resolves to a tool that queues a flow run.
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return bool
	 */
	private function queuesFlowRun(string $name): bool {
		return in_array($this->resolveToolId(name: $name), self::FLOW_QUEUEING_TOOL_IDS, true);
	}//end queuesFlowRun()

	/**
	 * Refuse a flow-queueing invocation that could not be attributed: nothing is
	 * queued and the condition is recorded, never defaulted to an empty or system
	 * owner.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded refusal for the follow-up LLM turn.
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-a-flow-invoked-as-an-agent-tool-is-attributed-to-an-owning-uid
	 */
	private function handleOwnerUnresolved(string $name, array $arguments): string {
		$toolId = $this->resolveToolId(name: $name);

		$refusal = new ToolRefusal(
			call: new ToolCall(toolId: $toolId, arguments: $arguments),
			envelope: [
				'ok' => false,
				'isError' => true,
				'error' => 'owner_unresolved',
				'toolId' => $toolId,
				'message' => 'This run has no identified owner, so it cannot queue a flow run on anyone\'s behalf.',
			]
		);
		$refusal->traceExtra = ['error' => 'owner_unresolved'];

		return $this->refusals()->refuse(refusal: $refusal);
	}//end handleOwnerUnresolved()

	/**
	 * Carry this run's owning UID into a flow-queueing call, so the queued run is
	 * attributable to a person (hydra-console-agent-leaves).
	 *
	 * Mirrors `withAgentId()`: the value is server-side run state, never something
	 * the LLM may supply, so any caller-supplied key of the same name is
	 * OVERWRITTEN rather than trusted. `refusesForUnresolvedOwner()` has already
	 * refused the call when no owner exists, so reaching here with an empty owner
	 * is impossible; the guard is kept anyway because a silently empty owner is the
	 * exact failure this requirement exists to prevent.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> Arguments, with the owner set when applicable, and for a
	 *                              custom tool also the run's agent and conversation.
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#scenario-an-agent-queued-flow-run-names-the-acting-owner
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-webhook-workflow-returns-its-result-to-a-one-time-address-req-handoff-004
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors is used through its static API (a pure
	 * helper or named constructor) with no state to inject.
	 */
	private function withFlowOwner(string $name, array $arguments): array {
		// A custom tool may run a flow, so it carries the owner too; its invoker
		// refuses a flow target without one (tools-custom-tools-without-code D4).
		$custom = (CustomToolDescriptors::slugOf(toolId: $this->resolveToolId(name: $name)) !== null);
		if ($this->queuesFlowRun(name: $name) === false && $custom === false) {
			return $arguments;
		}

		$owner = trim((string)$this->ownerUid);
		// Never let a model-supplied owner or turn stand in for the run's own.
		unset($arguments[self::FLOW_OWNER_ARGUMENT], $arguments[self::CUSTOM_TOOL_TURN_ARGUMENT]);
		if ($owner === '') {
			return $arguments;
		}

		$arguments[self::FLOW_OWNER_ARGUMENT] = $owner;
		if ($custom === true) {
			$arguments[self::CUSTOM_TOOL_TURN_ARGUMENT] = ['agentId' => (string)$this->agentId, 'conversationId' => $this->conversationId];
		}

		return $arguments;
	}//end withFlowOwner()

	/**
	 * Classify `$name` per the effective GuardrailPolicy's resolved
	 * `toolId => classification` map. When absent, `confirm` for a granted
	 * external write and `auto` for everything else (agent-guardrails,
	 * external-write-approval-default).
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return string One of `auto`, `confirm`, `deny`.
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-tool-risk-classification-enforced-before-invocation
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	private function classifyTool(string $name): string {
		$toolId = $this->resolveToolId(name: $name);
		$classification = ($this->toolPolicy[$toolId] ?? $this->defaultClassification(name: $name, toolId: $toolId));

		// Tools-browser-and-computer-use D5: a computer action is `confirm` whatever
		// the policy says. A policy may still refuse it outright, never lower it.
		if (in_array($toolId, ComputerToolDescriptors::ACTION_IDS, true) === true && $classification !== 'deny') {
			return 'confirm';
		}

		return $classification;
	}//end classifyTool()

	/**
	 * The classification of a tool the organisation's policy says nothing about.
	 *
	 * A GRANTED tool that writes AND reaches outside this Nextcloud defaults to
	 * `confirm`: what it does cannot be called back, and a third party sees it.
	 * The owner may still waive that confirmation for one grant entry with
	 * `#noapproval` (routeGranted() reads the waiver after this), and an
	 * organisation's explicit classification, read before this, always wins.
	 *
	 * Only a granted tool is classified here. An un-granted one keeps meeting the
	 * approval gate exactly as before, and a turn without an approval service,
	 * agent or resolved tool set (dry-run previews, tests, outside callers) has
	 * nobody to confirm with, so it keeps `auto` rather than refusing every write.
	 *
	 * Write and reach are OpenRegister's own classifiers, the ones default-deny and
	 * the approval gate read, so the three can never disagree about one tool.
	 *
	 * @param string $name   The LLPhant-side function name.
	 * @param string $toolId The dotted registry id.
	 *
	 * @return string `confirm` for a granted external write, else `auto`.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ToolGrantResolver and ToolReachResolver are
	 *   OpenRegister's stateless classifiers, called the same way by requiresApprovalGate().
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-granted-external-write-asks-for-confirmation-by-default-req-apext-001
	 */
	private function defaultClassification(string $name, string $toolId): string {
		if ($this->approvalService === null || $this->agentId === null || $this->toolSearchService === null) {
			return 'auto';
		}

		if ($this->toolSearchService->isGranted(id: $toolId) === false) {
			return 'auto';
		}

		$descriptor = ($this->descriptorFor(name: $name) ?? $this->toolSearchService->descriptor(id: $toolId));
		if (ToolGrantResolver::isWriteOrDestructive(id: $toolId, descriptor: $descriptor) === false) {
			return 'auto';
		}

		if (ToolReachResolver::resolve(toolId: $toolId, descriptor: $descriptor) !== ToolReachResolver::REACH_EXTERNAL) {
			return 'auto';
		}

		return 'confirm';
	}//end defaultClassification()

	/**
	 * A `deny`-classified tool: never invoked, a refusal tool-result is
	 * returned to the LLM, and a `tool` trace step with outcome `denied` is
	 * recorded (spec: "record every ... tool denial ... as a trace step").
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded refusal for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-per-tool-risk-classification-enforced-before-invocation
	 */
	private function handleDeniedByPolicy(string $name, array $arguments): string {
		$toolId = $this->resolveToolId(name: $name);

		$refusal = new ToolRefusal(
			call: new ToolCall(toolId: $toolId, arguments: $arguments),
			envelope: [
				'isError' => true,
				'error' => 'tool_denied_by_policy',
				'toolId' => $toolId,
				'message' => 'This action is denied by the organisation\'s guardrail policy and cannot be run.',
			]
		);
		$refusal->outcome = 'denied';
		$refusal->traceName = $name;

		return $this->refusals()->refuse(refusal: $refusal);
	}//end handleDeniedByPolicy()

	/**
	 * A `confirm`-classified tool call: refused-then-retried, never
	 * paused-and-resumed (design.md Decision 4).
	 *
	 * 1. An APPROVED, UNCONSUMED `toolcall` Approval matching this exact
	 *    agent/tool/arguments combination, within the validity window, is
	 *    consumed (single-use) and the underlying tool IS invoked — this one
	 *    time.
	 * 2. A PENDING `toolcall` Approval for the same combination already
	 *    exists: no duplicate is created; the call is refused again
	 *    ("still awaiting approval").
	 * 3. Otherwise (first attempt, or a prior approval already consumed/
	 *    expired/denied): a new pending `toolcall` Approval is created and
	 *    the reviewer notified; the call is refused ("awaiting approval").
	 *
	 * No agent context (`agentId`/`approvalService` unavailable — agent-less
	 * chat, or a caller that omitted them) fails SAFE: the call is refused
	 * exactly like a `deny` classification, never silently allowed through,
	 * since there is no owner/reviewer to route an approval to.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded outcome for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-a-confirm-classified-tool-call-reuses-the-existing-human-approval-gate
	 */
	private function handleConfirmClassifiedInvocation(string $name, array $arguments): string {
		$call = new ToolCall(toolId: $this->resolveToolId(name: $name), arguments: $arguments);

		if ($this->approvalService === null || $this->agentId === null) {
			return $this->refusals()->unavailable(call: $call);
		}

		$correlationId = $this->toolCallCorrelationId(agentId: $this->agentId, toolId: $call->toolId, arguments: $arguments);

		$authorised = $this->authorisedCall(approvals: $this->approvalService, toolId: $call->toolId, arguments: $arguments, correlationId: $correlationId);
		if ($authorised !== null) {
			return $this->dispatchToFacade(name: $name, call: $authorised);
		}

		$pending = $this->approvalService->findPendingApprovalForToolCall(correlationId: $correlationId);
		if ($pending !== null) {
			return $this->refusals()->confirm(
				call: $call,
				confirm: $this->refusals()->awaiting(message: 'This action is still awaiting human approval.', approval: $pending)
			);
		}

		$approval = $this->approvalService->ensurePendingApprovalForToolCall(
			agentId: $this->agentId,
			toolId: $call->toolId,
			arguments: $arguments,
			correlationId: $correlationId,
			runId: $this->runIdFor(toolId: $call->toolId)
		);

		return $this->refusals()->confirm(
			call: $call,
			confirm: $this->refusals()->awaiting(message: 'This action requires human approval before it can run.', approval: $approval)
		);

	}//end handleConfirmClassifiedInvocation()

	/**
	 * The call to dispatch when a person already authorised it: under the run's
	 * computer pre-authorisation, or under an approved, unconsumed approval of
	 * this exact call (which is consumed here). Null when nothing authorises it.
	 *
	 * @param ApprovalService      $approvals     The approval store.
	 * @param string               $toolId        The dotted tool id.
	 * @param array<string, mixed> $arguments     The call's arguments.
	 * @param string               $correlationId The call's approval correlation id.
	 *
	 * @return FacadeCall|null
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	private function authorisedCall(ApprovalService $approvals, string $toolId, array $arguments, string $correlationId): ?FacadeCall {
		$preauthorised = $this->computerRunPreAuthorisation(toolId: $toolId, arguments: $arguments);
		if ($preauthorised !== null) {
			return new FacadeCall(
				arguments: $arguments,
				outcomeOverride: 'invoked_under_preauthorisation',
				approvalId: $preauthorised['uuid']
			);
		}

		$approvedUnconsumed = $approvals->findApprovedUnconsumedToolCallApproval(correlationId: $correlationId);
		if ($approvedUnconsumed === null) {
			return null;
		}

		$approvals->markToolCallApprovalConsumed(approval: $approvedUnconsumed);
		return new FacadeCall(
			arguments: $arguments,
			outcomeOverride: 'invoked_after_approval',
			approvalId: (string)$approvedUnconsumed->getUuid()
		);
	}//end authorisedCall()

	/**
	 * The reviewer's pre-authorisation of the actions on this call's machine for
	 * this run, when it is approved and has not ended; null for any other call.
	 *
	 * @param string               $toolId    The dotted tool id.
	 * @param array<string, mixed> $arguments The call's arguments, naming its `target`.
	 *
	 * @return array{uuid: string, decidedBy: string, expiresAt: string}|null
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	private function computerRunPreAuthorisation(string $toolId, array $arguments): ?array {
		$runId = $this->runIdFor(toolId: $toolId);
		if ($runId === '' || $this->approvalService === null || $this->agentId === null) {
			return null;
		}

		return $this->approvalService->computerRunPreAuthorisation(
			agentId: $this->agentId,
			runId: $runId,
			target: (string)($arguments['target'] ?? ''),
			now: new DateTimeImmutable()
		);
	}//end computerRunPreAuthorisation()

	/**
	 * The run a computer action's approval is scoped to; '' for every other tool.
	 *
	 * @param string $toolId The dotted tool id.
	 *
	 * @return string
	 */
	private function runIdFor(string $toolId): string {
		if (in_array($toolId, ComputerToolDescriptors::ACTION_IDS, true) === false) {
			return '';
		}

		return $this->runId;
	}//end runIdFor()

	/**
	 * Compute the `confirm`-classified tool call's idempotency/authorization
	 * key (design.md Decision 4): a stable hash of the agent, tool, and
	 * (key-sorted) arguments, so an argument-IDENTICAL retry resolves to the
	 * SAME correlationId regardless of PHP's array key order.
	 *
	 * @param string $agentId The acting agent's UUID.
	 * @param string $toolId The dotted tool id.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string A sha256 hex digest.
	 */
	private function toolCallCorrelationId(string $agentId, string $toolId, array $arguments): string {
		$sorted = $arguments;
		ksort($sorted);

		$encoded = json_encode([$agentId, $toolId, $sorted], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($encoded) === false) {
			$encoded = $agentId . '|' . $toolId;
		}

		return hash('sha256', $encoded);
	}//end toolCallCorrelationId()

	/**
	 * The `hermiq.searchTools` meta-tool: ranks this run's resolved (already
	 * grant-filtered, default-denied) descriptor set against the query and
	 * returns matches directly — never a facade round-trip.
	 *
	 * @param array<string, mixed> $arguments Decoded arguments (`{"query": "..."}`).
	 *
	 * @return string JSON-encoded `{matches, count}`.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-the-model-searches-for-and-then-invokes-a-deferred-tool
	 */
	private function handleSearchTools(array $arguments): string {
		$query = (string)($arguments['query'] ?? '');
		$matches = $this->toolSearchService->search(query: $query);

		$this->channel?->emitToolCall(payload: ['toolId' => 'hermiq.searchTools', 'arguments' => $arguments]);
		$this->channel?->emitToolResult(
			payload: ['toolId' => 'hermiq.searchTools', 'result' => ['matches' => $matches], 'isError' => false]
		);

		$encoded = json_encode(['matches' => $matches, 'count' => count($matches)]);
		if (is_string($encoded) === false) {
			return '{"matches":[],"count":0}';
		}

		return $encoded;
	}//end handleSearchTools()

	/**
	 * Whether `$name` must route through the human-approval gate: it is
	 * write/destructive-classified AND not part of this run's resolved
	 * (grant-filtered, default-denied) set.
	 *
	 * This check ONLY ever matters for a toolId NOT in `$toolSearchService`'s
	 * resolved set — a hallucinated / never-offered call, since a resolved
	 * (granted) toolId short-circuits `isGranted()` to `false`-gate regardless
	 * of classification. Any descriptor this turn HAS is nonetheless passed
	 * through: previously this call was id-only, which meant a declared hint and
	 * (now) a declared reach were visible on the default-deny path and invisible
	 * here, so the two call sites could in principle disagree about the same
	 * tool. They must not — a gate that classifies differently from the resolver
	 * that filled the catalogue is a gate with a seam in it. `descriptorFor()`
	 * returns null for exactly the ids this check actually classifies, and
	 * `requiresGrant()` fails closed on both axes when it does (a 2-segment id
	 * with no descriptor classifies write/destructive AND resolves to `external`
	 * reach), so threading the descriptor cannot loosen this path.
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ToolGrantResolver::requiresGrant()` is a
	 *   PURE classification function over an id and its descriptor. Injecting the resolver
	 *   would add a stateless collaborator and would let a caller substitute a more permissive
	 *   classifier into a security check — the opposite of what the seam is for.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-un-granted-destructive-tool-invocation-routes-through-the-approval-gate
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-a-hint-less-curated-tool-fails-closed
	 * @spec openspec/specs/agent-capability-reach/spec.md#requirement-default-deny-and-the-approval-gate-key-off-reach-in-union-with-the-existing-rule
	 */
	private function requiresApprovalGate(string $name): bool {
		if ($this->approvalService === null || $this->agentId === null || $this->toolSearchService === null) {
			return false;
		}

		$toolId = $this->resolveToolId(name: $name);
		if (ToolGrantResolver::requiresGrant(id: $toolId, descriptor: $this->descriptorFor(name: $name)) === false) {
			return false;
		}

		return $this->toolSearchService->isGranted(id: $toolId) === false;
	}//end requiresApprovalGate()

	/**
	 * This turn's descriptor for an LLPhant-side function name, when one was
	 * offered to the model.
	 *
	 * Null for a hallucinated or never-offered call — which is the case the
	 * approval gate exists for, and the case every classification here fails
	 * closed on.
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return array<string,mixed>|null
	 */

	/**
	 * Whether this exact invocation is covered by a `#noapproval` grant entry.
	 *
	 * 🔴 What a waiver may and may not do, stated where it is read:
	 *
	 * It suppresses the human CONFIRMATION for a tool the owner has already
	 * granted, argument-constrained, and explicitly marked. It does NOT widen
	 * the grant (resolution ran before this and does not consult waivers), does
	 * NOT relax an argument constraint (`constraintViolationFor()` refused
	 * first), does NOT override an organisation's `deny` classification (that
	 * returned earlier), and does NOT touch OpenRegister RBAC, which authorises
	 * at invoke time and never sees this flag. A waiver on a tool the agent was
	 * never granted is inert, because an ungranted tool is never offered to the
	 * model in the first place.
	 *
	 * The arguments matter: a waiver rides on ONE grant entry, so
	 * `runFlow?flowId=A#noapproval` waives flow A and leaves a sibling grant for
	 * flow B still meeting a human.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ToolGrantResolver::waivedBy()` / `waives()` is a PURE
	 *   decision over the grant grammar, exactly like `violationFor()` beside it.
	 *
	 * @spec openspec/specs/agent-capability-reach/spec.md#requirement-the-waiver-suppresses-the-approval-gate-and-nothing-else
	 */
	private function isWaived(string $name, array $arguments): bool {
		if ($this->waivedConstraintSets === []) {
			return false;
		}

		$toolId = $this->resolveToolId(name: $name);
		// The resolver's waivedBy() takes the invoked tool's alternatives; every
		// OpenRegister from hermiq's floor (2.2.0-dev.20261125) has it.
		return ToolGrantResolver::waivedBy(
			($this->waivedConstraintSets[$toolId] ?? []),
			$arguments
		);

	}//end isWaived()

	/**
	 * This turn's descriptor for an LLPhant-side function name, when one was
	 * offered to the model.
	 *
	 * Null for a hallucinated or never-offered call — which is the case the
	 * approval gate exists for, and the case every classification here fails
	 * closed on.
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return array<string,mixed>|null
	 */
	private function descriptorFor(string $name): ?array {
		$descriptor = ($this->descriptorsByName[$name] ?? null);
		if (is_array($descriptor) === false) {
			return null;
		}

		return $descriptor;
	}//end descriptorFor()

	/**
	 * Consult (or create) the tool-invocation `Approval` and either dispatch to
	 * the facade (an already-`approved` decision) or block (pending/denied).
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string JSON-encoded outcome for the follow-up LLM turn.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ToolReachResolver::resolve()` is a PURE
	 *   classification function — see `requiresApprovalGate()`.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#scenario-an-agent-attempts-an-un-granted-destructive-tool-call
	 * @spec openspec/specs/agent-capability-reach/spec.md#requirement-default-deny-and-the-approval-gate-key-off-reach-in-union-with-the-existing-rule
	 */
	private function handleGatedInvocation(string $name, array $arguments): string {
		$toolId = $this->resolveToolId(name: $name);

		$decided = $this->approvalService->findDecidedApprovalForToolInvocation(
			agentId: (string)$this->agentId,
			toolId: $toolId
		);

		if ($decided !== null && (string)($decided->getObject()['status'] ?? '') === 'approved') {
			return $this->dispatchToFacade(name: $name, call: new FacadeCall(arguments: $arguments));
		}

		$pending = null;
		if ($decided === null) {
			$pending = $this->approvalService->ensurePendingApprovalForToolInvocation(
				agentId: (string)$this->agentId,
				toolId: $toolId,
				arguments: $arguments
			);
		}

		// Name the reach that triggered the gate. A run trace otherwise cannot
		// tell a reach-triggered refusal from a verb-triggered one, and the two
		// want opposite remedies: a verb gate says "a human should confirm this
		// write", a reach gate says "this leaves the instance — grant it by name
		// or do not". The model reads this too, and "external" is far more
		// actionable to it than a bare `approval_required`.
		$envelope = [
			'isError' => true,
			'error' => 'approval_required',
			'toolId' => $toolId,
			'reach' => ToolReachResolver::resolve(
				toolId: $toolId,
				descriptor: $this->descriptorFor(name: $name)
			),
		] + $this->refusals()->gateVerdict(decided: $decided, pending: $pending);

		$this->channel?->emitToolResult(payload: ['toolId' => $toolId, 'result' => $envelope, 'isError' => true]);

		return $this->refusals()->encoded(envelope: $envelope);
	}//end handleGatedInvocation()

	/**
	 * Resolve the LLPhant-side function name back to the dotted `mcpId` the
	 * grant/approval logic classifies against.
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return string
	 */
	private function resolveToolId(string $name): string {
		return ($this->mcpIdByName[$name] ?? $name);
	}//end resolveToolId()

	/**
	 * Inject this run's own `agentId` into `$arguments` for the three
	 * agent-memory-tools ids (see `MEMORY_TOOL_IDS` docblock) and
	 * `hermiq.delegateAgent` (see `DELEGATE_AGENT_TOOL_ID` docblock) ONLY —
	 * every other tool's arguments pass through byte-for-byte unchanged.
	 * Always overwrites any caller-supplied `agentId` key (the LLM's declared
	 * input schema for these tools never includes one, but defense-in-depth
	 * never trusts a caller-supplied identity field, matching this app's IDOR
	 * posture elsewhere): the run's own agentId is the only authoritative
	 * source — for `delegateAgent`, this is precisely what makes the
	 * "calling agent" identity `DelegationService` gates on trusted server-side
	 * state, never a tool-call argument the LLM could set. With no agent
	 * context (`$this->agentId === null`, agent-less chat), arguments are left
	 * unchanged — `HermiqToolProvider` then returns a structured "no agent
	 * context" error rather than guessing.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> Arguments, with `agentId` set when applicable.
	 *
	 * @spec openspec/changes/archive/2026-07-13-agent-memory-tools/tasks.md#task-5
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-passes-the-acting-agent-to-integriqs-agent-tools-req-apver-003
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	private function withAgentId(string $name, array $arguments): array {
		if ($this->agentId === null) {
			return $arguments;
		}

		if ($this->needsAgentId(toolId: $this->resolveToolId(name: $name)) === false) {
			return $arguments;
		}

		$arguments['agentId'] = $this->agentId;

		// A browser tool also gets its conversation: each conversation has its own
		// browser context (tools-browser-and-computer-use D1).
		// A research run also gets its conversation: its plan and report are posted
		// there (tools-deep-research-report D6).
		if (in_array($this->resolveToolId(name: $name), [...BrowserToolDescriptors::IDS, ResearchTool::ID], true) === true) {
			$arguments['conversationId'] = $this->conversationId;
		}

		return $arguments;
	}//end withAgentId()

	/**
	 * Set this run's own project key on the three memory tool calls, or remove
	 * one the caller supplied when the session has no project: which project's
	 * memory a call reads or writes is server-side session state, never a tool
	 * argument the model chooses (memory-project-scopes, design D4). Every other
	 * tool's arguments pass through unchanged.
	 *
	 * @param string               $name      The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> Arguments, with `projectKey` set or removed for a memory tool.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-writes-go-to-the-project-memory-unless-marked-shared-req-pmem-003
	 */
	private function withProjectKey(string $name, array $arguments): array {
		if (in_array($this->resolveToolId(name: $name), self::MEMORY_TOOL_IDS, true) === false) {
			return $arguments;
		}

		unset($arguments['projectKey']);
		$key = trim((string)$this->projectKey);
		if ($key !== '') {
			$arguments['projectKey'] = $key;
		}

		return $arguments;
	}//end withProjectKey()

	/**
	 * Whether a tool acts for the run's agent: the memory, artefact-write and integriq
	 * agent tools, and delegation.
	 *
	 * @param string $toolId The registry tool id.
	 *
	 * @return bool True when the tool receives the agent id.
	 *
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	private function needsAgentId(string $toolId): bool {
		$agentTools = array_merge(
			self::MEMORY_TOOL_IDS,
			self::ARTEFACT_WRITE_TOOL_IDS,
			self::INTEGRIQ_AGENT_TOOL_IDS,
			[self::DELEGATE_AGENT_TOOL_ID, self::DELEGATE_AGENTS_TOOL_ID, ResearchTool::ID],
			BrowserToolDescriptors::IDS
		);

		return in_array($toolId, $agentTools, true) === true;

	}//end needsAgentId()

	/**
	 * The pre-existing plain dispatch: forward the call to
	 * `ToolRegistryFacade::invokeTool()`, emitting channel frames / trace step.
	 *
	 * @param string $name The tool function name the LLM called.
	 * @param FacadeCall $call The arguments a facade tool is called with, and any outcome that overrides it.
	 *
	 * @return string JSON-encoded tool result for the follow-up LLM turn.
	 *
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-7-confirm-tool-retry-and-consume-flow-in-facadetoolinvoker
	 * @spec openspec/changes/archive/2026-07-13-run-replay-and-dry-run/tasks.md#task-2-facadetoolinvoker-dry-run-neutralisation-with-redacted-would-have-called-steps
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-staged-batch-raises-an-approval-that-keeps-its-binding-req-apver-002
	 */
	private function dispatchToFacade(string $name, FacadeCall $call): string {
		// Oversight-ask-and-hold: an agent whose owner holds its output writes a
		// message as a draft for review instead of sending it. Checked at the one
		// place a tool is actually invoked, so every gate before it still applies,
		// and never in a dry run, which sends nothing anyway.
		if ($this->dryRun === false && $this->holdsMessage(name: $name) === true) {
			return $this->holdMessageDraft(name: $name, arguments: $call->arguments);
		}

		$arguments = $call->arguments;
		$outcomeOverride = $call->outcomeOverride;
		$dispatch = new ToolDispatch(name: $name, arguments: $arguments);
		$dispatch->outcomeOverride = $outcomeOverride;
		$reporter = new ToolCallReporter(channel: $this->channel, trace: $this->trace);
		$reporter->started(dispatch: $dispatch);

		// Run-replay-and-dry-run: this is the ONLY place `invokeTool()` is ever
		// actually called, so intercepting here (rather than earlier in __call())
		// neutralises a side-effecting tool regardless of WHICH governance branch
		// reached it (plain auto dispatch, a confirm-classified tool's authorised
		// retry, or an already-approved gated invocation) — a single chokepoint,
		// never duplicated per branch.
		if ($this->dryRun === true && $this->isSideEffecting(name: $name) === true) {
			return $this->recordWouldHaveCalled(
				name: $name,
				call: new WouldHaveCalled(
					arguments: $arguments,
					traceToken: $dispatch->traceToken
				)
			);
		}

		// The facade's return shape is a documented contract:
		// {result: array, isError: bool} (ai-mcp REQ-006).
		$invokeArguments = $this->withFlowOwner(
			name: $name,
			arguments: $this->withProjectKey(
				name: $name,
				arguments: $this->withAgentId(name: $name, arguments: $arguments)
			)
		);
		$dispatch->envelope = $this->asActingAgent(
			call: fn (): array => $this->facade->invokeTool(toolId: $name, arguments: $invokeArguments)
		);
		$dispatch->envelope['result'] = $this->withStagedBatchApproval(
			name: $name,
			result: $dispatch->envelope['result'],
			isError: $dispatch->envelope['isError']
		);
		$dispatch->envelope['result'] = $this->withHandoff(
			name: $name,
			arguments: $arguments,
			envelope: $dispatch->envelope
		);

		$reporter->finished(
			dispatch: $dispatch,
			traceExtra: $this->traceExtraFor(name: $name, arguments: $arguments, result: $dispatch->envelope['result'], approvalId: $call->approvalId)
		);

		return $dispatch->encodedResult();
	}//end dispatchToFacade()

	/**
	 * When a tool started work it does not wait for (a flow run, a remote task), in a
	 * turn with a conversation, open its handoff so the result comes back there, and
	 * say so in the result (flows-hand-off-and-wait). Every other result is returned as is.
	 *
	 * @param string               $name      The LLPhant-side function name.
	 * @param array<string, mixed> $arguments The call's arguments.
	 * @param array<string, mixed> $envelope  The facade's {result, isError}.
	 *
	 * @return mixed The result, with `handoff` and `note` when a handoff was opened.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-flow-started-by-an-agent-closes-its-handoff-when-the-flow-run-ends-req-handoff-003
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-a-remote-task-travels-through-integriq-and-may-finish-later-req-a2a-003
	 */
	private function withHandoff(string $name, array $arguments, array $envelope): mixed {
		if ($this->handoffs === null || ($envelope['isError'] ?? false) === true) {
			return $envelope['result'];
		}

		return $this->handoffs->afterToolCall(
			toolId: $this->resolveToolId(name: $name),
			arguments: $arguments,
			result: $envelope['result'],
			turn: new FlowTurn(
				agentId: (string)$this->agentId,
				conversationId: $this->conversationId,
				owner: (string)$this->ownerUid
			)
		);
	}//end withHandoff()

	/**
	 * When an integriq agent tool staged a batch (`status: staged` with a proposal
	 * and a binding), raise the pending approval that keeps the binding and hand its
	 * id back to the agent as `approvalId`. Every other result is returned as is.
	 *
	 * @param string $name    The LLPhant-side function name.
	 * @param mixed  $result  The facade's result.
	 * @param bool   $isError Whether the facade reported an error.
	 *
	 * @return mixed The result, with `approvalId` on a staged batch.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-staged-batch-raises-an-approval-that-keeps-its-binding-req-apver-002
	 */
	private function withStagedBatchApproval(string $name, mixed $result, bool $isError): mixed {
		$toolId = $this->resolveToolId(name: $name);
		if ($isError === true
			|| $this->approvalService === null
			|| $this->agentId === null
			|| str_starts_with($toolId, 'integriq.') === false
			|| is_array($result) === false
			|| ($result['status'] ?? null) !== 'staged'
			|| is_string($result['binding'] ?? null) === false
			|| $result['binding'] === ''
		) {
			return $result;
		}

		$targetIds = array_values(array_filter((array)($result['targetIds'] ?? []), 'is_string'));
		$approval = $this->approvalService->ensurePendingApprovalForStagedBatch(
			agentId: $this->agentId,
			toolId: $toolId,
			proposalId: (string)($result['proposal'] ?? ''),
			binding: $result['binding'],
			targetIds: $targetIds
		);
		$result['approvalId'] = (string)$approval->getUuid();

		return $result;
	}//end withStagedBatchApproval()

	/**
	 * The `endStep()` `$extra` payload for `$name`'s trace step — `['target' =>
	 * ...]` for exactly `hermiq.webSearch`/`hermiq.webFetch` (web-research-tool),
	 * empty for every other tool (zero behavior change).
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 * @param mixed $result The facade's decoded tool result, from which an
	 *                      `artefact` descriptor is lifted when the tool produced
	 *                      one (ADR-088) — read from the RESULT because a newly
	 *                      created artefact has no id until the write returns.
	 * @param string|null $approvalId The approval the call ran under, if any.
	 *
	 * @return array<string, mixed> `['target' => string]` and/or `['artefact' => ...]`, or `[]`.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) CustomToolDescriptors is used through its static API (a pure
	 * helper or named constructor) with no state to inject.
	 */
	private function traceExtraFor(string $name, array $arguments, mixed $result = null, ?string $approvalId = null): array {
		$toolId = $this->resolveToolId(name: $name);

		// Tools-browser-and-computer-use D6: machine, action, coordinates, redacted
		// text and approval id; a screenshot only as its hash and size.
		$computer = ComputerActionRecord::traceExtra(
			toolId: $toolId,
			arguments: $arguments,
			result: $result,
			approvalId: $approvalId,
			redact: $this->redactText(...)
		);
		if ($computer !== []) {
			return array_merge($this->resolveArtefactDescriptor(result: $result), $computer);
		}

		// ADR-088 §3: a write must be recorded with the identity of the artefact
		// it produced, or the oversight surface can say a tool succeeded without
		// saying on WHAT — a record an overseer cannot follow to the thing that
		// changed. Read from the RESULT, not the arguments, because the id of a
		// newly created artefact does not exist until the write returns.
		//
		// Deliberately app-agnostic: any tool from any app that returns an
		// `artefact` descriptor gets it recorded, so DocuDesk's document tools
		// need no change here. Only `type` and `id` are lifted, and only as
		// scalars — the no-content rule is enforced by the shape, not by trusting
		// each tool to omit content.
		$artefact = $this->resolveArtefactDescriptor(result: $result);

		// A custom tool's step names the tool, its version and what it called
		// (tools-custom-tools-without-code REQ-CUSTOOL-004).
		if (CustomToolDescriptors::slugOf(toolId: $toolId) !== null) {
			return array_merge($artefact, self::customToolTrace(toolId: $toolId, result: $result));
		}

		// The tools-code-sandbox D6 record: the code, its limits and outcome, outputs capped and redacted.
		if ($toolId === CodeSandboxToolDescriptors::RUN_CODE) {
			return array_merge($artefact, CodeRunTrace::extra(arguments: $arguments, result: $result, redaction: $this->redactionService));
		}

		// An install records the package, its version and the layer's hash
		// (tools-agent-workspace-and-installed-tools D4).
		if ($toolId === CodeSandboxToolDescriptors::INSTALL_TOOL) {
			return array_merge($artefact, ToolInstallTrace::extra(result: $result));
		}

		return $this->withWebResearchTarget(toolId: $toolId, arguments: $arguments, artefact: $artefact);
	}//end traceExtraFor()

	/**
	 * The trace extra with a web-research tool's target added; unchanged for any other tool,
	 * or when the target cannot be resolved.
	 *
	 * @param string               $toolId    The dotted tool id.
	 * @param array<string, mixed> $arguments The call's arguments.
	 * @param array<string, mixed> $artefact  The trace extra so far.
	 *
	 * @return array<string, mixed>
	 */
	private function withWebResearchTarget(string $toolId, array $arguments, array $artefact): array {
		if (in_array($toolId, self::WEB_RESEARCH_TOOL_IDS, true) === false) {
			return $artefact;
		}

		$target = $this->resolveWebResearchTarget(toolId: $toolId, arguments: $arguments);
		if ($target === null) {
			return $artefact;
		}

		return array_merge($artefact, ['target' => $target]);
	}//end withWebResearchTarget()

	/**
	 * A computer action's typed text, redacted; a placeholder without a redaction service.
	 *
	 * @param string $text The typed text.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 */
	private function redactText(string $text): string {
		return ($this->redactionService?->redact($text) ?? '«redacted»');
	}//end redactText()

	/**
	 * The trace fragment of a custom tool call: its id, name, version and target, scalars only.
	 *
	 * @param string $toolId The `hermiq.custom_<slug>` id.
	 * @param mixed  $result The tool's decoded result.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/custom-tools/spec.md#requirement-a-custom-tool-passes-the-same-governance-as-every-tool-req-custool-004
	 */
	private static function customToolTrace(string $toolId, mixed $result): array {
		$meta = [];
		if (is_array($result) === true && is_array($result['customTool'] ?? null) === true) {
			$meta = $result['customTool'];
		}

		$trace = ['id' => $toolId, 'name' => '', 'version' => '', 'target' => ''];
		foreach (['name', 'version', 'target'] as $key) {
			if (is_scalar($meta[$key] ?? null) === true) {
				$trace[$key] = (string)$meta[$key];
			}
		}

		$fragment = ['customTool' => $trace];
		if ($trace['target'] !== '') {
			$fragment['target'] = $trace['target'];
		}

		return $fragment;
	}//end customToolTrace()

	/**
	 * Lift an `artefact` descriptor out of a tool result for the audit record.
	 *
	 * Returns `['artefact' => ['type' => string, 'id' => string]]` when the result
	 * carries one, `[]` otherwise. Non-scalar members are dropped rather than
	 * stringified, so a tool cannot smuggle a body into the trace by nesting it
	 * under a key this method reads.
	 *
	 * @param mixed $result The facade's decoded tool result.
	 *
	 * @return array<string, mixed> The trace extra fragment.
	 *
	 * @spec openspec/changes/archive/2026-08-15-nc-native-write-tools/specs/nc-native-tools/spec.md#requirement-every-write-is-recorded-with-the-objects-identity-and-without-its-content
	 */
	private function resolveArtefactDescriptor(mixed $result): array {
		$artefact = $this->artefactOf(result: $result);
		$type = ($artefact['type'] ?? null);
		$id = ($artefact['id'] ?? null);
		if (is_scalar($type) === false || is_scalar($id) === false) {
			return [];
		}

		return ['artefact' => ['type' => (string)$type, 'id' => (string)$id]];
	}//end resolveArtefactDescriptor()

	/**
	 * The `artefact` map a tool result names, or none.
	 *
	 * @param mixed $result The tool's result payload.
	 *
	 * @return array<string, mixed> The artefact map, empty when the result names none.
	 */
	private function artefactOf(mixed $result): array {
		if (is_array($result) === false || is_array($result['artefact'] ?? null) === false) {
			return [];
		}

		return $result['artefact'];

	}//end artefactOf()

	/**
	 * Reduce a web-research tool call's arguments to its auditable target:
	 * `webFetch`'s URL reduced to host+path (query string dropped ENTIRELY, never
	 * selectively masked — a search/fetch query string is exactly where a
	 * secret-shaped value could accidentally end up); `webSearch`'s raw query text
	 * (not a URL, so there is no host+path to reduce it to), length-capped.
	 *
	 * @param string $toolId The dotted tool id (`hermiq.webSearch` or
	 *                       `hermiq.webFetch`).
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string|null The target, or null when the relevant argument is absent/empty.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	private function resolveWebResearchTarget(string $toolId, array $arguments): ?string {
		if ($toolId === 'hermiq.webFetch') {
			return $this->reduceUrlToHostAndPath(url: (string)($arguments['url'] ?? ''));
		}

		$query = trim((string)($arguments['query'] ?? ''));
		if ($query === '') {
			return null;
		}

		if (strlen($query) > self::MAX_SEARCH_QUERY_TARGET_LENGTH) {
			return substr($query, 0, self::MAX_SEARCH_QUERY_TARGET_LENGTH) . '…';
		}

		return $query;
	}//end resolveWebResearchTarget()

	/**
	 * Reduce a URL to `host` + `path` only — the query string is dropped entirely,
	 * never selectively masked (design.md: simpler and safer than
	 * `RedactionService::redactQueryString()`'s per-field masking).
	 *
	 * @param string $url The URL to reduce.
	 *
	 * @return string|null The `host+path`, or null when `$url` has no parseable host.
	 */
	private function reduceUrlToHostAndPath(string $url): ?string {
		$parts = parse_url($url);
		if (is_array($parts) === false || empty($parts['host']) === true) {
			return null;
		}

		return $parts['host'] . (string)($parts['path'] ?? '');
	}//end reduceUrlToHostAndPath()

	/**
	 * Whether `$name` is side-effecting per the resolved `ToolClassificationService`
	 * (run-replay-and-dry-run) — fail-safe closed when no classifier is wired
	 * (should not happen given the constructor default, but never trust that
	 * blindly at the point a real invocation would otherwise fire).
	 *
	 * @param string $name The LLPhant-side function name.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	private function isSideEffecting(string $name): bool {
		if ($this->classifier === null) {
			return true;
		}

		$toolId = $this->resolveToolId(name: $name);
		$descriptor = ($this->descriptorsByName[$name] ?? null);

		return $this->classifier->isSideEffecting(id: $toolId, descriptor: $descriptor);
	}//end isSideEffecting()

	/**
	 * Neutralise a side-effecting tool call during a dry-run: never invoke the
	 * facade, record a `tool` trace step with `outcome='would-have-called'`
	 * carrying REDACTED arguments (the one narrow exception to this class's
	 * "never raw arguments" rule), and return a synthetic, clearly-labelled
	 * result so the LLM's multi-step plan can keep reasoning realistically.
	 *
	 * @param string $name The LLPhant-side function name.
	 * @param WouldHaveCalled $call The arguments a dry run would have called a tool with.
	 *
	 * @return string JSON-encoded preview envelope for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	private function recordWouldHaveCalled(string $name, WouldHaveCalled $call): string {
		$arguments = $call->arguments;
		$traceToken = $call->traceToken;
		$toolId = $this->resolveToolId(name: $name);
		$redactedArguments = $this->redactArguments(arguments: $arguments);

		if ($this->trace !== null && $traceToken !== null) {
			$this->trace->endStep(
				token: $traceToken,
				outcome: 'would-have-called',
				extra: ['arguments' => $redactedArguments]
			);
		}

		$envelope = [
			'preview' => true,
			'toolId' => $toolId,
			'message' => "Dry-run preview: '{$toolId}' was NOT actually invoked — this is a simulated result.",
		];

		$this->channel?->emitToolResult(
			payload: [
				'toolId' => $toolId,
				'result' => $envelope,
				'isError' => false,
				'preview' => true,
			]
		);

		$encoded = json_encode($envelope);
		if (is_string($encoded) === false) {
			return '{"preview":true}';
		}

		return $encoded;
	}//end recordWouldHaveCalled()

	/**
	 * Redact a tool call's arguments before they reach the trace/audit record
	 * (ADR-004 redaction-before-persist, extended to the ONE step outcome that
	 * carries arguments at all — see class docblock). JSON-encodes the
	 * argument object, redacts the encoded blob with the same
	 * `RedactionService::redact()` every other free-text audit field already
	 * passes through, then decodes it back so the trace keeps a structured
	 * `arguments` object rather than an opaque string wherever possible.
	 *
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> The redacted arguments (or a single opaque
	 *                              placeholder key when redaction could not be
	 *                              round-tripped as JSON — never the raw values).
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	private function redactArguments(array $arguments): array {
		if ($this->redactionService === null) {
			// Fail-safe: no redactor wired — never expose raw values.
			return array_fill_keys(array_keys($arguments), '«redacted»');
		}

		$encoded = json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($encoded) === false) {
			return array_fill_keys(array_keys($arguments), '«redacted»');
		}

		$redactedEncoded = $this->redactionService->redact($encoded);
		$decoded = json_decode($redactedEncoded, true);
		if (is_array($decoded) === true) {
			return $decoded;
		}

		// The redaction pass altered the JSON shape (rare) — fall back to a
		// single opaque string rather than losing the redaction outcome.
		return ['_redacted' => $redactedEncoded];
	}//end redactArguments()

	/**
	 * Run a tool call inside OpenRegister's acting-agent frame, so every audit
	 * row it writes (the mcp.* row and the object writes it causes) names this
	 * run's agent in `resultSummary.agentId`. Without an agent, or on an
	 * OpenRegister that does not offer the frame yet, the call runs as before.
	 *
	 * @param Closure $call The governed invokeTool() call.
	 *
	 * @return array<string,mixed> The facade's envelope.
	 *
	 * @spec openspec/changes/tool-call-audit-names-the-agent/specs/agent-tool-governance/spec.md#requirement-a-governed-tool-call-names-its-agent-on-openregisters-audit-row
	 */
	private function asActingAgent(Closure $call): array {
		$agentId = trim((string) $this->agentId);
		if ($agentId === '' || class_exists(ActingAgentContext::class) === false) {
			return $call();
		}

		return (new ActingAgentContext())->run(agentId: $agentId, operation: $call);
	}//end asActingAgent()
}//end class
