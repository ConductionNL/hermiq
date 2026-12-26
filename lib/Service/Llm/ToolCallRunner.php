<?php

/**
 * Hermiq ToolCallRunner.
 *
 * Runs the tool calls of one chat round through the governed executor, up to the turn's cap.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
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
 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

/**
 * Runs the tool calls a model asked for.
 *
 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
 */
class ToolCallRunner {

	/**
	 * Run each requested tool through the governed executor, up to the cap.
	 *
	 * @param list<array{id: string, name: string, args: array<string, mixed>}> $toolCalls The calls.
	 * @param callable $toolExecutor Runs one tool.
	 * @param integer $executed Tool calls run so far in this turn; increased per run.
	 * @param integer $cap The tool-call cap.
	 *
	 * @return list<array{tool_call_id: string, name: string, content: string}> The results.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	public function run(array $toolCalls, callable $toolExecutor, int &$executed, int $cap): array {
		$results = [];
		foreach ($toolCalls as $toolCall) {
			$result = '{"isError":true,"result":{"error":"Tool call limit reached for this turn"}}';
			if ($executed < $cap) {
				$result = (string)$toolExecutor($toolCall['name'], $toolCall['args']);
				$executed++;
			}

			$results[] = ['tool_call_id' => $toolCall['id'], 'name' => $toolCall['name'], 'content' => $result];
		}

		return $results;
	}//end run()
}//end class
