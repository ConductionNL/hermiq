<?php

/**
 * Contract of ApprovalService
 *
 * The public surface of ApprovalService that other components call, so they depend
 * on this contract instead of the implementation.
 *
 * @category  Kernel
 * @package   OCA\Hermiq\Kernel\Contracts
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Kernel\Contracts;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Contract of ApprovalService.
 *
 * @category Kernel
 * @package  OCA\Hermiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface ApprovalServiceInterface {

	/**
	 * Approve a pending Approval and execute the gated run.
	 *
	 * Transitions the Approval to `approved` (decidedBy/decidedAt), audits the
	 * decision, then resumes the gated run matching `sourceType`: a Schedule via
	 * `ScheduleService::runNow()` (the original path), a flow-triggered agent run
	 * via `FlowAgentRunService::run()`, or a webhook-triggered agent run via
	 * `WebhookAgentRunService::run()` — all three with the approval gate bypassed
	 * for this authorised occurrence, and none loops back into another pending
	 * Approval. A non-pending Approval is a no-op (no run).
	 *
	 * @param ObjectEntity $approval The pending approval to authorise.
	 * @param string $deciderUid The reviewer/admin making the decision.
	 *
	 * @return array{status:string, ran:bool} The resulting status and whether a run fired.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#4-approve-deny-endpoints-reviewer-admin-guarded
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#3-approvalservice-generalisation-sourcetype-flow
	 * @spec openspec/changes/archive/2026-07-12-agent-webhook-trigger/tasks.md#task-5-approvalservice-sourcetype-webhook-generalisation
	 */
	public function approve(ObjectEntity $approval, string $deciderUid): array;

	/**
	 * Deny a pending Approval — the gated run never executes.
	 *
	 * Transitions the Approval to `denied` (decidedBy/decidedAt/reason) and audits the
	 * decision (reason redacted before the append-only write). A non-pending Approval
	 * is a no-op.
	 *
	 * @param ObjectEntity $approval The pending approval to deny.
	 * @param string $deciderUid The reviewer/admin making the decision.
	 * @param string|null $reason Optional free-text denial reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#4-approve-deny-endpoints-reviewer-admin-guarded
	 */
	public function deny(ObjectEntity $approval, string $deciderUid, ?string $reason): void;

	/**
	 * Apply an approval: transition, audit, release the mirror, resume the run.
	 *
	 * The one decision applier for approving. approve() completes the mirror
	 * task and lets OpenRegister's terminal event reach this method; it calls
	 * it directly only for an Approval without a mirror or a refused completion.
	 *
	 * @param ObjectEntity $approval   The pending approval.
	 * @param string       $deciderUid The reviewer who decided.
	 *
	 * @return array{status:string, ran:bool} The resulting status and whether a run fired.
	 *
	 * @spec openspec/changes/archive/2026-11-29-approval-task-convergence/tasks.md#phase-3-thin-delegate-staged
	 */
	public function applyApproval(ObjectEntity $approval, string $deciderUid): array;

	/**
	 * Apply a denial: transition, audit, release the mirror.
	 *
	 * The one decision applier for denying, the counterpart of applyApproval().
	 *
	 * @param ObjectEntity $approval   The pending approval.
	 * @param string       $deciderUid The reviewer who decided.
	 * @param string|null  $reason     Optional free-text denial reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-approval-task-convergence/tasks.md#phase-3-thin-delegate-staged
	 */
	public function applyDenial(ObjectEntity $approval, string $deciderUid, ?string $reason): void;

	/**
	 * Load an Approval object by UUID without RBAC (the caller applies the guard).
	 *
	 * The Approval is owned by the schedule owner, but the decider is the reviewer —
	 * a different user — so an RBAC read would hide it. It is loaded RBAC-off and the
	 * caller MUST authorise via ApprovalInbox::isReviewer() before acting (IDOR guard).
	 *
	 * @param string $uuid The Approval object UUID.
	 *
	 * @return ObjectEntity|null The approval, or null when absent.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#4-approve-deny-endpoints-reviewer-admin-guarded
	 */
	public function loadApproval(string $uuid): ?ObjectEntity;

	/**
	 * Answer a pending question Approval and dispatch its run again with the answer.
	 *
	 * @param ObjectEntity $approval The pending question Approval.
	 * @param string $deciderUid The reviewer answering.
	 * @param string $answer The chosen or typed answer.
	 *
	 * @return array{status: string, ran: bool} The resulting status and whether the run was dispatched.
	 *
	 * @throws \InvalidArgumentException When it is not a pending question or the answer is refused.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-question-in-an-unattended-run-goes-to-the-reviewer-and-the-run-continues-with-the-answer-req-askhold-002
	 */
	public function answerQuestion(ObjectEntity $approval, string $deciderUid, string $answer): array;

	/**
	 * Release a held draft as written or with edits to its editable fields.
	 *
	 * @param ObjectEntity $approval The pending draft Approval.
	 * @param string $deciderUid The reviewer releasing it.
	 * @param array<string, mixed> $edits The edited fields.
	 *
	 * @return array{status: string, ran: bool} The resulting status and whether it was sent.
	 *
	 * @throws \OCA\Hermiq\Service\Approval\DraftEditRefused When a field that may not be edited is changed.
	 * @throws \InvalidArgumentException When it is not a pending draft.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	public function releaseDraft(ObjectEntity $approval, string $deciderUid, array $edits = []): array;

	/**
	 * Widen an approved computer action to the actions on its machine for its
	 * run, for fifteen minutes from now; null when the approval cannot carry that.
	 *
	 * @param ObjectEntity       $approval   The approved computer-action approval.
	 * @param string             $deciderUid The reviewer.
	 * @param \DateTimeImmutable|null $now   The moment of the decision; now when null.
	 *
	 * @return array{uuid: string, expiresAt: string}|null
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003
	 */
	public function preauthoriseComputerRun(ObjectEntity $approval, string $deciderUid, ?\DateTimeImmutable $now = null): ?array;

	/**
	 * Return the pending draft Approval of a held message tool call, creating it once.
	 *
	 * @param string $agentId The agent that called the tool.
	 * @param string $toolId The tool id, e.g. `hermiq.sendMail`.
	 * @param array<string, mixed> $arguments The tool arguments.
	 * @param list<string> $editable The arguments a reviewer may edit.
	 *
	 * @return ObjectEntity The pending draft Approval.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	public function ensurePendingToolDraft(
		string $agentId,
		string $toolId,
		array $arguments,
		array $editable
	): ObjectEntity;
}//end interface
