<?php

/**
 * Tests for RunRecordRows: a payload that is not a list reads as no rows.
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
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\RunRecordRows;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the guards that turn a malformed recorded payload into empty rows.
 */
#[CoversClass(RunRecordRows::class)]
final class RunRecordRowsTest extends TestCase {
	/**
	 * Provider attempts that are not a list are read as no rows.
	 *
	 * @return void
	 */
	public function testProviderAttemptsThatAreNotAListGiveNoRows(): void {
		$recorded = (new RunRecordRows())->recorded(context: ['providerAttempts' => 'oops']);

		$this->assertSame(expected: [], actual: $recorded['providerAttempts']);
	}//end testProviderAttemptsThatAreNotAListGiveNoRows()

	/**
	 * Steps that are not a list record no computer actions.
	 *
	 * @return void
	 */
	public function testStepsThatAreNotAListRecordNoComputerActions(): void {
		$this->assertSame(expected: [], actual: (new RunRecordRows())->computerFacts(steps: 'oops'));
	}//end testStepsThatAreNotAListRecordNoComputerActions()
}//end class
