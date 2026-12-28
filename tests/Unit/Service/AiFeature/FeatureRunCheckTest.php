<?php

/**
 * Hermiq FeatureRunCheckTest.
 *
 * FeatureRunCheck trims a document reference and labels an empty organisation as instance-wide.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service\AiFeature;

use OCA\Hermiq\Service\AiFeature\FeatureRunCheck;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\AiFeature\FeatureRunCheck
 */
final class FeatureRunCheckTest extends TestCase {

	public function testADocumentReferenceIsTrimmed(): void {
		$check = new FeatureRunCheck('summary', 'conduction', 'openai', 'gpt', "  doc-1 \n");

		$this->assertSame('doc-1', $check->documentReference());
	}//end testADocumentReferenceIsTrimmed()

	public function testAMissingDocumentReferenceIsAnEmptyString(): void {
		$check = new FeatureRunCheck('summary', 'conduction', 'openai', 'gpt');

		$this->assertSame('', $check->documentReference());
	}//end testAMissingDocumentReferenceIsAnEmptyString()

	public function testAnEmptyOrganisationIsLabelledInstanceWide(): void {
		$check = new FeatureRunCheck('summary', '', 'openai', 'gpt');

		$this->assertSame('(instance-wide)', $check->organisationLabel());
	}//end testAnEmptyOrganisationIsLabelledInstanceWide()

	public function testANamedOrganisationKeepsItsName(): void {
		$check = new FeatureRunCheck('summary', 'conduction', 'openai', 'gpt');

		$this->assertSame('conduction', $check->organisationLabel());
	}//end testANamedOrganisationKeepsItsName()
}//end class
