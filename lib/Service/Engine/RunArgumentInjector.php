<?php

/**
 * Hermiq: the run's own identity, set on a tool call's arguments.
 *
 * A tool that needs to know which agent, conversation, project or owner it runs for
 * gets that from the run, never from a value the model supplied. Split out of
 * FacadeToolInvoker, which keeps the governance of the dispatch.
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
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Mcp\BrowserToolDescriptors;
use OCA\Hermiq\Mcp\CustomToolDescriptors;
use OCA\Hermiq\Service\Research\ResearchTool;

/**
 * Sets the run's agent, conversation, project and owner on a tool call's arguments.
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */
class RunArgumentInjector {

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
	 * Constructor.
	 *
	 * @param string|null $agentId        The running agent's uuid.
	 * @param string      $conversationId The conversation of the turn.
	 * @param string|null $projectKey     The session's project.
	 * @param string|null $ownerUid       The run's owner.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?string $agentId = null,
		private readonly string $conversationId = '',
		private readonly ?string $projectKey = null,
		private readonly ?string $ownerUid = null,
	) {
	}//end __construct()

	/**
	 * The arguments of a tool call with the run's own identity set on them.
	 *
	 * @param ToolCall $call       The resolved registry tool id and the decoded arguments.
	 * @param bool     $queuesFlow Whether the tool queues a flow run.
	 *
	 * @return array<string, mixed> The arguments to invoke the tool with.
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md
	 */
	public function apply(ToolCall $call, bool $queuesFlow): array {
		$toolId = $call->toolId;
		return $this->withFlowOwner(
			call: new ToolCall(
				toolId: $toolId,
				arguments: $this->withProjectKey(
					toolId: $toolId,
					arguments: $this->withAgentId(toolId: $toolId, arguments: $call->arguments)
				)
			),
			queuesFlow: $queuesFlow
		);
	}//end apply()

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
	 * @param ToolCall $call       The resolved registry tool id and the decoded arguments.
	 * @param bool     $queuesFlow Whether the tool queues a flow run.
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
	private function withFlowOwner(ToolCall $call, bool $queuesFlow): array {
		$arguments = $call->arguments;
		// A custom tool may run a flow, so it carries the owner too; its invoker
		// refuses a flow target without one (tools-custom-tools-without-code D4).
		$custom = (CustomToolDescriptors::slugOf(toolId: $call->toolId) !== null);
		if ($queuesFlow === false && $custom === false) {
			return $arguments;
		}

		$owner = trim((string)$this->ownerUid);
		// Never let a model-supplied owner or turn stand in for the run's own.
		unset($arguments[self::FLOW_OWNER_ARGUMENT], $arguments[self::CUSTOM_TOOL_TURN_ARGUMENT]);
		if ($owner === '') {
			return $arguments;
		}

		$arguments[self::FLOW_OWNER_ARGUMENT] = $owner;

		return ($arguments + $this->customToolTurn(custom: $custom));
	}//end withFlowOwner()

	/**
	 * The turn a custom tool's step records, which only a custom tool carries.
	 *
	 * @param bool $custom Whether the tool is a custom tool.
	 *
	 * @return array<string, array<string, string>> The turn argument, or nothing.
	 *
	 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-webhook-workflow-returns-its-result-to-a-one-time-address-req-handoff-004
	 */
	private function customToolTurn(bool $custom): array {
		if ($custom === false) {
			return [];
		}

		return [self::CUSTOM_TOOL_TURN_ARGUMENT => ['agentId' => (string)$this->agentId, 'conversationId' => $this->conversationId]];
	}//end customToolTurn()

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
	 * @param string $toolId The resolved registry tool id.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> Arguments, with `agentId` set when applicable.
	 *
	 * @spec openspec/changes/archive/2026-07-13-agent-memory-tools/tasks.md#task-5
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-hermiq-passes-the-acting-agent-to-integriqs-agent-tools-req-apver-003
	 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
	 */
	private function withAgentId(string $toolId, array $arguments): array {
		if ($this->agentId === null) {
			return $arguments;
		}

		if ($this->needsAgentId(toolId: $toolId) === false) {
			return $arguments;
		}

		$arguments['agentId'] = $this->agentId;

		// A browser tool also gets its conversation: each conversation has its own
		// browser context (tools-browser-and-computer-use D1).
		// A research run also gets its conversation: its plan and report are posted
		// there (tools-deep-research-report D6).
		if (in_array($toolId, [...BrowserToolDescriptors::IDS, ResearchTool::ID], true) === true) {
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
	 * @param string               $toolId    The resolved registry tool id.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return array<string, mixed> Arguments, with `projectKey` set or removed for a memory tool.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-writes-go-to-the-project-memory-unless-marked-shared-req-pmem-003
	 */
	private function withProjectKey(string $toolId, array $arguments): array {
		if (in_array($toolId, self::MEMORY_TOOL_IDS, true) === false) {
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
}//end class
