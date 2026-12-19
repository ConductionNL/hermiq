<?php

/**
 * Hermiq EvalHalves.
 *
 * Runs the with and without halves of an eval run.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Halves of an eval run: the active context and its baselines.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
final class EvalHalves {

	/**
	 * Baseline attribution mode: ONE without-half detaching all linked skills
	 * together — joint delta, ~2× cost (the default, also when unset).
	 *
	 * @var string
	 */
	private const MODE_JOINT = 'joint';

	/**
	 * Baseline attribution mode: one without-half PER linked skill — true
	 * per-skill marginals at (N+1)× token cost per paired run.
	 *
	 * @var string
	 */
	private const MODE_PER_SKILL = 'per-skill';

	/**
	 * Constructor.
	 *
	 * @param EvalCaseRunner $caseRunner Runs one half's cases.
	 */
	public function __construct(
		private readonly EvalCaseRunner $caseRunner,
	) {
	}//end __construct()

	/**
	 * Runs one half of a run (a paired half, a draft-comparison half or the
	 * whole plain run) at the given skill set.
	 *
	 * @param array<string, mixed>    $run      The run context; its `usage` and
	 *                                          `skillsUsed` accumulate in place.
	 * @param array<int, string>|null $skillSet The per-run skill-set override (null =
	 *                                          the plain path: stored installs).
	 *
	 * @return array{results: array<int,array<string,mixed>>, passRate: float, hadInfraError: bool}
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function runContextHalf(array &$run, ?array $skillSet): array {
		$caseRun = $this->caseRunFor(run: $run);
		$half = $this->caseRunner->runHalf(run: $caseRun, skillSetOverride: $skillSet);
		$run['usage'] = $caseRun->usage;
		$run['skillsUsed'] = $caseRun->skillsUsed;

		return $half;
	}//end runContextHalf()

	/**
	 * The case execution of a run context (paired run or draft comparison), carrying
	 * the usage and exposed skills accumulated so far.
	 *
	 * @param array<string,mixed> $run The run context: cases, owner, agentId,
	 *                                 organisation and, optionally, usage and skillsUsed.
	 *
	 * @return EvalCaseRun
	 */
	private function caseRunFor(array $run): EvalCaseRun {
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
	 * Runs the WITH half and the WITHOUT half(s) of a paired run, sequentially.
	 *
	 * WITHOUT halves use per-run, in-memory overrides ONLY; never a stored write.
	 * Every half's usage and exposed skills accumulate on `$run`.
	 *
	 * @param array<string, mixed> $run The paired-run context (see executePairedRun()).
	 *
	 * @return array{with: array, hadInfraError: bool, baselineResults: ?array, baselinePassRate: ?float, skillResults: array<int, array<string, mixed>>}
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-a-paired-baseline-run-executes-with-and-without-halves-per-evalbaselinemode
	 */
	public function runPairedHalves(array &$run): array {
		$withHalf = $this->runContextHalf(run: $run, skillSet: $run['withSet']);
		$halves = [
			'with' => $withHalf,
			'hadInfraError' => $withHalf['hadInfraError'],
			'baselineResults' => null,
			'baselinePassRate' => null,
			'skillResults' => [],
		];

		if ($run['mode'] === self::MODE_PER_SKILL) {
			return $this->perSkillHalves(run: $run, halves: $halves);
		}

		return $this->jointHalf(run: $run, halves: $halves);
	}//end runPairedHalves()

	/**
	 * Per-skill mode: one WITHOUT half per linked skill at with-set ∖ {skill}, each
	 * entry carrying its own marginal and that half's case results.
	 *
	 * @param array<string, mixed> $run The paired-run context.
	 * @param array<string, mixed> $halves The halves so far (see runPairedHalves()).
	 *
	 * @return array<string, mixed>
	 */
	private function perSkillHalves(array &$run, array $halves): array {
		$passRate = $halves['with']['passRate'];
		foreach ($run['linked'] as $skillId) {
			$withoutHalf = $this->runContextHalf(run: $run, skillSet: array_values(array_diff($run['withSet'], [$skillId])));
			if ($withoutHalf['hadInfraError'] === true) {
				$halves['hadInfraError'] = true;
			}

			$halves['skillResults'][] = $this->skillResult(
				skillId: $skillId,
				pair: ['with' => $passRate, 'without' => $withoutHalf['passRate']]
			) + ['baselineResults' => $withoutHalf['results']];
		}

		return $halves;
	}//end perSkillHalves()

	/**
	 * Joint mode: ONE WITHOUT half at installed ∖ linked. Every entry carries the
	 * SAME numbers: the delta is the joint contribution of the linked set, shared,
	 * never split.
	 *
	 * @param array<string, mixed> $run The paired-run context.
	 * @param array<string, mixed> $halves The halves so far (see runPairedHalves()).
	 *
	 * @return array<string, mixed>
	 */
	private function jointHalf(array &$run, array $halves): array {
		$withoutHalf = $this->runContextHalf(run: $run, skillSet: array_values(array_diff($run['installed'], $run['linked'])));
		$pair = ['with' => $halves['with']['passRate'], 'without' => $withoutHalf['passRate']];
		if ($withoutHalf['hadInfraError'] === true) {
			$halves['hadInfraError'] = true;
		}

		$halves['baselineResults'] = $withoutHalf['results'];
		$halves['baselinePassRate'] = $withoutHalf['passRate'];
		foreach ($run['linked'] as $skillId) {
			$halves['skillResults'][] = $this->skillResult(skillId: $skillId, pair: $pair);
		}

		return $halves;
	}//end jointHalf()

	/**
	 * One skill's paired result: its pass rates with and without it, and the delta between them.
	 *
	 * @param string                           $skillId The skill.
	 * @param array{with: mixed, without: mixed} $pair    The pass rate with and without it.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	private function skillResult(string $skillId, array $pair): array {
		return [
			'skillId' => $skillId,
			'passRateWith' => $pair['with'],
			'passRateWithout' => $pair['without'],
			'baselineDelta' => ($pair['with'] - $pair['without']),
		];
	}//end skillResult()

	/**
	 * The paired-mode fields the EvalRun carries: the attribution mode, the
	 * per-skill results and, in joint mode, the without-half's results.
	 *
	 * @param array<string, mixed> $run The paired-run context.
	 * @param array<string, mixed> $halves The executed halves (see runPairedHalves()).
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-evals/spec.md
	 */
	public function pairedFields(array $run, array $halves): array {
		$paired = [
			'baselineMode' => true,
			'attributionMode' => $run['mode'],
			'skillResults' => $halves['skillResults'],
		];
		if ($run['mode'] === self::MODE_JOINT) {
			$paired['baselineResults'] = $halves['baselineResults'];
			$paired['baselinePassRate'] = $halves['baselinePassRate'];
		}

		return $paired;
	}//end pairedFields()
}//end class
