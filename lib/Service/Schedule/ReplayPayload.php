<?php

/**
 * Hermiq ReplayPayload
 *
 * Builds the response payload of a run replay.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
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
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use RuntimeException;

/**
 * Shapes the original/replay/diff payload a replay returns.
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
 */
final class ReplayPayload {

	/**
	 * The prompt the original run recorded.
	 *
	 * @param array<string, mixed> $originalTrace The original run's trace.
	 *
	 * @return string The recorded prompt.
	 *
	 * @throws RuntimeException When the run was recorded before replay support shipped.
	 *
	  * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
	 */
	public function originalPrompt(array $originalTrace): string {
		$prompt = ($originalTrace['prompt'] ?? null);
		if (is_string($prompt) === false || $prompt === '') {
			throw new RuntimeException('This run is not available for replay — it was recorded before replay support shipped.');
		}

		return $prompt;

	}//end originalPrompt()

	/**
	 * Build the payload comparing the original run with its replay.
	 *
	 * @param string               $status        Replay status (ok or error).
	 * @param string               $scheduleId    UUID of the schedule.
	 * @param string               $runId         Id of the replayed run.
	 * @param array<string, mixed> $originalTrace The original run's trace.
	 * @param array<int, mixed>    $replaySteps   Steps the replay recorded.
	 * @param string               $replaySummary Redacted replay summary.
	 * @param array<string, mixed> $diff          Diff of original against replay.
	 *
	 * @return array<string, mixed> The replay response payload.
	 *
	  * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
	 */
	public function build(
		string $status,
		string $scheduleId,
		string $runId,
		array $originalTrace,
		array $replaySteps,
		string $replaySummary,
		array $diff
	): array {
		return [
			'status' => $status,
			'scheduleId' => $scheduleId,
			'replayOf' => $runId,
			'original' => [
				'status' => ($originalTrace['status'] ?? null),
				'steps' => ($originalTrace['steps'] ?? []),
				'summary' => ($originalTrace['summary'] ?? null),
			],
			'replay' => [
				'status' => $status,
				'steps' => $replaySteps,
				'summary' => $replaySummary,
			],
			'diff' => $diff,
		];

	}//end build()
}//end class
