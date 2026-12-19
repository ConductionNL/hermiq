<?php

/**
 * Hermiq RunRecordRows.
 *
 * Reads the provider attempts, token counts and computer actions a run recorded
 * about itself, as a run row on the Runs page shows them. Only the named fields
 * leave the record; anything else a row or step carries is dropped.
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
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Shapes recorded run facts for the run row.
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */
final class RunRecordRows {

	/**
	 * The fields of a recorded computer action a run row shows (REQ-COMPUTER-004).
	 *
	 * @var list<string>
	 */
	private const COMPUTER_FIELDS = ['target', 'action', 'x', 'y', 'text', 'keys', 'approvalId', 'screenshot'];

	/**
	 * The token counts a run row carries from the run's recorded usage.
	 *
	 * @var array<int, string>
	 */
	private const USAGE_COUNTS = ['promptTokens', 'completionTokens', 'cacheReadTokens', 'cacheWriteTokens'];

	/**
	 * The provider attempts, the providers and models that were sent the prompt,
	 * and the token counts, as the run row carries them.
	 *
	 * Models-several-models-per-turn: each attempt at a provider, and every
	 * provider and model that was sent the prompt.
	 *
	 * @param array<string, mixed> $context The entry's recorded `changed` payload.
	 *
	 * @return array{providerAttempts: array<int, array<string, scalar>>, receivedBy: array<int, array<string, scalar>>, usage: array<string, int>}
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	public function recorded(array $context): array {
		return [
			'providerAttempts' => $this->labelRows(
				rows: ($context['providerAttempts'] ?? []),
				keys: ['provider', 'model', 'outcome', 'reason', 'durationMs']
			),
			'receivedBy'       => $this->labelRows(rows: ($context['providerDisclosure']['receivedBy'] ?? []), keys: ['provider', 'model']),
			'usage'            => $this->usage(context: $context),
		];
	}//end recorded()

	/**
	 * Rows of plain labels: each row keeps only the named scalar keys; anything else is dropped.
	 *
	 * @param mixed              $rows The recorded rows.
	 * @param array<int, string> $keys The keys to keep.
	 *
	 * @return array<int, array<string, scalar>>
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	private function labelRows(mixed $rows, array $keys): array {
		if (is_array($rows) === false) {
			return [];
		}

		$kept = [];
		foreach ($rows as $row) {
			if (is_array($row) === true) {
				$kept[] = array_filter(
					array_intersect_key($row, array_flip($keys)),
					static fn ($value): bool => is_scalar($value)
				);
			}
		}

		return $kept;
	}//end labelRows()

	/**
	 * The token counts a run recorded, as whole numbers, and only those.
	 *
	 * Models-prompt-and-answer-cache: the run list shows how many input tokens
	 * came from the provider's prompt cache, so it needs the input total and the
	 * cache counts. `promptTokens` already includes the cached tokens. A count
	 * that is not a whole number of zero or more is left out, and a run that
	 * recorded none gets an empty list.
	 *
	 * @param array<string, mixed> $context The entry's recorded `changed` payload.
	 *
	 * @return array<string, int> The recorded counts by name.
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-3
	 */
	private function usage(array $context): array {
		$usage = ($context['usage'] ?? null);
		if (is_array($usage) === false) {
			return [];
		}

		$counts = [];
		foreach (self::USAGE_COUNTS as $key) {
			$value = ($usage[$key] ?? null);
			if (is_int($value) === true && $value >= 0) {
				$counts[$key] = $value;
			}
		}

		return $counts;
	}//end usage()

	/**
	 * `computerActions` for a run that used a computer; nothing for any other run,
	 * so every other row reads as before.
	 *
	 * @param mixed $steps The run's recorded steps.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 */
	public function computerFacts(mixed $steps): array {
		$actions = $this->computerActions(steps: $steps);
		if ($actions === []) {
			return [];
		}

		return ['computerActions' => $actions];
	}//end computerFacts()

	/**
	 * The computer actions a run recorded, as its steps traced them.
	 *
	 * Tools-browser-and-computer-use REQ-COMPUTER-004: the machine, the action,
	 * its point, the redacted text or keys, the approval and the screenshot's
	 * hash and size, never an image. Only those fields leave the record.
	 *
	 * @param mixed $steps The run's recorded steps.
	 *
	 * @return array<int, array<string, mixed>> One entry per computer step, in step order.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 */
	private function computerActions(mixed $steps): array {
		if (is_array($steps) === false) {
			return [];
		}

		$actions = [];
		foreach ($steps as $step) {
			$action = $this->computerAction(step: $step);
			if ($action !== null) {
				$actions[] = $action;
			}
		}

		return $actions;
	}//end computerActions()

	/**
	 * One step's computer action, or null for a step that did not use a computer.
	 *
	 * @param mixed $step One recorded step.
	 *
	 * @return array<string, mixed>|null The action's shown fields.
	 *
	 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
	 */
	private function computerAction(mixed $step): ?array {
		if (is_array($step) === false || is_array($step['computer'] ?? null) === false) {
			return null;
		}

		$action = array_intersect_key($step['computer'], array_flip(self::COMPUTER_FIELDS));
		if (is_array($action['screenshot'] ?? null) === true) {
			$action['screenshot'] = array_intersect_key($action['screenshot'], array_flip(['sha256', 'bytes']));
		}

		return $action;
	}//end computerAction()
}//end class
