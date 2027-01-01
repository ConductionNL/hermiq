<?php

/**
 * Unit tests for ConfirmRefusal.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use Error;
use OCA\Hermiq\Service\Engine\ConfirmRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfirmRefusal::class)]
class ConfirmRefusalTest extends TestCase {

	/**
	 * A refusal awaits approval and names no approval until one is set.
	 *
	 * @return void
	 */
	public function testARefusalAwaitsApprovalByDefault(): void {
		$refusal = new ConfirmRefusal(status: 'confirm_required', message: 'Please confirm.');

		self::assertSame(expected: 'confirm_required', actual: $refusal->status);
		self::assertSame(expected: 'Please confirm.', actual: $refusal->message);
		self::assertSame(expected: 'awaiting_approval', actual: $refusal->outcome);
		self::assertNull(actual: $refusal->approvalId);
	}//end testARefusalAwaitsApprovalByDefault()

	/**
	 * The outcome and the approval id can be set after construction.
	 *
	 * @return void
	 */
	public function testTheOutcomeAndApprovalCanBeSet(): void {
		$refusal = new ConfirmRefusal(status: 'denied', message: 'No.');
		$refusal->outcome = 'declined';
		$refusal->approvalId = 'appr-1';

		self::assertSame(expected: 'declined', actual: $refusal->outcome);
		self::assertSame(expected: 'appr-1', actual: $refusal->approvalId);
	}//end testTheOutcomeAndApprovalCanBeSet()

	/**
	 * The status cannot be changed once set.
	 *
	 * @return void
	 */
	public function testTheStatusIsReadOnly(): void {
		$refusal = new ConfirmRefusal(status: 'a', message: 'b');

		$this->expectException(exception: Error::class);
		$refusal->status = 'c';
	}//end testTheStatusIsReadOnly()
}//end class
