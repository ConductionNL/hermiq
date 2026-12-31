<?php

/**
 * The register keeps the Context schema's older properties beside `documents`, and its version has not gone
 * back below the one that added them.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Settings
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
 * @spec openspec/specs/context-documents/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

class ContextDocumentsRegisterTest extends TestCase {

	/**
	 * The decoded register.
	 *
	 * @var array<string, mixed>
	 */
	private array $register;

	/**
	 * Load the register fresh for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->register = json_decode(json: (string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'), associative: true);

	}//end setUp()

	/**
	 * Adding `documents` left every earlier Context property in place.
	 *
	 * @spec openspec/specs/context-documents/spec.md#scenario-no-collateral-schema-change
	 *
	 * @return void
	 */
	public function testContextKeepsItsEarlierPropertiesBesideDocuments(): void {
		$properties = array_keys($this->register['components']['schemas']['Context']['properties']);

		foreach (['files', 'objectQueries', 'viewRefs', 'charBudget', 'needsConsolidation', 'documents'] as $name) {
			$this->assertContains($name, $properties, 'Context keeps its ' . $name . ' property');
		}

	}//end testContextKeepsItsEarlierPropertiesBesideDocuments()

	/**
	 * The register version is at or above the release whose re-import added `documents`, so an install on an older
	 * version re-imports it.
	 *
	 * @spec openspec/specs/context-documents/spec.md#scenario-versions-bumped-so-the-re-import-fires
	 *
	 * @return void
	 */
	public function testTheRegisterVersionIsNotBelowTheReleaseThatAddedDocuments(): void {
		$version = (string)($this->register['info']['version'] ?? '');

		$this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $version, 'the register declares a semantic version');
		$this->assertTrue(version_compare($version, '0.15.0', '>='), 'register version ' . $version . ' must stay at or above 0.15.0');

	}//end testTheRegisterVersionIsNotBelowTheReleaseThatAddedDocuments()

}//end class
