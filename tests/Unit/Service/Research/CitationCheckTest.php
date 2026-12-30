<?php

/**
 * Hermiq CitationCheckTest.
 *
 * CitationCheck words its counts line with singular and plural nouns for sources and citations.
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

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use OCA\Hermiq\Service\Research\CitationCheck;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Research\CitationCheck
 */
final class CitationCheckTest extends TestCase {

	public function testSeveralSourcesAndCitationsUseThePlural(): void {
		$check = new CitationCheck('report', 3, 1);

		$this->assertSame('2 sources, 3 citations checked, 1 unverified', $check->countsLine(2));
	}//end testSeveralSourcesAndCitationsUseThePlural()

	public function testExactlyOneSourceAndOneCitationUseTheSingular(): void {
		$check = new CitationCheck('report', 1, 0);

		$this->assertSame('1 source, 1 citation checked, 0 unverified', $check->countsLine(1));
	}//end testExactlyOneSourceAndOneCitationUseTheSingular()

	public function testZeroIsPlural(): void {
		$check = new CitationCheck('report', 0, 0);

		$this->assertSame('0 sources, 0 citations checked, 0 unverified', $check->countsLine(0));
	}//end testZeroIsPlural()

	public function testTheSourceAndCitationNounsAreIndependent(): void {
		$check = new CitationCheck('report', 1, 1);

		$this->assertSame('4 sources, 1 citation checked, 1 unverified', $check->countsLine(4));
	}//end testTheSourceAndCitationNounsAreIndependent()
}//end class
