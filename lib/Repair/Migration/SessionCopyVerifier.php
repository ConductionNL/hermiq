<?php

/**
 * Hermiq SessionCopyVerifier
 *
 * Compares a migrated session or turn with the source it was copied from, property by
 * property, and names every property that differs. A count of copied objects passes while
 * every copy is empty; this does not.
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
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

/**
 * Field-by-field comparison of a migrated object with its source.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyVerifier {

	/**
	 * The property a turn uses for its parent session, and its name on a message.
	 *
	 * @var array{from: string, to: string}
	 */
	private const PARENT_RENAME = ['from' => 'conversationId', 'to' => 'sessionId'];

	/**
	 * The properties a copy must carry, as the migration writes them.
	 *
	 * @param array<string, mixed> $source The source object's data.
	 * @param bool                 $isTurn Whether the copy is a turn (a message's copy) rather than a session.
	 *
	 * @return array<string, mixed> The expected data of the copy.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public static function expectedCopy(array $source, bool $isTurn): array {
		if ($isTurn === true && array_key_exists(self::PARENT_RENAME['from'], $source) === true) {
			$source[self::PARENT_RENAME['to']] = $source[self::PARENT_RENAME['from']];
			unset($source[self::PARENT_RENAME['from']]);
		}

		if ($isTurn === false) {
			$source['triggerOrigin'] = 'human';
		}

		unset($source['@self']);

		return $source;
	}//end expectedCopy()

	/**
	 * The properties of the copy that differ from what the source requires.
	 *
	 * @param array<string, mixed> $source The source object's data.
	 * @param array<string, mixed> $copy   The copy's data as stored.
	 * @param bool                 $isTurn Whether the copy is a turn.
	 *
	 * @return list<string> The names of the missing or differing properties, sorted.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public static function differences(array $source, array $copy, bool $isTurn): array {
		unset($copy['@self']);
		$differing = [];
		foreach (self::expectedCopy(source: $source, isTurn: $isTurn) as $property => $expected) {
			if (array_key_exists($property, $copy) === false || $copy[$property] !== $expected) {
				$differing[] = (string) $property;
			}
		}

		sort($differing);

		return $differing;
	}//end differences()

	/**
	 * Every copy that differs from its source, by uuid.
	 *
	 * @param array<string, array<string, mixed>> $sources The source data by uuid.
	 * @param array<string, array<string, mixed>> $copies  The copies' data by uuid; a source with no copy is reported.
	 * @param bool                                $isTurn  Whether the copies are turns.
	 *
	 * @return array<string, list<string>> The differing property names by uuid; a missing copy lists `*`.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public static function findings(array $sources, array $copies, bool $isTurn): array {
		$found = [];
		foreach ($sources as $uuid => $source) {
			if (isset($copies[$uuid]) === false) {
				$found[(string) $uuid] = ['*'];
				continue;
			}

			$differing = self::differences(source: $source, copy: $copies[$uuid], isTurn: $isTurn);
			if ($differing !== []) {
				$found[(string) $uuid] = $differing;
			}
		}

		return $found;
	}//end findings()
}//end class
