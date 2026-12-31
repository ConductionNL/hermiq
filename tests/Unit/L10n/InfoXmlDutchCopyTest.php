<?php

/**
 * The Dutch summary and description in appinfo/info.xml are translations, not
 * copies of the English ones (beta-alignment).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\L10n
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/beta-alignment/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\L10n;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Compares the nl and en store texts of appinfo/info.xml.
 */
final class InfoXmlDutchCopyTest extends TestCase {

	/**
	 * The text of each `<$element lang="…">`, by language.
	 *
	 * @param SimpleXMLElement $info    The parsed info.xml.
	 * @param string           $element `summary` or `description`.
	 *
	 * @return array<string, string>
	 */
	private static function byLanguage(SimpleXMLElement $info, string $element): array {
		$texts = [];
		foreach ($info->{$element} as $node) {
			$texts[(string)$node['lang']] = trim((string)$node);
		}

		return $texts;
	}//end byLanguage()

	/**
	 * Neither Dutch field is an exact copy of its English counterpart, and both exist.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/beta-alignment/spec.md#an-auditor-diffs-the-english-and-dutch-infoxml-fields
	 */
	public function testTheDutchStoreTextsAreNotCopiesOfTheEnglish(): void {
		$info = new SimpleXMLElement((string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml'));

		foreach (['summary', 'description'] as $element) {
			$texts = self::byLanguage(info: $info, element: $element);
			$this->assertNotSame('', ($texts['en'] ?? ''), $element . ' en');
			$this->assertNotSame('', ($texts['nl'] ?? ''), $element . ' nl');
			$this->assertNotSame($texts['en'], $texts['nl'], 'The Dutch ' . $element . ' must not be the English text.');
		}
	}//end testTheDutchStoreTextsAreNotCopiesOfTheEnglish()
}//end class
