<?php

/**
 * Hermiq: Writes the audit trail entry of an evaluation run.
 *
 * Split out of EvalRunService, which keeps the order of one evaluation run.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes the audit trail entry of an evaluation run.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalRunAudit {

	/**
	 * The audit action written per run — the SAME action
	 * `BudgetService::loadScheduleUuidsForScope()` unions EvalRun UUIDs against, so
	 * eval spend rolls into the same budget total a Schedule's usage does.
	 *
	 * @var string
	 */
	private const RUN_ACTION = 'run';

	/**
	 * Constructor.
	 *
	 * @param AuditTrailMapper $auditTrailMapper Injected.
	 * @param LoggerInterface $logger Injected.
	 * @param RedactionService $redactionService Injected.
	 * @param SkillVersionService $skillVersionService Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly LoggerInterface $logger,
		private readonly RedactionService $redactionService,
		private readonly SkillVersionService $skillVersionService,
	) {
	}//end __construct()

	/**
	 * Write one redacted `action='run'` AuditTrail entry on the persisted EvalRun —
	 * mirrors `ScheduleService::writeRunAudit()`'s redaction-before-persist contract
	 * and `action` value, so `BudgetService::loadScheduleUuidsForScope()`'s widened
	 * scan counts this run's usage toward the same budget total a Schedule's does.
	 * Non-fatal: an audit-write failure never fails the eval run itself.
	 *
	 * @param RecordedEvalRun $recorded The persisted run: its status
	 *                                  (completed|failed|blocked_killswitch|blocked_budget),
	 *                                  pass rate, start time, usage (for a paired run, ALL
	 *                                  halves' usage in this ONE entry — same budgets, no
	 *                                  separate meter) and exposed skills.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function writeRunAudit(RecordedEvalRun $recorded): void {
		try {
			$this->auditTrailMapper->recordObjectEvent(event: $this->runAuditEvent(recorded: $recorded));
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq could not write eval-run audit for %s: %s', (string)$recorded->evalRun->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}

	}//end writeRunAudit()

	/**
	 * The redacted `action='run'` audit event on the persisted EvalRun.
	 *
	 * @param RecordedEvalRun $recorded The persisted run.
	 *
	 * @return ObjectAuditEvent
	 */
	private function runAuditEvent(RecordedEvalRun $recorded): ObjectAuditEvent {
		return new ObjectAuditEvent(
			object: $recorded->evalRun,
			action: self::RUN_ACTION,
			context: $this->runAuditContext(recorded: $recorded)
		);

	}//end runAuditEvent()

	/**
	 * The run audit entry's context.
	 *
	 * @param RecordedEvalRun $recorded The persisted run.
	 *
	 * @return array<string, mixed>
	 */
	private function runAuditContext(RecordedEvalRun $recorded): array {
		$summary = sprintf('Eval run %s — pass rate %.2f', $recorded->status, $recorded->passRate);

		return [
			'status' => $recorded->status,
			// Skill-learnings: the run's own identity INSIDE the context — the
			// capture pass's trace loader matches entries on `context.runId`
			// (an EvalRun's audit anchor object IS the run, so uuid = runId).
			'runId' => (string)$recorded->evalRun->getUuid(),
		] + $this->runTiming(startedAt: $recorded->startedAt) + [
			// Run-analytics/cost-guardrails: the SAME shape ScheduleService::writeRunAudit()
			// records, so BudgetService's existing `currentUsageTokens()` reader needs no
			// eval-specific branch.
			'usage' => $recorded->usage,
			// Skill-evals: which skill uuids the run(s) actually exposed — the same
			// key ScheduleService::writeRunAudit() records for scheduled runs.
			'skillsUsed' => $recorded->skillsUsed,
			// Skill-self-improvement: pin each exposed skill's version as of run
			// start (AuditTrail entry UUID) alongside the existing agent-version
			// pin. Never fatal — an unresolvable skill is simply absent.
			'skillVersions' => $this->skillVersionService->pinsFor(skillUuids: $recorded->skillsUsed, at: $recorded->startedAt),
			// REDACTION-BEFORE-PERSIST: mask secrets/PII before the append-only write
			// (ADR-004). The raw, unredacted per-case output only ever lives on the
			// EvalRun object itself (tenant/RBAC-scoped like any other Hermiq object).
			'summary' => $this->redactionService->redact($summary),
		];

	}//end runAuditContext()

	/**
	 * The run's start, end (now) and duration, as the audit context records them.
	 *
	 * @param DateTimeImmutable $startedAt When the run began.
	 *
	 * @return array{startedAt:string,endedAt:string,durationMs:int}
	 */
	private function runTiming(DateTimeImmutable $startedAt): array {
		$endedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		return [
			'startedAt' => $startedAt->format('c'),
			'endedAt' => $endedAt->format('c'),
			'durationMs' => (((int)$endedAt->format('U') - (int)$startedAt->format('U')) * 1000),
		];

	}//end runTiming()
}//end class
