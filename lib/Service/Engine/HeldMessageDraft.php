<?php

/**
 * Hermiq: a message tool call held as a draft until a reviewer releases it.
 *
 * Holding is the owner's instruction, so without an approval service or agent the
 * call is refused, never sent. Split out of FacadeToolInvoker.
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
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Kernel\Contracts\ApprovalServiceInterface;
use OCA\Hermiq\Service\Approval\DraftRelease;

/**
 * Holds a message tool call as a draft Approval.
 *
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
 */
class HeldMessageDraft {

	/**
	 * Message tools an agent's `holdOutput` holds as drafts (oversight-ask-and-hold),
	 * next to any tool whose descriptor declares `sendsMessage`.
	 *
	 * @var array<int, string>
	 */
	private const HELD_MESSAGE_TOOLS = ['hermiq.sendMail'];

	/**
	 * Constructor.
	 *
	 * @param ToolRefusals         $refusals        Answers a call that is not run.
	 * @param ApprovalServiceInterface|null $approvalService Records the held draft; null refuses the call.
	 * @param string|null          $agentId         The running agent's uuid; null refuses the call.
	 * @param bool                 $holdOutput      Whether the agent's owner holds its output; when false no call is held.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) holdOutput is the agent's own setting, passed through unchanged.
	 */
	public function __construct(
		private readonly ToolRefusals $refusals,
		private readonly ?ApprovalServiceInterface $approvalService = null,
		private readonly ?string $agentId = null,
		private readonly bool $holdOutput = true,
	) {
	}//end __construct()

	/**
	 * Whether a call sends a message that this agent's `holdOutput` holds: `hermiq.sendMail`,
	 * or a tool whose descriptor declares `sendsMessage`.
	 *
	 * @param string                    $toolId     The dotted tool id.
	 * @param array<string, mixed>|null $descriptor The tool's descriptor, when it has one.
	 *
	 * @return bool True when the call is held.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	public function holds(string $toolId, ?array $descriptor): bool {
		$sendsMessage = (in_array($toolId, self::HELD_MESSAGE_TOOLS, true) === true || (($descriptor['sendsMessage'] ?? false) === true));

		return ($this->holdOutput === true && $sendsMessage === true);
	}//end holds()

	/**
	 * Hold a message tool call as a draft Approval; it runs on release.
	 *
	 * Without an approval service or agent it is refused, never sent: holding
	 * is the owner's instruction, so it fails closed.
	 *
	 * @param ToolCall $call The resolved tool id and the decoded arguments.
	 * @param array<string, mixed>|null $descriptor The tool's descriptor, if it has one.
	 *
	 * @return string JSON-encoded outcome for the follow-up LLM turn.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	public function hold(ToolCall $call, ?array $descriptor): string {
		if ($this->approvalService === null || $this->agentId === null) {
			return $this->refusals->unavailable(call: $call);
		}

		$approval = $this->approvalService->ensurePendingToolDraft(
			agentId: $this->agentId,
			toolId: $call->toolId,
			arguments: $call->arguments,
			editable: $this->editableArguments(descriptor: $descriptor)
		);

		return $this->refusals->confirm(call: $call, confirm: self::heldDraft(approvalId: (string)$approval->getUuid()));
	}//end hold()

	/**
	 * The arguments of a message tool a reviewer may edit, from its descriptor.
	 *
	 * @param array<string, mixed>|null $descriptor The tool's descriptor, if it has one.
	 *
	 * @return list<string> The editable argument names.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private function editableArguments(?array $descriptor): array {
		$editable = $descriptor['editable'] ?? DraftRelease::DEFAULT_EDITABLE;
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
}//end class
