<?php

/**
 * Hermiq TurnEnvelopeParts.
 *
 * The parts of a chat turn's result envelope that follow from the finished turn
 * alone: the timings as the client shows them, the record of how the answer came
 * about, and whether a tool was used. Engine composes them into the envelope.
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
 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * Helpers for the turn envelope that read nothing but their arguments.
 *
 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
 */
final class TurnEnvelopeParts {
	/**
	 * The turn's timings as the client shows them, in seconds, with their total.
	 *
	 * @param array<string, float> $timings The context, history and llm timings.
	 *
	 * @return array<string, string>
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	public function timings(array $timings): array {
		$totalTime = ($timings['context'] + $timings['history'] + $timings['llm']);

		return [
			'context' => (string) round($timings['context'], 2) . 's',
			'history' => (string) round($timings['history'], 3) . 's',
			'llm' => (string) round($timings['llm'], 2) . 's',
			'total' => (string) round($totalTime, 2) . 's',
		];

	}//end timings()

	/**
	 * How the answer came about: provenance, reasoning, context usage, scope and skills.
	 *
	 * @param array<string, mixed> $turn The finished turn.
	 *
	 * @return array<string, mixed>
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	public function answerRecord(array $turn): array {
		return [
			// Chat-how-an-answer-came-about: the record stored on the answer.
			'provenance' => $turn['provenance'],
			// D3: the reasoning as stored on the answer, or null, and whether it was withheld.
			'reasoning' => $turn['reasoning'],
			'reasoningWithheld' => $turn['reasoningWithheld'],
			// D4: the tokens the session uses, the model's window when declared, and
			// whether the count is an estimate.
			'contextUsage' => $turn['contextUsage'],
			// Memory-retrieval-scope D5: the scope the answer was given.
			'retrievalScope' => $turn['retrievalScope'],
			// Skill-evals: the skill uuids actually exposed to this run's context,
			// recorded on the run's audit entry for ALL runs.
			'skillsUsed' => $turn['skillsUsed'],
		];

	}//end answerRecord()

	/**
	 * Whether the turn's provenance records a tool step.
	 *
	 * @param array<string, mixed> $turn The finished turn.
	 *
	 * @return bool
	 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
	 */
	public function usedTools(array $turn): bool {
		foreach ((array)($turn['provenance']['steps'] ?? []) as $step) {
			if (is_array($step) === true && ($step['type'] ?? '') === 'tool') {
				return true;
			}
		}

		return false;

	}//end usedTools()
}//end class
