<?php

/**
 * Hermiq: the argument constraints of an agent's tool grant.
 *
 * Finds the argument a call sets outside what its grant permits, answers the call
 * with a refusal naming it, and says whether the owner waived the confirmation of
 * a granted call. Split out of FacadeToolInvoker.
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

use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;

/**
 * The argument constraints and waivers of one run's tool grants.
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */
class GrantArgumentConstraints {

	/**
	 * Constructor.
	 *
	 * @param ToolRefusals                              $refusals    Answers a call that is not run.
	 * @param array<string, array<int, array<string, mixed>>> $constraints Constraint sets by tool id.
	 * @param array<string, array<int, array<string, mixed>>> $waivedSets  Waiving constraint sets by tool id.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ToolRefusals $refusals,
		private readonly array $constraints = [],
		private readonly array $waivedSets = [],
	) {
	}//end __construct()

	/**
	 * The argument constraint this call violates, if any (hydra-console-agent-leaves).
	 *
	 * Returns null — "nothing to enforce" — for every tool no argument-scoped grant
	 * mentions, which is every tool for every pre-existing caller.
	 *
	 * @param string $toolId The resolved registry tool id.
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
	public function violationFor(string $toolId, array $arguments): ?array {
		if ($this->constraints === []) {
			return null;
		}

		$sets = ($this->constraints[$toolId] ?? []);
		if ($sets === []) {
			return null;
		}

		return ToolGrantResolver::violationFor(constraintSets: $sets, arguments: $arguments);
	}//end violationFor()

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
	public function refuse(ToolCall $call, array $violation): string {
		$refusal = new ToolRefusal(
			call: $call,
			envelope: [
				'ok' => false,
				'isError' => true,
				'error' => 'grant_constraint_violated',
				'toolId' => $call->toolId,
				'argument' => $violation['argument'],
				'message' => "Argument '" . $violation['argument'] . "' is not permitted by this agent's grant.",
			]
		);
		$refusal->traceExtra = $this->violationTrace(violation: $violation);

		return $this->refusals->refuse(refusal: $refusal);
	}//end refuse()

	/**
	 * The trace extra of a refused call: the violated argument and the constraint it broke.
	 *
	 * @param array{argument:string, mode:string, values:array<int,string>} $violation The violated constraint.
	 *
	 * @return array<string, mixed> The extra the run's trace records.
	 *
	 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#scenario-a-pinned-argument-that-differs-is-refused-before-dispatch
	 */
	protected function violationTrace(array $violation): array {
		return [
			'error' => 'grant_constraint_violated',
			'argument' => $violation['argument'],
			'constraint' => ['mode' => $violation['mode'], 'permitted' => $violation['values']],
		];
	}//end violationTrace()

	/**
	 * Whether an owner's `#noapproval` waiver answers this confirmation. A computer
	 * action is never waived: every one meets a person (tools-browser-and-computer-use D5).
	 *
	 * @param string $toolId The resolved registry tool id.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	public function waivable(string $toolId, array $arguments): bool {
		if (in_array($toolId, ComputerToolDescriptors::ACTION_IDS, true) === true) {
			return false;
		}

		// Waivers ride on ONE grant entry: suppress the confirmation only, never widen
		// the grant, relax a constraint or touch an organisation `deny` (decided earlier).
		if ($this->waivedSets === []) {
			return false;
		}

		// The resolver's waivedBy() takes the invoked tool's alternatives; every
		// OpenRegister from hermiq's floor (2.2.0-dev.20261125) has it.
		return ToolGrantResolver::waivedBy(
			($this->waivedSets[$toolId] ?? []),
			$arguments
		);
	}//end waivable()
}//end class
