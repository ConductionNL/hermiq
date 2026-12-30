<?php

/**
 * A counted run adds to the status, latency and token totals.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\RunTotalsCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\RunTotalsCounter::class)]
final class RunTotalsCounterTest extends TestCase {

	/**
	 * @return array<string, mixed>
	 */
	private function emptyTotals(): array {
		return [
			'totalRuns' => 0,
			'successRuns' => 0,
			'statusBreakdown' => [],
			'durations' => [],
			'promptTokens' => 0,
			'completionTokens' => 0,
			'tokensRecorded' => false,
		];
	}

	public function testASuccessfulRunCountsAsSuccess(): void {
		$totals = $this->emptyTotals();

		$succeeded = (new RunTotalsCounter())->count($totals, ['status' => 'ok', 'durationMs' => 120]);

		$this->assertTrue($succeeded);
		$this->assertSame(1, $totals['totalRuns']);
		$this->assertSame(1, $totals['successRuns']);
		$this->assertSame(['ok' => 1], $totals['statusBreakdown']);
		$this->assertSame([120], $totals['durations']);
		$this->assertFalse($totals['tokensRecorded']);
	}

	public function testAFailedRunWithoutStatusIsCountedUnderUnknown(): void {
		$totals = $this->emptyTotals();

		$succeeded = (new RunTotalsCounter())->count($totals, ['durationMs' => 'slow']);

		$this->assertFalse($succeeded);
		$this->assertSame(1, $totals['totalRuns']);
		$this->assertSame(0, $totals['successRuns']);
		$this->assertSame(['unknown' => 1], $totals['statusBreakdown']);
		$this->assertSame([], $totals['durations']);
	}

	public function testTokenUsageIsSummedAcrossRuns(): void {
		$totals = $this->emptyTotals();
		$counter = new RunTotalsCounter();

		$counter->count($totals, ['status' => 'ok', 'usage' => ['promptTokens' => 10, 'completionTokens' => 4]]);
		$counter->count($totals, ['status' => 'error', 'usage' => ['promptTokens' => 5]]);

		$this->assertSame(15, $totals['promptTokens']);
		$this->assertSame(4, $totals['completionTokens']);
		$this->assertTrue($totals['tokensRecorded']);
		$this->assertSame(['ok' => 1, 'error' => 1], $totals['statusBreakdown']);
	}

}
