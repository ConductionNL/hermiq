<?php

/**
 * Hermiq AgentRowValues.
 *
 * The column coercions of the agent data migration (string, int, JSON, camelCase), split out of
 * `MigrateAgentData`, which keeps the read, the write and the report.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

use Throwable;

/**
 * Stateless column coercions.
 *
 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
 */
final class AgentRowValues
{
	/**
	 * Convert a raw DB value to the schema-declared type (null-safe).
	 *
	 * @param mixed $value The raw DB value.
	 * @param string $type One of string|int|float|bool|json.
	 *
	 * @return mixed The converted value, or null when the source is null / undecodable JSON.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function convertValue(mixed $value, string $type): mixed {
		if ($value === null) {
			return null;
		}

		return match ($type) {
			'int' => (int)$value,
			'float' => (float)$value,
			'bool' => (bool)$value,
			'json' => $this->decodeJson(value: $value),
			default => (string)$value,
		};

	}//end convertValue()
	/**
	 * Decode a JSON column value to its structured form.
	 *
	 * @param mixed $value The raw column value (JSON string, or already-decoded array).
	 *
	 * @return mixed The decoded array/scalar, or null when empty/undecodable.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function decodeJson(mixed $value): mixed {
		if (is_array($value) === true) {
			return $value;
		}

		if (is_string($value) === false || $value === '') {
			return null;
		}

		try {
			return json_decode($value, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

	}//end decodeJson()
	/**
	 * The preserved uuid of a source row, or null when absent (row skipped).
	 *
	 * @param array<string, mixed> $row The source DB row.
	 *
	 * @return string|null The uuid, or null when the row has none.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function rowUuid(array $row): ?string {
		return $this->stringOrNull(value: ($row['uuid'] ?? null));
	}//end rowUuid()
	/**
	 * Normalise a raw value to a non-empty string, or null.
	 *
	 * @param mixed $value The raw value.
	 *
	 * @return string|null The trimmed non-empty string, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function stringOrNull(mixed $value): ?string {
		if ($value === null) {
			return null;
		}

		$string = (string)$value;
		if ($string === '') {
			return null;
		}

		return $string;
	}//end stringOrNull()
	/**
	 * Normalise a raw value to an integer, or null when unset/empty.
	 *
	 * @param mixed $value The raw value.
	 *
	 * @return int|null The integer value, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function intOrNull(mixed $value): ?int {
		if ($value === null || $value === '') {
			return null;
		}

		return (int)$value;
	}//end intOrNull()
	/**
	 * Convert a snake_case DB column to its camelCase schema-property name.
	 *
	 * @param string $column The snake_case column name.
	 *
	 * @return string The camelCase property name.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/tasks.md#1-build-the-repair-step
	 */
	public function camelCase(string $column): string {
		return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $column))));
	}//end camelCase()
}//end class
