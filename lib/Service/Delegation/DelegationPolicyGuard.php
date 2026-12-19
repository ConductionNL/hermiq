<?php

/**
 * Hermiq DelegationPolicyGuard
 *
 * The delegation gates that read organisation policy: the model policy and the budget hard cap, plus the effective reach a delegation runs with.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Delegation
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Delegation;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;


/**
 * Refuses a delegation outside the model policy or over budget.
 *
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
 */
final class DelegationPolicyGuard {

	/**
	 * Constructor.
	 *
	 * @param EffectiveModelPolicy $modelPolicy   The organisation's effective model policy.
	 * @param BudgetService        $budgetService The organisation's and agent's budget caps.
	 */
	public function __construct(
		private readonly EffectiveModelPolicy $modelPolicy,
		private readonly BudgetService $budgetService,
	) {
	}//end __construct()

	/**
	 * GATE 4 — the target agent's provider/model against the organisation's
	 * effective ModelPolicy. Only checked when the target Agent explicitly
	 * sets BOTH fields: an unset provider/model resolves against the
	 * instance's default LLM configuration deep inside
	 * `ProviderFactory::createChatDriver()`, which this pre-check cannot see
	 * without duplicating that resolution — the SAME policy is still
	 * enforced there, defense-in-depth, for every run regardless (see
	 * `runDelegatedTurn()`'s catch-all).
	 *
	 * @param string $organisation The caller's (and hence the target's,
	 *                             post cross-organisation check) organisation.
	 * @param array<string, mixed> $targetData The target Agent's object data.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when allowed/unchecked.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
	 */
	public function checkModelPolicy(string $organisation, array $targetData): ?array {
		$provider = trim((string)($targetData['provider'] ?? ''));
		$model = trim((string)($targetData['model'] ?? ''));

		if ($provider === '' || $model === '') {
			return null;
		}

		if ($this->modelPolicy->isAllowed(organisation: $organisation, provider: $provider, model: $model) === true) {
			return null;
		}

		return $this->refuse(
			code: 'delegation_model_policy',
			message: 'Delegation refused: the target agent\'s provider/model is outside this organisation\'s effective model policy.'
		);

	}//end checkModelPolicy()

	/**
	 * The effective reach of a delegation: the MAXIMUM of the delegation tool's
	 * own reach and the highest reach among the target agent's grants.
	 *
	 * 🔴 A delegation cannot launder reach. An agent whose own grants are all
	 * `user` does not become harmless by handing the work to an agent that can
	 * send mail — the mail still leaves the building, and the caller still
	 * caused it. Reporting this delegation as an `instance` action because
	 * `hermiq.delegateAgent` is itself `instance` would describe the tool rather
	 * than the act.
	 *
	 * Grants are resolved from their ids alone, with no catalogue descriptor, so
	 * `ToolReachResolver` falls to its inference and fail-closed rules: a
	 * 3-segment derived id infers from its verb, and a 2-segment curated id —
	 * `hermiq.sendMail` — resolves `external`. Failing closed is the right
	 * direction here, because the alternative is under-reporting the reach of a
	 * target whose grants we could not read precisely.
	 *
	 * An EMPTY grant list means "every discovered tool, default-denied", which
	 * after the union rule contains nothing above `user` — so it yields the
	 * delegation tool's own `instance`, not `external`.
	 *
	 * @param array<string, mixed> $targetData    The target agent's stored object.
	 * @param ToolGrantResolver    $grantResolver Parses the target agent's grant list.
	 *
	 * @return string One of the `ToolReachResolver::ORDER` constants.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ToolReachResolver` is a pure classification
	 *   function, called statically wherever reach is decided so the answers cannot drift.
	 *
	 * @spec openspec/specs/agent-capability-reach/spec.md#requirement-a-delegation-cannot-launder-reach
	 */
	public function effectiveReachFor(array $targetData, ToolGrantResolver $grantResolver): string {
		// The delegation tool's own reach is the floor.
		$reach = ToolReachResolver::REACH_INSTANCE;

		$grants = ($targetData['tools'] ?? []);
		if (is_array($grants) === false) {
			return $reach;
		}

		foreach ($grantResolver->baseToolIds(grants: $grants) as $toolId) {
			$reach = ToolReachResolver::max(
				$reach,
				ToolReachResolver::resolve(toolId: $toolId)
			);
		}

		return $reach;
	}//end effectiveReachFor()

	/**
	 * GATE 6 — the organisation's or the target agent's budget hard cap.
	 *
	 * @param string $organisation  The caller's organisation.
	 * @param string $targetAgentId The target agent's UUID.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when under the cap.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
	 */
	public function checkBudget(string $organisation, string $targetAgentId): ?array {
		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $targetAgentId) === true) {
			return $this->refuse(
				code: 'delegation_budget_exhausted',
				message: 'Delegation refused: the budget for this scope has reached its hard cap.'
			);
		}

		return null;
	}//end checkBudget()

	/**
	 * Build a structured refusal envelope.
	 *
	 * @param string $code    The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function refuse(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end refuse()
}//end class
