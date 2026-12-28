<?php

/**
 * Unit tests for BudgetLimits.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetLimits;
use PHPUnit\Framework\TestCase;

/**
 * How a budget's limits turn token use into usage, a soft warning and a hard stop.
 *
 * @covers \OCA\Hermiq\Service\BudgetLimits
 */
final class BudgetLimitsTest extends TestCase {

	/**
	 * Token use below the soft threshold is neither soft nor hard, and carries its percentage.
	 *
	 * @return void
	 */
	public function testTokenUseBelowTheThresholdIsFine(): void {
		$this->assertSame(
			expected: ['usage' => ['used' => 500, 'limit' => 1000, 'percent' => 50.0], 'hard' => false, 'soft' => false],
			actual: (new BudgetLimits(data: ['tokenLimit' => '1000']))->tokenUsage(used: 500)
		);
	}//end testTokenUseBelowTheThresholdIsFine()

	/**
	 * The default soft threshold is 80 percent, and the limit itself is the hard stop.
	 *
	 * @return void
	 */
	public function testTheSoftThresholdDefaultsToEightyAndTheLimitIsHard(): void {
		$limits = new BudgetLimits(data: ['tokenLimit' => 1000]);

		$this->assertSame(expected: [true, false], actual: $this->flags(usage: $limits->tokenUsage(used: 800)));
		$this->assertSame(expected: [false, false], actual: $this->flags(usage: $limits->tokenUsage(used: 799)));
		$this->assertSame(expected: [true, true], actual: $this->flags(usage: $limits->tokenUsage(used: 1000)));
	}//end testTheSoftThresholdDefaultsToEightyAndTheLimitIsHard()

	/**
	 * A configured soft threshold replaces the default.
	 *
	 * @return void
	 */
	public function testAConfiguredSoftThresholdIsUsed(): void {
		$limits = new BudgetLimits(data: ['tokenLimit' => 1000, 'softThresholdPercent' => '50']);

		$this->assertSame(expected: [true, false], actual: $this->flags(usage: $limits->tokenUsage(used: 500)));
	}//end testAConfiguredSoftThresholdIsUsed()

	/**
	 * Without a token limit, or with an empty or zero one, there is no percentage and no warning.
	 *
	 * @return void
	 */
	public function testNoTokenLimitMeansNoWarning(): void {
		foreach ([[], ['tokenLimit' => ''], ['tokenLimit' => null], ['tokenLimit' => 0]] as $data) {
			$usage = (new BudgetLimits(data: $data))->tokenUsage(used: 10_000);

			$this->assertNull(actual: $usage['usage']['percent']);
			$this->assertSame(expected: [false, false], actual: $this->flags(usage: $usage));
		}
	}//end testNoTokenLimitMeansNoWarning()

	/**
	 * Euro use is the tokens times the rate per thousand, against the euro limit.
	 *
	 * @return void
	 */
	public function testEuroUseFollowsTheRate(): void {
		$limits = new BudgetLimits(data: ['eurLimit' => '10']);

		$this->assertSame(
			expected: ['usage' => ['available' => true, 'used' => 9.0, 'limit' => 10.0, 'percent' => 90.0], 'hard' => false, 'soft' => true],
			actual: $limits->eurUsage(tokensUsed: 3000, rate: 3.0)
		);
		$this->assertSame(expected: [true, true], actual: $this->flags(usage: $limits->eurUsage(tokensUsed: 5000, rate: 2.0)));
	}//end testEuroUseFollowsTheRate()

	/**
	 * Without a rate the euro use is unavailable; without a euro limit it has no percentage or warning.
	 *
	 * @return void
	 */
	public function testEuroUseWithoutARateOrLimit(): void {
		$noRate = (new BudgetLimits(data: ['eurLimit' => 10]))->eurUsage(tokensUsed: 5000, rate: null);
		$this->assertSame(
			expected: ['usage' => ['available' => false, 'used' => null, 'limit' => 10.0, 'percent' => null], 'hard' => false, 'soft' => false],
			actual: $noRate
		);

		$noLimit = (new BudgetLimits(data: ['eurLimit' => '']))->eurUsage(tokensUsed: 5000, rate: 2.0);
		$this->assertSame(expected: 10.0, actual: $noLimit['usage']['used']);
		$this->assertNull(actual: $noLimit['usage']['percent']);
		$this->assertSame(expected: [false, false], actual: $this->flags(usage: $noLimit));
	}//end testEuroUseWithoutARateOrLimit()

	/**
	 * The soft and hard flags of a usage.
	 *
	 * @param array{hard: bool, soft: bool} $usage The usage.
	 *
	 * @return array{0: bool, 1: bool} Soft, then hard.
	 */
	private function flags(array $usage): array {
		return [$usage['soft'], $usage['hard']];
	}//end flags()
}//end class
