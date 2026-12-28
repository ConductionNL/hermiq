<?php

/**
 * TraceExportDelivery: an empty queue sends nothing, and more pending traces queue the next drain.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\TraceExport
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\TraceExport;

use OCA\Hermiq\Service\Connection\ConnectionReporter;
use OCA\Hermiq\Service\TraceExport\TraceExportDelivery;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\Hermiq\Service\TraceExport\TraceExportSender;
use OCA\Hermiq\Service\TraceExport\TraceExportSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Draining the trace queue.
 */
#[CoversClass(\OCA\Hermiq\Service\TraceExport\TraceExportDelivery::class)]
#[UsesClass(\OCA\Hermiq\Service\TraceExport\OtlpPayloadBuilder::class)]
final class TraceExportDeliveryCoverageTest extends TestCase {

	/**
	 * A delivery over the given queue and sender, with export on.
	 *
	 * @param TraceExportQueue  $queue  The queue.
	 * @param TraceExportSender $sender The sender.
	 *
	 * @return TraceExportDelivery
	 */
	private function delivery(TraceExportQueue $queue, TraceExportSender $sender): TraceExportDelivery {
		$settings = $this->createMock(originalClassName: TraceExportSettings::class);
		$settings->method('get')->willReturn(['enabled' => true, 'organisation' => 'org-1'] + TraceExportSettings::DEFAULTS);

		return new TraceExportDelivery(
			$queue,
			$settings,
			$sender,
			$this->createMock(originalClassName: ConnectionReporter::class),
			$this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end delivery()

	/**
	 * With nothing pending, no batch is made and nothing is sent.
	 *
	 * @return void
	 */
	public function testAnEmptyQueueSendsNothing(): void {
		$queue = $this->createMock(originalClassName: TraceExportQueue::class);
		$queue->method('takeBatch')->willReturn(null);
		$queue->method('readBatch')->willReturn(null);
		$sender = $this->createMock(originalClassName: TraceExportSender::class);
		$sender->expects($this->never())->method('send');

		$this->delivery(queue: $queue, sender: $sender)->deliver(argument: [], now: 1000);
	}//end testAnEmptyQueueSendsNothing()

	/**
	 * After a sent batch, traces still pending queue one more drain.
	 *
	 * @return void
	 */
	public function testPendingTracesQueueTheNextDrain(): void {
		$queue = $this->createMock(originalClassName: TraceExportQueue::class);
		$queue->method('takeBatch')->willReturn('batch-1.json');
		$queue->method('readBatch')->with('batch-1.json')->willReturn([]);
		$queue->method('hasPending')->willReturn(true);
		$queue->expects($this->once())->method('dropBatch')->with('batch-1.json');
		$queue->expects($this->once())->method('requeue')->with([]);
		$sender = $this->createMock(originalClassName: TraceExportSender::class);
		$sender->expects($this->once())->method('send')->willReturn(['ok' => true, 'retry' => false, 'status' => 200, 'message' => '']);

		$this->delivery(queue: $queue, sender: $sender)->deliver(argument: [], now: 1000);
	}//end testPendingTracesQueueTheNextDrain()
}//end class
