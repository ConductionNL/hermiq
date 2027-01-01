<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service\RetrievalScope;

use DateTime;
use OCA\Hermiq\Service\RetrievalScope\FileSearchComparison;
use PHPUnit\Framework\TestCase;

/**
 * A file search comparison hands the server its operator, field and value, and holds the planner's hints.
 *
 * @covers \OCA\Hermiq\Service\RetrievalScope\FileSearchComparison
 */
final class FileSearchComparisonTest extends TestCase {
	public function testItReturnsTheOperatorTheFieldAndTheValueItWasBuiltWith(): void {
		$comparison = new FileSearchComparison('eq', 'name', 'report.pdf');

		$this->assertSame('eq', $comparison->getType());
		$this->assertSame('name', $comparison->getField());
		$this->assertSame('report.pdf', $comparison->getValue());
	}

	public function testItHasNoExtraQualifier(): void {
		$this->assertSame('', (new FileSearchComparison('eq', 'name', 'x'))->getExtra());
	}

	public function testItKeepsAnyOfTheAllowedValueTypes(): void {
		$date = new DateTime('2026-12-01');

		$this->assertSame(42, (new FileSearchComparison('gt', 'size', 42))->getValue());
		$this->assertTrue((new FileSearchComparison('eq', 'favorite', true))->getValue());
		$this->assertSame($date, (new FileSearchComparison('gte', 'mtime', $date))->getValue());
		$this->assertSame(['a', 'b'], (new FileSearchComparison('in', 'owner', ['a', 'b']))->getValue());
	}

	public function testAnUnsetHintAnswersItsDefault(): void {
		$comparison = new FileSearchComparison('eq', 'name', 'x');

		$this->assertSame('fallback', $comparison->getQueryHint('missing', 'fallback'));
		$this->assertNull($comparison->getQueryHint('missing', null));
	}

	public function testASetHintIsReturnedInPlaceOfTheDefault(): void {
		$comparison = new FileSearchComparison('eq', 'name', 'x');
		$comparison->setQueryHint('lower', true);

		$this->assertTrue($comparison->getQueryHint('lower', false));
		$this->assertFalse($comparison->getQueryHint('other', false));
	}

	public function testAHintSetToFalseIsKeptAndNotReplacedByTheDefault(): void {
		$comparison = new FileSearchComparison('eq', 'name', 'x');
		$comparison->setQueryHint('lower', false);

		$this->assertFalse($comparison->getQueryHint('lower', true));
	}
}
