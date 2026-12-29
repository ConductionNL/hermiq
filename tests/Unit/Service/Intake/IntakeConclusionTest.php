<?php

/**
 * Pins how an intake conclusion reads the proposed type, its confidence and the catalogue.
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
 * @spec openspec/changes/a-conversational-intake-that-files-for-the-citizen/specs/conversational-intake/spec.md#scenario-an-uncertain-intake-does-not-guess
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Intake;

use OCA\Hermiq\Service\Intake\IntakeConclusion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntakeConclusion::class)]
class IntakeConclusionTest extends TestCase {

	/**
	 * The proposed type is trimmed, and empty when the proposal names none.
	 *
	 * @return void
	 */
	public function testTheTypeIsTrimmedAndEmptyWhenMissing(): void {
		$padded = new IntakeConclusion(classification: ['type' => '  afval  '], catalogue: []);
		$none = new IntakeConclusion(classification: ['confidence' => 0.9], catalogue: []);

		$this->assertSame(expected: 'afval', actual: $padded->type());
		$this->assertSame(expected: '', actual: $none->type());
	}//end testTheTypeIsTrimmedAndEmptyWhenMissing()

	/**
	 * The confidence is read as a number, and is 0.0 when the proposal carries none.
	 *
	 * @return void
	 */
	public function testTheConfidenceIsANumberAndZeroWhenMissing(): void {
		$stated = new IntakeConclusion(classification: ['confidence' => '0.65'], catalogue: []);
		$none = new IntakeConclusion(classification: ['type' => 'afval'], catalogue: []);

		$this->assertSame(expected: 0.65, actual: $stated->confidence());
		$this->assertSame(expected: 0.0, actual: $none->confidence());
	}//end testTheConfidenceIsANumberAndZeroWhenMissing()

	/**
	 * The catalogue's request types are read as a plain list of strings.
	 *
	 * @return void
	 */
	public function testTheCatalogueTypesAreAPlainListOfStrings(): void {
		$conclusion = new IntakeConclusion(classification: [], catalogue: ['a' => 'afval', 'b' => 12]);

		$this->assertSame(expected: ['afval', '12'], actual: $conclusion->catalogueTypes());
	}//end testTheCatalogueTypesAreAPlainListOfStrings()

	/**
	 * A type the catalogue declares is in it, also after trimming; an unknown or empty one is not.
	 *
	 * @return void
	 */
	public function testOnlyADeclaredTypeIsInTheCatalogue(): void {
		$catalogue = ['afval', 'parkeren'];

		$this->assertTrue(condition: (new IntakeConclusion(classification: ['type' => ' parkeren '], catalogue: $catalogue))->inCatalogue());
		$this->assertFalse(condition: (new IntakeConclusion(classification: ['type' => 'geluid'], catalogue: $catalogue))->inCatalogue());
		$this->assertFalse(condition: (new IntakeConclusion(classification: ['type' => ''], catalogue: ['']))->inCatalogue());
	}//end testOnlyADeclaredTypeIsInTheCatalogue()
}//end class
