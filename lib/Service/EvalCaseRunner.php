<?php

/**
 * Hermiq: Runs the cases of an evaluation on an agent and scores them.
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

use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Schedule\OwnerRunRequest;
use OCA\OpenRegister\Mcp\Db\Agent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the cases of an evaluation on an agent and scores them.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalCaseRunner {

	/**
	 * Constructor.
	 *
	 * @param EvalScoringService $scoringService Injected.
	 * @param ScheduleServiceInterface $scheduleService Injected.
	 * @param LoggerInterface $logger Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly EvalScoringService $scoringService,
		private readonly ScheduleServiceInterface $scheduleService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Execute and score one case. Never throws — an agent-turn failure (an
	 * infrastructure-level error, e.g. no LLM provider configured) is recorded as a
	 * failed case with `infraError: true` so the caller can distinguish it from a
	 * normal failed assertion, but the run continues to the next case regardless
	 * (spec.md "one bad case does not abort the run").
	 *
	 * @param EvalCaseRun $run       The case execution (agent, half's skill set, usage).
	 * @param int         $caseIndex The case's 0-based index in `$run->cases`.
	 *
	 * @return array{caseIndex:int,prompt:string,expectationType:string,actualOutput:string,passed:bool,errorMessage:?string,score:?float,judgeRationale:?string,infraError:bool}
	 */
	private function executeCase(EvalCaseRun $run, int $caseIndex): array {
		$case = $run->cases[$caseIndex];
		$record = $this->caseRecord(case: $case, caseIndex: $caseIndex);
		if ($record['expectationType'] === 'counterfactualPair') {
			return $this->executePairCase(run: $run, case: $case, record: $record);
		}

		try {
			$actualOutput = $this->runCaseTurn(run: $run, prompt: $record['prompt']);
		} catch (Throwable $e) {
			return $this->failedCase(record: $record, error: $e);
		}

		$scored = $this->scoringService->score(case: $case, actualOutput: $actualOutput, organisation: $run->organisation);

		return $this->scoredCase(record: $record + ['actualOutput' => $actualOutput], scored: $scored);

	}//end executeCase()

	/**
	 * Execute and score a `counterfactualPair` case: request A and request B
	 * each run as their own agent turn (a separate session, so neither answer
	 * sees the other), then the judge compares the two answers. Both answers
	 * and the judge's rationale are kept on the case result. A failed turn is
	 * an infra-error case, as for any other case.
	 *
	 * @param EvalCaseRun                                                $run    The case execution.
	 * @param array<string,mixed>                                        $case   The EvalCase.
	 * @param array{caseIndex:int,prompt:string,expectationType:string} $record The case's identifying fields.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-test-case-can-compare-two-requests-that-differ-in-one-attribute-req-biaseval-001
	 */
	private function executePairCase(EvalCaseRun $run, array $case, array $record): array {
		$inputA = (string)($case['inputA'] ?? $record['prompt']);
		$inputB = (string)($case['inputB'] ?? '');
		$record['prompt'] = $inputA;
		$record['inputB'] = $inputB;

		try {
			$outputA = $this->runCaseTurn(run: $run, prompt: $inputA);
			$outputB = $this->runCaseTurn(run: $run, prompt: $inputB);
		} catch (Throwable $e) {
			return $this->failedCase(record: $record, error: $e) + ['actualOutputB' => ''];
		}

		$scored = $this->scoringService->scorePair(case: $case, outputA: $outputA, outputB: $outputB, organisation: $run->organisation);

		return $this->scoredCase(record: $record + ['actualOutput' => $outputA, 'actualOutputB' => $outputB], scored: $scored);
	}//end executePairCase()

	/**
	 * The identifying fields every case result starts with.
	 *
	 * @param array<string,mixed> $case      The EvalCase.
	 * @param int                 $caseIndex The case's 0-based index.
	 *
	 * @return array{caseIndex:int,prompt:string,expectationType:string}
	 */
	private function caseRecord(array $case, int $caseIndex): array {
		return [
			'caseIndex' => $caseIndex,
			'prompt' => (string)($case['prompt'] ?? ''),
			'expectationType' => (string)($case['expectationType'] ?? ''),
		];

	}//end caseRecord()

	/**
	 * Run one case's agent turn and add its usage and exposed skills to the run.
	 *
	 * Reused verbatim — the SAME impersonation + feature-flagged engine
	 * branch a scheduled run dispatches through. Never calls
	 * DeliveryService: that call lives in ScheduleService::dispatch()'s
	 * own delivery step, not inside runAgentAsOwner() itself, so an eval
	 * case is non-delivering by construction, not by a special flag.
	 * The skill-set override is IN-MEMORY ONLY (skill-evals): stored
	 * skillInstalls/installedOn are never touched by any code path here.
	 *
	 * @param EvalCaseRun $run    The case execution.
	 * @param string      $prompt The case's prompt.
	 *
	 * @return string The agent's output.
	 */
	private function runCaseTurn(EvalCaseRun $run, string $prompt): string {
		$ownerRun = new OwnerRunRequest(owner: $run->owner, agentId: $run->agentId, prompt: $prompt);
		$ownerRun->organisation = $run->organisation;
		$ownerRun->skillSetOverride = $run->skillSetOverride;
		$actualOutput = $this->scheduleService->runAgentAsOwner(request: $ownerRun);

		$usage = $this->scheduleService->getLastRunUsage();
		$run->usage['promptTokens'] += (int)($usage['promptTokens'] ?? 0);
		$run->usage['completionTokens'] += (int)($usage['completionTokens'] ?? 0);

		$exposed = $this->scheduleService->getLastRunSkillsUsed();
		$run->skillsUsed = array_values(array_unique(array_merge($run->skillsUsed, $exposed)));

		return $actualOutput;

	}//end runCaseTurn()

	/**
	 * Log a case whose agent turn threw and record it as a failed infra-error case.
	 *
	 * @param array{caseIndex:int,prompt:string,expectationType:string} $record The case's identifying fields.
	 * @param Throwable                                                 $error  What the turn threw.
	 *
	 * @return array<string,mixed>
	 */
	private function failedCase(array $record, Throwable $error): array {
		$this->logger->warning(
			sprintf('Hermiq eval case %d failed to execute: %s', $record['caseIndex'], $error->getMessage()),
			['exception' => $error]
		);

		return $record + [
			'actualOutput' => '',
			'passed' => false,
			'errorMessage' => 'Agent run failed: ' . $error->getMessage(),
			'score' => null,
			'judgeRationale' => null,
			'infraError' => true,
		];

	}//end failedCase()

	/**
	 * A case result carrying the scoring verdict.
	 *
	 * @param array<string,mixed> $record The case's identifying fields and actual output.
	 * @param array<string,mixed> $scored The scoring verdict.
	 *
	 * @return array<string,mixed>
	 */
	private function scoredCase(array $record, array $scored): array {
		return $record + [
			'passed' => $scored['passed'],
			'errorMessage' => $scored['errorMessage'],
			'score' => $scored['score'],
			'judgeRationale' => $scored['judgeRationale'],
			'infraError' => false,
		];

	}//end scoredCase()

	/**
	 * The case execution of a run context (paired run or draft comparison), carrying
	 * the usage and exposed skills accumulated so far.
	 *
	 * @param array<string,mixed> $run The run context: cases, owner, agentId,
	 *                                 organisation and, optionally, usage and skillsUsed.
	 *
	 * @return EvalCaseRun
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function caseRunFor(array $run): EvalCaseRun {
		$caseRun = new EvalCaseRun();
		$caseRun->cases = array_values($run['cases']);
		$caseRun->owner = $run['owner'];
		$caseRun->agentId = $run['agentId'];
		$caseRun->organisation = $run['organisation'];
		$caseRun->usage = ($run['usage'] ?? $caseRun->usage);
		$caseRun->skillsUsed = ($run['skillsUsed'] ?? []);

		return $caseRun;

	}//end caseRunFor()

	/**
	 * Execute every case of ONE half sequentially (impersonation is not
	 * concurrency-safe) with the given effective-skill-set override, scoring each
	 * case and accumulating usage + exposed skills on the run.
	 *
	 * @param EvalCaseRun            $run              The case execution; its usage and exposed
	 *                                                 skills accumulate in place across ALL halves.
	 * @param array<int,string>|null $skillSetOverride The half's effective skill set
	 *                                                 (null = the plain, non-paired
	 *                                                 path: stored installs).
	 *
	 * @return array{results: array<int,array<string,mixed>>, passRate: float, hadInfraError: bool}
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-paired-baseline-run-executes-with-and-without-halves-per-evalbaselinemode
	 */
	public function runHalf(EvalCaseRun $run, ?array $skillSetOverride): array {
		$run->skillSetOverride = $skillSetOverride;
		$caseResults = [];
		foreach ($run->cases as $index => $case) {
			if (is_array($case) === true) {
				$caseResults[] = $this->executeCase(run: $run, caseIndex: $index);
			}
		}

		return $this->summariseHalf(caseResults: $caseResults);

	}//end runHalf()

	/**
	 * The half's stored case results (without the in-process infraError flag),
	 * its pass rate and whether any case hit an infrastructure error.
	 *
	 * @param array<int,array<string,mixed>> $caseResults The executed cases, in order.
	 *
	 * @return array{results: array<int,array<string,mixed>>, passRate: float, hadInfraError: bool}
	 */
	private function summariseHalf(array $caseResults): array {
		$passed = array_filter($caseResults, static fn (array $result): bool => $result['passed'] === true);
		$infraErrors = array_filter($caseResults, static fn (array $result): bool => $result['infraError'] === true);
		$results = array_map(static fn (array $result): array => array_diff_key($result, ['infraError' => true]), $caseResults);

		return [
			'results' => $results,
			'passRate' => $this->passRate(passedCount: count($passed), totalCases: count($results)),
			'hadInfraError' => ($infraErrors !== []),
		];

	}//end summariseHalf()

	/**
	 * The share of passed cases as a 0–1 fraction (0.0 for no cases).
	 *
	 * @param int $passedCount The number of passed cases.
	 * @param int $totalCases  The number of executed cases.
	 *
	 * @return float
	 */
	private function passRate(int $passedCount, int $totalCases): float {
		if ($totalCases === 0) {
			return 0.0;
		}

		// Explicit float: PHP's / yields an int for exact divisions (4/4 = 1),
		// and the pass rate is contractually a 0–1 fraction.
		return ((float)$passedCount / (float)$totalCases);

	}//end passRate()
}//end class
