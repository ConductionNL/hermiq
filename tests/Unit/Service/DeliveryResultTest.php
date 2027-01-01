<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\DeliveryResult;
use PHPUnit\Framework\TestCase;

/**
 * A delivery result reports whether the output arrived, on which channel, and whether it fell back.
 *
 * @covers \OCA\Hermiq\Service\DeliveryResult
 */
final class DeliveryResultTest extends TestCase {
	public function testACleanDeliveryHasNoWarningAndNoFallback(): void {
		$result = new DeliveryResult(true, 'talk', false, null);

		$this->assertTrue($result->isDelivered());
		$this->assertSame('talk', $result->getChannel());
		$this->assertFalse($result->didFallBack());
		$this->assertNull($result->getWarning());
	}

	public function testAFallbackKeepsTheChannelUsedAndTheWarning(): void {
		$result = new DeliveryResult(true, 'notification', true, 'Talk room unavailable');

		$this->assertTrue($result->isDelivered());
		$this->assertSame('notification', $result->getChannel());
		$this->assertTrue($result->didFallBack());
		$this->assertSame('Talk room unavailable', $result->getWarning());
	}

	public function testAFailedDeliveryReportsNoChannel(): void {
		$result = new DeliveryResult(false, 'none', false, 'No channel reachable');

		$this->assertFalse($result->isDelivered());
		$this->assertSame('none', $result->getChannel());
		$this->assertSame('No channel reachable', $result->getWarning());
	}
}
