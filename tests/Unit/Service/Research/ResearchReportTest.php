<?php

/**
 * Hermiq ResearchReport unit tests (the report prompt, the rendered report and its summary).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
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
 * @spec exclude Text helper of the research run, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use OCA\Hermiq\Service\Research\ResearchReport;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ResearchReport.
 */
class ResearchReportTest extends TestCase {

	/**
	 * The summary is the first five text lines, trimmed, without headings or blank lines.
	 *
	 * @return void
	 */
	public function testTheSummaryIsTheFirstFiveTextLines(): void {
		$checked = "# Report\n\n  One.  \n## Part\nTwo.\r\nThree.\n\nFour.\nFive.\nSix.\n";

		$this->assertSame(
			expected: ['One.', 'Two.', 'Three.', 'Four.', 'Five.'],
			actual: (new ResearchReport())->summary(checked: $checked)
		);
	}//end testTheSummaryIsTheFirstFiveTextLines()

	/**
	 * A report with fewer lines gives them all, and one with only headings gives none.
	 *
	 * @return void
	 */
	public function testAShortReportGivesWhatItHas(): void {
		$report = new ResearchReport();

		$this->assertSame(expected: ['Only line.'], actual: $report->summary(checked: "# Title\nOnly line.\n"));
		$this->assertSame(expected: [], actual: $report->summary(checked: "# Title\n\n## Empty\n"));
		$this->assertSame(expected: [], actual: $report->summary(checked: ''));
	}//end testAShortReportGivesWhatItHas()
}//end class
