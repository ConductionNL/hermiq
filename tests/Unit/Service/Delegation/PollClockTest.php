<?php

/**
 * PollClock: the real clock reads the time and waits.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Delegation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Delegation;

use OCA\Hermiq\Service\Delegation\PollClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The real poll clock.
 */
#[CoversClass(\OCA\Hermiq\Service\Delegation\PollClock::class)]
final class PollClockTest extends TestCase {

	/**
	 * Now is the wall clock, and a wait (a negative one clamped to zero) returns.
	 *
	 * @return void
	 */
	public function testNowAndWait(): void {
		$clock = new PollClock();
		$before = time();
		$now = $clock->now();
		$this->assertGreaterThanOrEqual($before, $now);
		$this->assertLessThanOrEqual(time(), $now);

		$start = hrtime(true);
		$clock->wait(milliseconds: -5);
		$clock->wait(milliseconds: 2);
		$this->assertGreaterThanOrEqual(2_000_000, hrtime(true) - $start);
	}//end testNowAndWait()
}//end class
