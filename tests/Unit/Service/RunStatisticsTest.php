<?php

/**
 * Tests for RunStatistics.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-analytics/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\RunStatistics;
use PHPUnit\Framework\TestCase;

/**
 * The rate, token and latency figures of the run-analytics payload.
 */
class RunStatisticsTest extends TestCase {

	public function testARateIsAPercentageRoundedToOneDecimal(): void {
		$statistics = new RunStatistics();

		$this->assertSame(66.7, $statistics->rate(numerator: 2, denominator: 3));
		$this->assertSame(100.0, $statistics->rate(numerator: 5, denominator: 5));
		$this->assertSame(0.0, $statistics->rate(numerator: 0, denominator: 4));
	}

	public function testARateWithoutRunsIsZeroNotADivisionError(): void {
		$this->assertSame(0.0, (new RunStatistics())->rate(numerator: 3, denominator: 0));
	}

	public function testTokensRecordedAreSummedIntoATotal(): void {
		$tokens = (new RunStatistics())->tokens(recorded: true, prompt: 120, completion: 30);

		$this->assertSame(['available' => true, 'prompt' => 120, 'completion' => 30, 'total' => 150], $tokens);
	}

	public function testTokensNeverRecordedHaveNoTotalRatherThanAZero(): void {
		$tokens = (new RunStatistics())->tokens(recorded: false, prompt: 0, completion: 0);

		$this->assertFalse($tokens['available']);
		$this->assertNull($tokens['total']);
	}

	public function testLatencyIsSummarisedOverTheDurations(): void {
		$latency = (new RunStatistics())->latency(durations: [1000, 2000, 4500]);

		$this->assertSame(2500, $latency['avgMs']);
		$this->assertSame(2.5, $latency['avgSeconds']);
		$this->assertSame(1000, $latency['minMs']);
		$this->assertSame(4500, $latency['maxMs']);
	}

	public function testLatencyWithoutDurationsIsAllNull(): void {
		$this->assertSame(
			['avgMs' => null, 'avgSeconds' => null, 'minMs' => null, 'maxMs' => null],
			(new RunStatistics())->latency(durations: [])
		);
	}
}
