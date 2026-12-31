<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service\Approval;

use OCA\Hermiq\Service\Approval\ApprovalTarget;
use PHPUnit\Framework\TestCase;

/**
 * An approval target names the stored approval, or none when it is to be created, and its owner.
 *
 * @covers \OCA\Hermiq\Service\Approval\ApprovalTarget
 */
final class ApprovalTargetTest extends TestCase {
	public function testAnExistingApprovalIsNamedByItsUuid(): void {
		$target = new ApprovalTarget('5f1c0000-0000-4000-8000-000000000001', 'alice');

		$this->assertSame('5f1c0000-0000-4000-8000-000000000001', $target->uuid);
		$this->assertSame('alice', $target->owner);
	}

	public function testANullUuidMeansTheApprovalIsToBeCreated(): void {
		$target = new ApprovalTarget(null, 'bob');

		$this->assertNull($target->uuid);
		$this->assertSame('bob', $target->owner);
	}
}
