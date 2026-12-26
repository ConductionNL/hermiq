<?php

/**
 * Hermiq CaptureUsageRecorder
 *
 * Records the tokens one learnings capture spent on the originating run's Schedule.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\SkillLearnings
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
 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\SkillLearnings;

use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Records a learnings capture's token usage through the SAME audit-entry channel
 * `BudgetService::currentUsageTokens()` aggregates for runs.
 *
 * An `action='run'` entry on the originating run's Schedule, tagged
 * `runType: 'skill-capture'` and carrying the originating `runId`, so capture
 * cost counts against the SAME per-org/per-agent period windows with zero
 * BudgetService changes (design.md Decision 4). Non-fatal by contract.
 *
 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
 */
final class CaptureUsageRecorder {

	/**
	 * The OpenRegister register the Schedule lives in.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The schema of the Schedule the usage is recorded on.
	 *
	 * @var string
	 */
	private const SCHEDULE_SCHEMA = 'schedule';

	/**
	 * Constructor.
	 *
	 * @param ObjectService         $objectService    Reads the Schedule.
	 * @param AuditTrailMapper      $auditTrailMapper Writes the `action='run'` audit entry.
	 * @param LoggerInterface       $logger           Logs a gone Schedule and a failed write.
	 * @param TraceExportQueue|null $traceExportQueue Queues the run for trace export, when present.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly LoggerInterface $logger,
		private readonly ?TraceExportQueue $traceExportQueue = null,
	) {
	}//end __construct()

	/**
	 * Record a capture's usage; nothing when it spent nothing or has no Schedule.
	 *
	 * @param CaptureUsage $usage The tokens one learnings capture spent, and the run it spent them for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	public function record(CaptureUsage $usage): void {
		if ($usage->scheduleUuid === '' || ($usage->promptTokens + $usage->completionTokens) <= 0) {
			return;
		}

		try {
			$this->recordOnSchedule(usage: $usage);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq learnings capture could not record usage for run %s: %s', $usage->runId, $e->getMessage()),
				['exception' => $e]
			);
		}//end try

	}//end record()

	/**
	 * Record a capture's usage on its Schedule, and queue it for trace export.
	 *
	 * @param CaptureUsage $usage The tokens one learnings capture spent, and the run it spent them for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	private function recordOnSchedule(CaptureUsage $usage): void {
		$schedule = $this->scheduleOf(usage: $usage);
		if ($schedule === null) {
			return;
		}

		$runContext = $this->runContext(usage: $usage);
		$this->auditTrailMapper->recordObjectEvent(
			event: new ObjectAuditEvent(object: $schedule, action: 'run', context: $runContext)
		);
		$this->traceExportQueue?->enqueueRun(context: $runContext, trigger: 'skill');
	}//end recordOnSchedule()

	/**
	 * The Schedule a capture's usage is recorded on, or null (logged) when it is gone.
	 *
	 * @param CaptureUsage $usage The tokens one learnings capture spent, and the run it spent them for.
	 *
	 * @return ObjectEntity|null The Schedule, or null when it no longer exists
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	private function scheduleOf(CaptureUsage $usage): ?ObjectEntity {
		$schedule = $this->objectService->find(
			id: $usage->scheduleUuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEDULE_SCHEMA),
			_rbac: false,
			_multitenancy: false
		);
		if ($schedule === null) {
			$this->logger->info(
				sprintf('Hermiq learnings capture: schedule %s gone — capture usage for run %s not recorded.', $usage->scheduleUuid, $usage->runId)
			);
		}

		return $schedule;
	}//end scheduleOf()

	/**
	 * The `action='run'` audit context a capture's usage is recorded with.
	 *
	 * @param CaptureUsage $usage The tokens one learnings capture spent, and the run it spent them for.
	 *
	 * @return array<string,mixed> The run context, tagged `runType: 'skill-capture'`
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	private function runContext(CaptureUsage $usage): array {
		return [
			'status' => 'skill_capture',
			'runType' => 'skill-capture',
			'runId' => $usage->runId,
			'agentId' => $usage->agentId,
			'dryRun' => false,
			'usage' => [
				'promptTokens' => $usage->promptTokens,
				'completionTokens' => $usage->completionTokens,
			],
		];
	}//end runContext()
}//end class
