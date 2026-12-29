<?php

/**
 * Coverage tests for HandoffSweep: expiry, remote polling, unreachable and failing handoffs.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Handoff
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\Handoff\HandoffSweep;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Handoff\HandoffSweep::class)]
class HandoffSweepCoverageTest extends TestCase {

	/**
	 * Each waiting handoff is counted by what the sweep did with it.
	 *
	 * @return void
	 */
	public function testEachHandoffIsCountedByItsOutcome(): void {
		$handoffs = $this->createMock(HandoffService::class);
		$handoffs->method('allWaiting')->willReturn(
			[
				'h-expired' => ['kind' => 'a2a'],
				'h-human' => ['kind' => 'person'],
				'h-done' => ['kind' => 'a2a'],
				'h-unreachable' => ['kind' => 'a2a'],
				'h-broken' => ['kind' => 'a2a'],
			]
		);
		$handoffs->method('expireIfDue')->willReturnCallback(
			static function (string $handoffId): bool {
				if ($handoffId === 'h-broken') {
					throw new RuntimeException('store down');
				}

				return $handoffId === 'h-expired';
			}
		);
		$remote = $this->createMock(RemoteTasks::class);
		$remote->expects($this->exactly(2))->method('poll')->willReturnCallback(
			static fn (string $handoffId, array $handoff): string => $handoffId === 'h-done' ? 'done' : 'unreachable'
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[HandoffSweep] A handoff could not be swept: store down',
			['handoffId' => 'h-broken']
		);

		$counts = (new HandoffSweep(handoffs: $handoffs, remoteTasks: $remote, logger: $logger))->run();

		$this->assertSame(['expired' => 1, 'done' => 1, 'failed' => 0, 'waiting' => 3], $counts);
	}//end testEachHandoffIsCountedByItsOutcome()
}//end class
