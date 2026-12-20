<?php

/**
 * Hermiq: Queues the capture of a failed evaluation case.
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

use OCA\Hermiq\BackgroundJob\SkillLearningsCaptureJob;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Queues the capture of a failed evaluation case.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalFailCapture {

	/**
	 * Constructor.
	 *
	 * @param IJobList $jobList Injected.
	 * @param LoggerInterface $logger Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Skill-learnings design.md Decision 8 PRODUCER: for every FAILING case of a
	 * COMPLETED eval run that actually exercised skills, enqueue the post-run
	 * learnings capture job carrying the failed-eval marker
	 * `<evalRunUuid>#<caseIndex>` — the promotion pass promotes a candidate with
	 * this marker regardless of confirmation count ("explains a failed eval case").
	 *
	 * Deliberately NEVER called from `runDraftComparison()` (its `draft-comparison`
	 * status would be filtered here anyway): a draft's transient content must never
	 * write learnings. Runs AFTER the audit write (the capture job reads the trace
	 * from that entry via `context.runId`), and mirrors
	 * `ScheduleService::enqueueLearningsCapture()`'s hard non-fatal contract — an
	 * enqueue failure is logged and swallowed, never failing the eval run.
	 *
	 * The capture pass is idempotent per (skill, runId): with several failing
	 * cases the first executed job captures and stamps the run id, later jobs
	 * no-op — one marker per run's candidates, exactly what promotion needs.
	 *
	 * @param RecordedEvalRun $recorded The persisted run: its final status, (with-half)
	 *                                  case results, exposed skills, agent and
	 *                                  organisation (budget scope).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-failure-isolated-from-the-run
	 */
	public function enqueueEvalFailCaptures(RecordedEvalRun $recorded): void {
		if ($recorded->status !== 'completed' || $recorded->skillsUsed === []) {
			return;
		}

		foreach ($recorded->results as $result) {
			// Entries are built in-process by executeCase(), so the shape is
			// guaranteed — only the pass/fail verdict needs checking.
			if (($result['passed'] ?? null) === false) {
				$this->enqueueEvalFailCapture(recorded: $recorded, caseIndex: (int)($result['caseIndex'] ?? 0));
			}
		}

	}//end enqueueEvalFailCaptures()

	/**
	 * Enqueue the learnings capture job for one failing case; a failure is logged
	 * and swallowed.
	 *
	 * @param RecordedEvalRun $recorded  The persisted run.
	 * @param int             $caseIndex The failing case's index.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-failure-isolated-from-the-run
	 */
	private function enqueueEvalFailCapture(RecordedEvalRun $recorded, int $caseIndex): void {
		try {
			$this->jobList->add(SkillLearningsCaptureJob::class, $this->evalFailCaptureArgument(recorded: $recorded, caseIndex: $caseIndex));
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not enqueue eval-fail learnings capture for run %s: %s',
					(string)$recorded->evalRun->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
		}

	}//end enqueueEvalFailCapture()

	/**
	 * The capture job's argument for one failing case.
	 *
	 * @param RecordedEvalRun $recorded  The persisted run.
	 * @param int             $caseIndex The failing case's index.
	 *
	 * @return array<string, mixed>
	 */
	private function evalFailCaptureArgument(RecordedEvalRun $recorded, int $caseIndex): array {
		$evalRunUuid = (string)$recorded->evalRun->getUuid();

		return [
			'runId' => $evalRunUuid,
			// The trace anchor: the audit entry lives ON the EvalRun
			// object (same lookup shape a Schedule's runs use).
			'scheduleUuid' => $evalRunUuid,
			'agentId' => $recorded->agentId,
			'skillIds' => $recorded->skillsUsed,
			'organisation' => $recorded->organisation,
			'evalFail' => $evalRunUuid . '#' . $caseIndex,
		];

	}//end evalFailCaptureArgument()
}//end class
