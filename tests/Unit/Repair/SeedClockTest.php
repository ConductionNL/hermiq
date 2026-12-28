<?php

/**
 * Unit tests for SeedClock.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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
 * @spec exclude Clock helper, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Repair\Seed\SeedClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The seed clock answers the current moment in UTC.
 */
#[CoversClass(\OCA\Hermiq\Repair\Seed\SeedClock::class)]
final class SeedClockTest extends TestCase {

	/**
	 * The ISO-8601 moment is in UTC and within the test's own run.
	 *
	 * @return void
	 */
	public function testNowIsTheCurrentUtcMoment(): void {
		$before = time();
		$iso    = (new SeedClock())->now(format: 'c');
		$after  = time();

		$this->assertStringEndsWith(suffix: '+00:00', string: $iso);
		$moment = new DateTimeImmutable($iso);
		$this->assertGreaterThanOrEqual(expected: $before, actual: $moment->getTimestamp());
		$this->assertLessThanOrEqual(expected: $after, actual: $moment->getTimestamp());
		$this->assertSame(
			expected: (new DateTimeImmutable('@' . $moment->getTimestamp()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'),
			actual: (new SeedClock())->now(format: 'Y-m-d')
		);
	}//end testNowIsTheCurrentUtcMoment()
}//end class
