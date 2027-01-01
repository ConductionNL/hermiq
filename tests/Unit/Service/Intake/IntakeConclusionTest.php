<?php

/**
 * Hermiq IntakeConclusion unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Intake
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
 * @spec exclude Parameter object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Intake;

use OCA\Hermiq\Service\Intake\IntakeConclusion;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IntakeConclusion.
 */
class IntakeConclusionTest extends TestCase {

	/**
	 * The type is trimmed and the confidence is read as a float.
	 *
	 * @return void
	 */
	public function testTypeIsTrimmedAndConfidenceIsFloat(): void {
		$conclusion = new IntakeConclusion(['type' => '  invoice ', 'confidence' => '0.75'], []);

		$this->assertSame('invoice', $conclusion->type());
		$this->assertSame(0.75, $conclusion->confidence());
	}//end testTypeIsTrimmedAndConfidenceIsFloat()

	/**
	 * A classification without type or confidence reads as empty and zero, and is not in the catalogue.
	 *
	 * @return void
	 */
	public function testMissingClassificationFieldsDefault(): void {
		$conclusion = new IntakeConclusion([], ['invoice']);

		$this->assertSame('', $conclusion->type());
		$this->assertSame(0.0, $conclusion->confidence());
		$this->assertFalse($conclusion->inCatalogue());
	}//end testMissingClassificationFieldsDefault()

	/**
	 * Only a type that is listed in the catalogue counts as in the catalogue.
	 *
	 * @return void
	 */
	public function testInCatalogueMatchesListedTypesOnly(): void {
		$catalogue = ['invoice', 'contract'];

		$this->assertTrue((new IntakeConclusion(['type' => 'contract'], $catalogue))->inCatalogue());
		$this->assertFalse((new IntakeConclusion(['type' => 'receipt'], $catalogue))->inCatalogue());
		$this->assertFalse((new IntakeConclusion(['type' => ''], [''] ))->inCatalogue());
	}//end testInCatalogueMatchesListedTypesOnly()

	/**
	 * Catalogue types are returned as a re-indexed list of strings.
	 *
	 * @return void
	 */
	public function testCatalogueTypesAreStringsReindexed(): void {
		$conclusion = new IntakeConclusion([], ['a' => 'invoice', 'b' => 7]);

		$this->assertSame(['invoice', '7'], $conclusion->catalogueTypes());
	}//end testCatalogueTypesAreStringsReindexed()
}//end class
