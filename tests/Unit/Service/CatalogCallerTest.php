<?php

/**
 * Hermiq CatalogCallerTest.
 *
 * CatalogCaller says whether a catalogue call carries a credential: a null or empty id does not.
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

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\CatalogCaller;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\CatalogCaller
 */
final class CatalogCallerTest extends TestCase {

	public function testACredentialIdCountsAsACredential(): void {
		$this->assertTrue((new CatalogCaller('alice', 'cred-1'))->hasCredential());
	}//end testACredentialIdCountsAsACredential()

	public function testNoCredentialIdMeansNoCredential(): void {
		$this->assertFalse((new CatalogCaller('alice', null))->hasCredential());
	}//end testNoCredentialIdMeansNoCredential()

	public function testAnEmptyCredentialIdMeansNoCredential(): void {
		$this->assertFalse((new CatalogCaller('alice', ''))->hasCredential());
	}//end testAnEmptyCredentialIdMeansNoCredential()

	public function testACallWithoutAUserStillReportsItsCredential(): void {
		$this->assertTrue((new CatalogCaller(null, 'cred-1'))->hasCredential());
	}//end testACallWithoutAUserStillReportsItsCredential()
}//end class
