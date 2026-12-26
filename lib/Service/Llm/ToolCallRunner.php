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
	 * Tool calls run so far in this turn.
	 *
	 * @var integer
	 */
	private int $executed = 0;

	/**
	 * Constructor.
	 *
	 * @param callable $toolExecutor Runs one tool.
	 * @param integer  $cap          The tool-call cap of the turn.
	 */
	public function __construct(
		private readonly mixed $toolExecutor,
		private readonly int $cap,
	) {
	}//end __construct()

	/**
	 * Whether the turn has run as many tool calls as its cap allows.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	public function exhausted(): bool {
		return $this->executed >= $this->cap;
	}//end exhausted()

	/**
	 * Run each requested tool through the governed executor, up to the cap.
	 *
	 * @param list<array{id: string, name: string, args: array<string, mixed>}> $toolCalls The calls.
	 *
	 * @return list<array{tool_call_id: string, name: string, content: string}> The results.
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
	 */
	public function run(array $toolCalls): array {
		$results = [];
		foreach ($toolCalls as $toolCall) {
			$result = '{"isError":true,"result":{"error":"Tool call limit reached for this turn"}}';
			if ($this->exhausted() === false) {
				$result = (string)($this->toolExecutor)($toolCall['name'], $toolCall['args']);
				$this->executed++;
			}

			$results[] = ['tool_call_id' => $toolCall['id'], 'name' => $toolCall['name'], 'content' => $result];
		}

		return $results;
	}//end run()
}//end class
