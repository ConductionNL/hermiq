<?php

/**
 * Hermiq DelegationChecks.
 *
 * The refusal checks a delegation passes before it runs: self and cycle,
 * allowlist, depth and fan-out bounds, model policy and budget.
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Delegation;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\Engine\DelegationFrame;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The refusal checks of a delegation: each returns a refusal envelope or null.
 *
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
 */
final class DelegationChecks {

	/**
	 * IAppConfig key (app `hermiq`) for the instance-wide maximum delegation
	 * chain depth.
	 *
	 * @var string
	 */
	private const MAX_DEPTH_KEY = 'delegation.maxDepth';

	/**
	 * IAppConfig key (app `hermiq`) for the instance-wide maximum number of
	 * delegate calls one agent turn may make.
	 *
	 * @var string
	 */
	private const MAX_FAN_OUT_KEY = 'delegation.maxFanOut';

	/**
	 * Default maximum delegation chain depth when `delegation.maxDepth` is unset.
	 *
	 * @var string
	 */
	private const DEFAULT_MAX_DEPTH = '2';

	/**
	 * Default maximum per-turn fan-out when `delegation.maxFanOut` is unset.
	 *
	 * @var string
	 */
	private const DEFAULT_MAX_FAN_OUT = '3';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig           $appConfig         Reads `delegation.maxDepth`/`delegation.maxFanOut`.
	 * @param DelegationContext    $delegationContext The ambient delegation chain.
	 * @param EffectiveModelPolicy $modelPolicy       The organisation's effective model policy.
	 * @param BudgetService        $budgetService     The budget gate.
	 * @param LoggerInterface      $logger            Diagnostics.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly DelegationContext $delegationContext,
		private readonly EffectiveModelPolicy $modelPolicy,
		private readonly BudgetService $budgetService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * GATE 0 — self-delegation and delegation cycles, checked BEFORE the
	 * allowlist (spec: refused regardless of what any allowlist permits).
	 *
	 * @param string $callerAgentId The delegating agent's UUID.
	 * @param string $targetAgentId The requested target's UUID.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when neither applies.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 */
	public function checkSelfAndCycle(string $callerAgentId, string $targetAgentId): ?array {
		if ($targetAgentId === $callerAgentId) {
			return $this->refuse(code: 'delegation_self', message: 'Delegation refused: an agent cannot delegate to itself.');
		}

		if (in_array($targetAgentId, $this->delegationContext->ancestorAgentIds(), true) === true) {
			return $this->refuse(
				code: 'delegation_cycle',
				message: 'Delegation refused: the target agent already appears in this delegation chain.'
			);
		}

		return null;
	}//end checkSelfAndCycle()

	/**
	 * GATE 1 — the target must be explicitly named on the caller's
	 * `delegationAllowlist`. A caller that could not be resolved is treated
	 * as an empty allowlist (fail closed).
	 *
	 * @param ObjectEntity|null $callerAgent The resolved caller Agent, or null.
	 * @param string $targetAgentId The requested target's UUID.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when allowed.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-by-default-until-explicitly-allowlisted
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 */
	public function checkAllowlist(?ObjectEntity $callerAgent, string $targetAgentId): ?array {
		$allowlist = [];
		if ($callerAgent !== null) {
			$allowlist = (array)($callerAgent->getObject()['delegationAllowlist'] ?? []);
		}

		if (in_array($targetAgentId, $allowlist, true) === false) {
			return $this->refuse(
				code: 'delegation_not_allowed',
				message: 'Delegation refused: the target agent is not on the calling agent\'s delegation allowlist.'
			);
		}

		return null;
	}//end checkAllowlist()

	/**
	 * GATE 2 — depth/fan-out, read from the trusted `DelegationContext`
	 * frame (never the tool call's own arguments).
	 *
	 * @param DelegationFrame|null $frame   The calling agent's own current frame.
	 * @param int                  $pending Delegations of the same call that passed but have not run yet;
	 *                                      each already counts toward the fan-out.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when within bounds.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-depth-and-fan-out-are-bounded
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 */
	public function checkBounds(?DelegationFrame $frame, int $pending=0): ?array {
		$depth = ($frame->depth ?? 0);
		if (($depth + 1) > $this->maxDepth()) {
			return $this->refuse(
				code: 'delegation_depth_exceeded',
				message: sprintf('Delegation refused: maximum delegation depth (%d) reached.', $this->maxDepth())
			);
		}

		$fanOut = (($frame->fanOutCount ?? 0) + $pending);
		if (($fanOut + 1) > $this->maxFanOut()) {
			return $this->refuse(
				code: 'delegation_fanout_exceeded',
				message: sprintf('Delegation refused: maximum delegation fan-out (%d) per turn reached.', $this->maxFanOut())
			);
		}

		return null;
	}//end checkBounds()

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
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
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
	 * GATE 6 — the SAME budget hard-cap/soft-threshold check a scheduled or
	 * flow-triggered run already applies, scoped to the target agent within
	 * the caller's organisation.
	 *
	 * @param string $organisation The caller's organisation.
	 * @param string $targetAgentId The target agent's UUID.
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when not blocked.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 */
	public function checkBudget(string $organisation, string $targetAgentId): ?array {
		try {
			$this->budgetService->checkAndDeliverWarnings(organisation: $organisation, agentId: $targetAgentId);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq delegation budget soft-threshold check failed: ' . $e->getMessage(),
				['exception' => $e]
			);
		}

		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $targetAgentId) === true) {
			return $this->refuse(
				code: 'delegation_budget_exhausted',
				message: 'Delegation refused: the budget for this scope has reached its hard cap.'
			);
		}

		return null;
	}//end checkBudget()

	/**
	 * The instance-wide maximum delegation chain depth (`delegation.maxDepth`,
	 * default 2).
	 *
	 * @return int
	 */
	private function maxDepth(): int {
		return max(1, (int)$this->appConfig->getValueString(AppIdentity::APP_ID, self::MAX_DEPTH_KEY, self::DEFAULT_MAX_DEPTH));
	}//end maxDepth()

	/**
	 * The instance-wide maximum per-turn fan-out (`delegation.maxFanOut`,
	 * default 3).
	 *
	 * @return int
	 */
	private function maxFanOut(): int {
		return max(1, (int)$this->appConfig->getValueString(AppIdentity::APP_ID, self::MAX_FAN_OUT_KEY, self::DEFAULT_MAX_FAN_OUT));
	}//end maxFanOut()

	/**
	 * Build a structured refusal envelope (never throws).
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
