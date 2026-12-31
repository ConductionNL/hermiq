<?php

/**
 * Unit tests for SkillDuplicateRule.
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

use OCA\Hermiq\Service\SkillDuplicateRule;
use PHPUnit\Framework\TestCase;

/**
 * When two skills count as duplicates, and why.
 *
 * @covers \OCA\Hermiq\Service\SkillDuplicateRule
 */
final class SkillDuplicateRuleTest extends TestCase {

	/**
	 * Names that differ only in case, punctuation or spacing are the same name.
	 *
	 * @return void
	 */
	public function testNamesMatchIgnoringCaseAndPunctuation(): void {
		$this->assertSame(
			expected: 'same-name',
			actual: (new SkillDuplicateRule())->reason(one: ['name' => 'Write  Release-Notes!'], two: ['name' => 'write release notes'])
		);
	}//end testNamesMatchIgnoringCaseAndPunctuation()

	/**
	 * Instructions that differ only in case and whitespace are the same instructions.
	 *
	 * @return void
	 */
	public function testInstructionsMatchIgnoringCaseAndWhitespace(): void {
		$rule = new SkillDuplicateRule();

		$this->assertSame(
			expected: 'same-instructions',
			actual: $rule->reason(one: ['name' => 'A', 'body' => "Summarise\n the  Ticket."], two: ['name' => 'B', 'body' => 'summarise the ticket.'])
		);
		$this->assertNull(actual: $rule->reason(one: ['body' => 'Summarise the ticket.'], two: ['body' => 'Summarise the ticket']));
	}//end testInstructionsMatchIgnoringCaseAndWhitespace()

	/**
	 * A same name wins over same instructions.
	 *
	 * @return void
	 */
	public function testASameNameIsReportedFirst(): void {
		$this->assertSame(
			expected: 'same-name',
			actual: (new SkillDuplicateRule())->reason(one: ['name' => 'Triage', 'body' => 'x'], two: ['name' => 'triage', 'body' => 'x'])
		);
	}//end testASameNameIsReportedFirst()

	/**
	 * Empty, punctuation-only or non-text names and bodies never make two skills duplicates.
	 *
	 * @return void
	 */
	public function testEmptyOrMissingValuesNeverMatch(): void {
		$rule = new SkillDuplicateRule();

		$this->assertNull(actual: $rule->reason(one: [], two: []));
		$this->assertNull(actual: $rule->reason(one: ['name' => '!!!', 'body' => '  '], two: ['name' => '???', 'body' => '']));
		$this->assertNull(actual: $rule->reason(one: ['name' => 42, 'body' => ['x']], two: ['name' => 42, 'body' => ['x']]));
	}//end testEmptyOrMissingValuesNeverMatch()
}//end class
