<?php

/**
 * Hermiq ApprovalCallSupport.
 *
 * Approval correlation, computer-run pre-authorisation and held-draft helpers of facade tool calls.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/specs/ai-oversight/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use DateTimeImmutable;
use OCA\Hermiq\Mcp\ComputerToolDescriptors;
use OCA\Hermiq\Service\Approval\DraftRelease;

/**
 * Approval helpers for facade tool calls.
 *
 * @spec openspec/specs/ai-oversight/spec.md
 */
final class ApprovalCallSupport {

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $preAuthoriser Reads a run's pre-authorisation (agentId, runId, target, now)
	 *                                     from the approval gate; null when none is wired.
	 * @param string|null   $agentId       The acting agent.
	 * @param string        $runId         The computer-use run id.
	 */
	public function __construct(
		private readonly ?\Closure $preAuthoriser,
		private readonly ?string $agentId,
		private readonly string $runId,
	) {
	}//end __construct()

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
	public function computerRunPreAuthorisation(string $toolId, array $arguments): ?array {
		$runId = $this->runIdFor(toolId: $toolId);
		if ($runId === '' || $this->preAuthoriser === null || $this->agentId === null) {
			return null;
		}

		// Positional: the closure forwards (agentId, runId, target, now) variadically.
		return ($this->preAuthoriser)($this->agentId, $runId, (string)($arguments['target'] ?? ''), new DateTimeImmutable());
	}//end computerRunPreAuthorisation()

	/**
	 * The run a computer action's approval is scoped to; '' for every other tool.
	 *
	 * @param string $toolId The dotted tool id.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/ai-oversight/spec.md
	 */
	public function runIdFor(string $toolId): string {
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
	 * The acting agent is the one this support was built for.
	 *
	 * @param string $toolId The dotted tool id.
	 * @param array<string, mixed> $arguments Decoded arguments object.
	 *
	 * @return string A sha256 hex digest.
	 *
	 * @spec openspec/specs/ai-oversight/spec.md
	 */
	public function toolCallCorrelationId(string $toolId, array $arguments): string {
		$agentId = (string)$this->agentId;
		$sorted = $arguments;
		ksort($sorted);

		$encoded = json_encode([$agentId, $toolId, $sorted], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (is_string($encoded) === false) {
			$encoded = $agentId . '|' . $toolId;
		}

		return hash('sha256', $encoded);
	}//end toolCallCorrelationId()

	/**
	 * The arguments of a message tool a reviewer may edit, from its descriptor.
	 *
	 * @param array<string, mixed>|null $descriptor The tool descriptor, or null when none is known.
	 *
	 * @return list<string> The editable argument names.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	public function editableArguments(?array $descriptor): array {
		$editable = ($descriptor['editable'] ?? DraftRelease::DEFAULT_EDITABLE);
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
	public function heldDraft(string $approvalId): ConfirmRefusal {
		$held = new ConfirmRefusal(
			status: 'held',
			message: 'Draft held for review. A reviewer reads it before it is sent; do not send it again.'
		);
		$held->approvalId = $approvalId;
		$held->outcome = 'held';

		return $held;
	}//end heldDraft()
}//end class
