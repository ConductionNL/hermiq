<?php

/**
 * Hermiq SkillConsolidationAudit
 *
 * The AuditTrail writes of skill consolidation: one entry per draft transition,
 * one per blocked consolidation attempt on the skill, and the consolidation
 * pass's estimated LLM usage as an `action='run'` entry. Split out of
 * SkillConsolidationService along its responsibilities. Every write is
 * non-fatal: a failure is logged and swallowed.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\SkillConsolidation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-state-transition-is-audited
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\SkillConsolidation;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Service\SkillConsolidationService;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The AuditTrail writes of skill consolidation.
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-state-transition-is-audited
 */
class SkillConsolidationAudit {

	/**
	 * Rough chars-per-token estimate for the consolidation pass's budget accounting
	 * (the SkillLearningsCaptureService convention).
	 *
	 * @var int
	 */
	private const CHARS_PER_TOKEN = 4;

	/**
	 * Constructor.
	 *
	 * @param AuditTrailMapper $auditTrailMapper OR audit write-path (one entry per transition).
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param TraceExportQueue|null $traceExportQueue Hands the finished run to trace export (observability-export-traces).
	 */
	public function __construct(
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly LoggerInterface $logger,
		private readonly ?TraceExportQueue $traceExportQueue = null,
	) {
	}//end __construct()

	/**
	 * Write one AuditTrail entry for a draft transition (run-audit-log seam): acting
	 * principal, timestamp, and gate evidence — never fatal.
	 *
	 * @param ObjectEntity $draft The draft the transition is about.
	 * @param array<string, mixed> $context The transition evidence.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-state-transition-is-audited
	 */
	public function draftTransition(ObjectEntity $draft, array $context): void {
		$this->writeTimestamped(
			object: $draft,
			context: $context,
			failure: 'Hermiq could not write draft transition audit for '
		);
	}//end draftTransition()

	/**
	 * Write one AuditTrail entry against the SKILL for a blocked consolidation
	 * attempt (kill-switch/budget) — the blocked attempt is auditable even though no
	 * draft object exists yet.
	 *
	 * @param ObjectEntity $skill The skill the attempt was for.
	 * @param array<string, mixed> $context The block evidence.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
	 */
	public function blockedAttempt(ObjectEntity $skill, array $context): void {
		$this->writeTimestamped(
			object: $skill,
			context: $context,
			failure: 'Hermiq could not write blocked-consolidation audit for skill '
		);
	}//end blockedAttempt()

	/**
	 * Record the consolidation pass's estimated LLM usage as an `action='run'`
	 * AuditTrail entry on the draft, so BudgetService's scope union sums it into the
	 * SAME per-org budget a scheduled run uses. Never fatal.
	 *
	 * @param ObjectEntity $draft The freshly-persisted draft.
	 * @param string $prompt The consolidation prompt (usage estimate input).
	 * @param string $response The LLM response (usage estimate input).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
	 */
	public function consolidationUsage(ObjectEntity $draft, string $prompt, string $response): void {
		try {
			$runContext = $this->consolidationRunContext(prompt: $prompt, response: $response);
			$this->auditTrailMapper->recordObjectEvent(
				event: new ObjectAuditEvent(
					object: $draft,
					action: 'run',
					context: $runContext
				)
			);
			$this->traceExportQueue?->enqueueRun(context: $runContext, trigger: 'skill');
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq could not record consolidation usage for draft '
				. ((string)$draft->getUuid()) . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}

	}//end consolidationUsage()

	/**
	 * The `run` audit context of a consolidation pass: its estimated token usage.
	 *
	 * @param string $prompt   The consolidation prompt.
	 * @param string $response The LLM response.
	 *
	 * @return array<string, mixed> The run context.
	 */
	private function consolidationRunContext(string $prompt, string $response): array {
		return [
			'status' => 'consolidation',
			'usage' => [
				'promptTokens' => (int)ceil(strlen($prompt) / self::CHARS_PER_TOKEN),
				'completionTokens' => (int)ceil(strlen($response) / self::CHARS_PER_TOKEN),
			],
			'summary' => 'Skill consolidation LLM pass (skill-self-improvement).',
		];
	}//end consolidationRunContext()

	/**
	 * Write one `skill-draft` entry stamped with the current UTC time — never fatal.
	 *
	 * @param ObjectEntity $object The draft or skill the entry is written on.
	 * @param array<string, mixed> $context The entry's evidence.
	 * @param string $failure The log message prefix when the write fails.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-state-transition-is-audited
	 */
	private function writeTimestamped(ObjectEntity $object, array $context, string $failure): void {
		try {
			$context['at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');
			$this->auditTrailMapper->recordObjectEvent(
				event: new ObjectAuditEvent(
					object: $object,
					action: SkillConsolidationService::AUDIT_ACTION,
					context: $context
				)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				$failure . ((string)$object->getUuid()) . ': ' . $e->getMessage(),
				['exception' => $e]
			);
		}

	}//end writeTimestamped()
}//end class
