<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ApprovalWording;
use PHPUnit\Framework\TestCase;

/**
 * The wording of an approval request keeps the run's label and its message parameters as given.
 *
 * @covers \OCA\Hermiq\Service\ApprovalWording
 */
final class ApprovalWordingTest extends TestCase {
	public function testItKeepsTheDisplayNameAndTheMessageParameters(): void {
		$wording = new ApprovalWording('Weekly report', ['agent' => 'Reporter', 'count' => 3]);

		$this->assertSame('Weekly report', $wording->displayName);
		$this->assertSame(['agent' => 'Reporter', 'count' => 3], $wording->messageParams);
	}

	public function testTheFieldsCannotBeChangedAfterwards(): void {
		$wording = new ApprovalWording('Weekly report', []);

		$this->expectException(\Error::class);
		// @phpstan-ignore-next-line assigning a readonly property is the point of the test
		$wording->displayName = 'Other';
	}
}
