<?php

/**
 * Hermiq FailedAttempt unit tests (a failed agent turn and its retry settings).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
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
 * @spec exclude Parameter object of the retry path, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use Error;
use OCA\Hermiq\Service\Schedule\FailedAttempt;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for FailedAttempt.
 */
class FailedAttemptTest extends TestCase {

	/**
	 * Every value given to the constructor is read back unchanged, the error and the moment as the same instances.
	 *
	 * @return void
	 */
	public function testItCarriesTheFailedTurnAndItsRetrySettings(): void {
		$now     = new DateTimeImmutable('2026-12-30T06:00:00+00:00');
		$error   = new RuntimeException('the model timed out');
		$data    = ['retry' => ['enabled' => true, 'maxAttempts' => 3], 'repeat' => 'once'];
		$attempt = new FailedAttempt(
			data: $data,
			retryEnabled: true,
			attemptNumber: 2,
			deferDisable: true,
			now: $now,
			error: $error
		);

		$this->assertSame(expected: $data, actual: $attempt->data);
		$this->assertTrue(condition: $attempt->retryEnabled);
		$this->assertSame(expected: 2, actual: $attempt->attemptNumber);
		$this->assertTrue(condition: $attempt->deferDisable);
		$this->assertSame(expected: $now, actual: $attempt->now);
		$this->assertSame(expected: $error, actual: $attempt->error);
	}//end testItCarriesTheFailedTurnAndItsRetrySettings()

	/**
	 * A schedule that did not opt into retry and has no pending disable keeps both flags off.
	 *
	 * @return void
	 */
	public function testTheFlagsStayOffWhenNotSet(): void {
		$attempt = new FailedAttempt(
			data: [],
			retryEnabled: false,
			attemptNumber: 1,
			deferDisable: false,
			now: new DateTimeImmutable('2026-12-30T06:00:00+00:00'),
			error: new RuntimeException('boom')
		);

		$this->assertFalse(condition: $attempt->retryEnabled);
		$this->assertFalse(condition: $attempt->deferDisable);
		$this->assertSame(expected: [], actual: $attempt->data);
	}//end testTheFlagsStayOffWhenNotSet()

	/**
	 * The attempt cannot be changed once made, so the retry decision reads what the failure was.
	 *
	 * @return void
	 */
	public function testTheAttemptCannotBeChanged(): void {
		$attempt = new FailedAttempt(
			data: [],
			retryEnabled: true,
			attemptNumber: 1,
			deferDisable: false,
			now: new DateTimeImmutable('2026-12-30T06:00:00+00:00'),
			error: new RuntimeException('boom')
		);

		$this->expectException(exception: Error::class);
		$attempt->attemptNumber = 5;
	}//end testTheAttemptCannotBeChanged()
}//end class
