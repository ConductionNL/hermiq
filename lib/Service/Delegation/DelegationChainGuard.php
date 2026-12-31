<?php

/**
 * Hermiq DelegationChainGuard
 *
 * The delegation gates that read the call chain: self-delegation and cycles, the caller's allowlist, and the depth and fan-out bounds.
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-depth-and-fan-out-are-bounded
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Delegation;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\Engine\DelegationFrame;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;


/**
 * Refuses a delegation that would loop, leave the allowlist or exceed the bounds.
 *
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-depth-and-fan-out-are-bounded
 */
final class DelegationChainGuard {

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
	 * @param DelegationContext $delegationContext The trusted, request-scoped call stack.
	 * @param IAppConfig        $appConfig         Reads `delegation.maxDepth`/`delegation.maxFanOut`.
	 */
	public function __construct(
		private readonly DelegationContext $delegationContext,
		private readonly IAppConfig $appConfig,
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
	 * Every gate that looks at the caller only, in order: self/cycle, allowlist, depth and fan-out.
	 *
	 * @param string               $callerAgentId The delegating agent's own UUID.
	 * @param string               $targetAgentId The agent UUID to delegate to.
	 * @param DelegationFrame|null $frame         The calling agent's own current frame.
	 * @param int                  $pending       Delegations of the same call that passed but have not run yet.
	 * @param callable             $findCaller    Resolves the caller agent from its UUID (only called when the self/cycle gate passes).
	 *
	 * @return array<string, mixed>|null The refusal envelope, or null when every caller gate passes.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-self-delegation-and-delegation-cycles-are-refused
	 */
	public function checkCaller(string $callerAgentId, string $targetAgentId, ?DelegationFrame $frame, int $pending, callable $findCaller): ?array {
		$refusal = $this->checkSelfAndCycle(callerAgentId: $callerAgentId, targetAgentId: $targetAgentId);
		if ($refusal !== null) {
			return $refusal;
		}

		$refusal = $this->checkAllowlist(callerAgent: $findCaller($callerAgentId), targetAgentId: $targetAgentId);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->checkBounds(frame: $frame, pending: $pending);
	}//end checkCaller()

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
