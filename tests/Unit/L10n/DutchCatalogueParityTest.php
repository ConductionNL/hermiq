<?php

/**
 * The Dutch backend catalogue covers every English key (i18n-completeness).
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\L10n
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/i18n-completeness/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\L10n;

use PHPUnit\Framework\TestCase;

/**
 * Diffs l10n/en.json against l10n/nl.json.
 */
class DutchCatalogueParityTest extends TestCase {


	/**
	 * The translations of one catalogue file.
	 *
	 * @param string $locale The locale file name without extension.
	 *
	 * @return array<string, mixed>
	 */
	private static function translations(string $locale): array {
		$decoded = json_decode(json: (string)file_get_contents(__DIR__ . '/../../../l10n/' . $locale . '.json'), associative: true);
		self::assertIsArray($decoded, $locale . '.json must decode');
		self::assertIsArray($decoded['translations'] ?? null, $locale . '.json must carry translations');
		return $decoded['translations'];

	}//end translations()


	/**
	 * No key that English carries with a value is missing or empty in Dutch.
	 *
	 * @spec openspec/specs/i18n-completeness/spec.md#an-auditor-diffs-the-two-locale-files
	 *
	 * @return void
	 */
	public function testEveryEnglishKeyHasADutchValue(): void {
		$dutch   = self::translations(locale: 'nl');
		$missing = [];
		foreach (self::translations(locale: 'en') as $key => $value) {
			if ($value === '' || $value === []) {
				continue;
			}

			if (isset($dutch[$key]) === false || $dutch[$key] === '' || $dutch[$key] === []) {
				$missing[] = $key;
			}
		}

		$this->assertSame([], $missing, 'keys in en.json without a Dutch value');

	}//end testEveryEnglishKeyHasADutchValue()

	/**
	 * No Dutch key lacks an English counterpart (no leftover scaffold strings).
	 *
	 * @spec openspec/specs/i18n-completeness/spec.md#an-auditor-inspects-l10nnljson-for-orphan-keys
	 *
	 * @return void
	 */
	public function testNoDutchKeyIsOrphaned(): void {
		$english = self::translations(locale: 'en');
		$orphans = array_values(array_diff(array_keys(self::translations(locale: 'nl')), array_keys($english)));

		$this->assertSame([], $orphans, 'keys in nl.json without a key in en.json');

	}//end testNoDutchKeyIsOrphaned()
}//end class
