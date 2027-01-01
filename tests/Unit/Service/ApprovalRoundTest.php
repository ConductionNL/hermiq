<?php

/**
 * Unit tests for ApprovalRound.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec exclude Value object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use Error;
use OCA\Hermiq\Service\ApprovalRound;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApprovalRound::class)]
class ApprovalRoundTest extends TestCase {

	/**
	 * The round keeps the approval, its reviewers and the notified task.
	 *
	 * @return void
	 */
	public function testItCarriesTheRoundItWasBuiltWith(): void {
		$round = new ApprovalRound(approvalUuid: 'a-1', reviewerUids: ['alice', 'bob'], taskNotified: 'task-9');

		self::assertSame(expected: 'a-1', actual: $round->approvalUuid);
		self::assertSame(expected: ['alice', 'bob'], actual: $round->reviewerUids);
		self::assertSame(expected: 'task-9', actual: $round->taskNotified);
	}//end testItCarriesTheRoundItWasBuiltWith()

	/**
	 * Without a notified task the round says so with null.
	 *
	 * @return void
	 */
	public function testNoTaskIsNotifiedByDefault(): void {
		$round = new ApprovalRound(approvalUuid: 'a-2', reviewerUids: []);

		self::assertNull(actual: $round->taskNotified);
		self::assertSame(expected: [], actual: $round->reviewerUids);
	}//end testNoTaskIsNotifiedByDefault()

	/**
	 * A built round cannot be changed.
	 *
	 * @return void
	 */
	public function testTheRoundIsReadOnly(): void {
		$round = new ApprovalRound(approvalUuid: 'a-3', reviewerUids: ['carol']);

		$this->expectException(exception: Error::class);
		$round->approvalUuid = 'other';
	}//end testTheRoundIsReadOnly()
}//end class
