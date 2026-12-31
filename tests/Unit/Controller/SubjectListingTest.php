<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\SubjectListing;
use PHPUnit\Framework\TestCase;

/**
 * A subject listing names an origin app and subject, and can move to another page of the same subject.
 *
 * @covers \OCA\Hermiq\Controller\SubjectListing
 */
final class SubjectListingTest extends TestCase {
	public function testThePagingDefaultsToTheFirstPageOfTwentyFive(): void {
		$listing = new SubjectListing('procest', 'case-1');

		$this->assertSame('', $listing->subjectType);
		$this->assertSame(25, $listing->limit);
		$this->assertSame(0, $listing->offset);
	}

	public function testItIsCompleteOnlyWithBothTheOriginAppAndTheSubjectId(): void {
		$this->assertTrue((new SubjectListing('procest', 'case-1'))->isComplete());
		$this->assertFalse((new SubjectListing('', 'case-1'))->isComplete());
		$this->assertFalse((new SubjectListing('procest', ''))->isComplete());
		$this->assertFalse((new SubjectListing('', ''))->isComplete());
	}

	public function testAnotherPageKeepsTheSubjectAndChangesOnlyThePaging(): void {
		$listing = new SubjectListing('procest', 'case-1', 'case', 25, 0);

		$next = $listing->atPage(50, 10);

		$this->assertNotSame($listing, $next);
		$this->assertSame('procest', $next->originApp);
		$this->assertSame('case-1', $next->subjectId);
		$this->assertSame('case', $next->subjectType);
		$this->assertSame(10, $next->limit);
		$this->assertSame(50, $next->offset);
		$this->assertSame(0, $listing->offset);
	}
}
