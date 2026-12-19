<?php

/**
 * Hermiq: The budget checks that gate an evaluation run.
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

use OCA\Hermiq\Kernel\Contracts\BudgetHardCapInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The budget checks that gate an evaluation run.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalGate {

	/**
	 * Constructor.
	 *
	 * @param BudgetHardCapInterface $budgetService Injected.
	 * @param ScheduleServiceInterface $scheduleService Injected.
	 * @param LoggerInterface $logger Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly BudgetHardCapInterface $budgetService,
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Deliver the budget soft-threshold warnings; a failure is logged, never fatal.
	 *
	 * @param EvalRunTrigger $trigger The triggered run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function checkBudgetWarnings(EvalRunTrigger $trigger): void {
		try {
			$this->budgetService->checkAndDeliverWarnings(organisation: $trigger->organisation, agentId: $trigger->agentId);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq eval-run budget soft-threshold check failed: ' . $e->getMessage(),
				['exception' => $e]
			);
		}

	}//end checkBudgetWarnings()

	/**
	 * The status a gate blocks the run with, or null when the run may execute.
	 *
	 * GATE 1 — KILL-SWITCH (highest priority, exactly like ScheduleService::dispatch()).
	 * GATE 2 — BUDGET HARD CAP (cost-guardrails), after the unconditional, never-fatal
	 * soft-threshold check, mirroring ScheduleService::dispatch().
	 *
	 * @param EvalRunTrigger $trigger The triggered run.
	 *
	 * @return string|null blocked_killswitch|blocked_budget, or null.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function gateBlockedStatus(EvalRunTrigger $trigger): ?string {
		$organisation = $trigger->organisation;
		if ($organisation !== '' && $this->scheduleService->isOrganisationEngaged(organisation: $organisation) === true) {
			return 'blocked_killswitch';
		}

		$this->checkBudgetWarnings(trigger: $trigger);
		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $trigger->agentId) === true) {
			return 'blocked_budget';
		}

		return null;

	}//end gateBlockedStatus()

	/**
	 * The status the kill-switch or the budget hard cap blocks a draft comparison
	 * with (no soft-threshold check), or null when neither blocks.
	 *
	 * @param EvalRunTrigger $trigger The triggered comparison.
	 *
	 * @return string|null blocked_killswitch|blocked_budget, or null.
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function draftComparisonGateStatus(EvalRunTrigger $trigger): ?string {
		$organisation = $trigger->organisation;
		if ($organisation !== '' && $this->scheduleService->isOrganisationEngaged(organisation: $organisation) === true) {
			return 'blocked_killswitch';
		}

		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $trigger->agentId) === true) {
			return 'blocked_budget';
		}

		return null;
	}//end draftComparisonGateStatus()
}//end class
