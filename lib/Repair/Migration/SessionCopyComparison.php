<?php

/**
 * Hermiq SessionCopyComparison
 *
 * The field-by-field check of a migrated object against its source.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

/**
 * Names the properties of a copy that differ from what its source says it should hold.
 *
 * A count of copied objects passes while every copy is empty, so the comparison goes property
 * by property over everything the source carried.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyComparison {

	/**
	 * The properties of a copy that differ from its source, sorted.
	 *
	 * Properties that start with `@` or `_` belong to the object store, not to the data, and are
	 * left out. A property the source lacks is not expected on the copy.
	 *
	 * @param array<string, mixed> $source       The source object's properties.
	 * @param array<string, mixed> $copy         The copy's properties as stored.
	 * @param string               $targetSchema The schema the copy lives in.
	 *
	 * @return list<string> The names of the differing or missing properties, empty when every one matches.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public static function differences(array $source, array $copy, string $targetSchema): array {
		$differing = [];
		foreach (SessionCopyPayload::build(source: $source, targetSchema: $targetSchema) as $name => $expected) {
			$name = (string) $name;
			if (str_starts_with($name, '@') === true || str_starts_with($name, '_') === true) {
				continue;
			}

			if (array_key_exists($name, $copy) === false || self::same(expected: $expected, actual: $copy[$name]) === false) {
				$differing[] = $name;
			}
		}

		sort($differing);

		return $differing;
	}//end differences()

	/**
	 * Whether a stored value equals the expected one, ignoring the order of object keys.
	 *
	 * @param mixed $expected The value the source implies.
	 * @param mixed $actual   The value the copy holds.
	 *
	 * @return bool True when they match.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private static function same(mixed $expected, mixed $actual): bool {
		if (is_array($expected) === true && is_array($actual) === true) {
			return self::canonical(value: $expected) === self::canonical(value: $actual);
		}

		return $expected === $actual;
	}//end same()

	/**
	 * A value with the keys of every associative array sorted, so two spellings of one object compare equal.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The value with sorted associative keys.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private static function canonical(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		$value = array_map(static fn (mixed $item): mixed => self::canonical(value: $item), $value);
		if (array_is_list($value) === false) {
			ksort($value);
		}

		return $value;
	}//end canonical()
}//end class
