<?php

/**
 * Unit tests for TraceExportJob.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-observability-export-traces/specs/trace-export/spec.md#requirement-export-never-slows-or-changes-a-run-req-trex-003
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\TraceExportJob;
use OCA\Hermiq\Kernel\Contracts\TraceExportDeliveryInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * The job hands its batch and the clock to the delivery, and a failure never escapes it.
 *
 * @covers \OCA\Hermiq\BackgroundJob\TraceExportJob
 */
class TraceExportJobTest extends TestCase {

	/**
	 * Run the job's protected run() with an argument at a fixed time.
	 *
	 * @param TraceExportDeliveryInterface $delivery The delivery.
	 * @param LoggerInterface              $logger   The logger.
	 * @param mixed                        $argument The queued argument.
	 *
	 * @return void
	 */
	private function runJob(TraceExportDeliveryInterface $delivery, LoggerInterface $logger, mixed $argument): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1700000000);

		$job = new TraceExportJob(time: $time, delivery: $delivery, logger: $logger);
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}//end runJob()

	/**
	 * The batch and the current time reach the delivery unchanged.
	 *
	 * @return void
	 */
	public function testTheBatchAndTheClockReachTheDelivery(): void {
		$batch = ['attempt' => 2, 'notBefore' => 1699999000, 'traces' => ['t1']];

		$delivery = $this->createMock(TraceExportDeliveryInterface::class);
		$delivery->expects(self::once())->method('deliver')->with($batch, 1700000000);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');

		$this->runJob(delivery: $delivery, logger: $logger, argument: $batch);
	}//end testTheBatchAndTheClockReachTheDelivery()

	/**
	 * An empty argument is delivered as an empty batch.
	 *
	 * @return void
	 */
	public function testAnEmptyArgumentIsDeliveredAsAnEmptyBatch(): void {
		$delivery = $this->createMock(TraceExportDeliveryInterface::class);
		$delivery->expects(self::once())->method('deliver')->with([], 1700000000);

		$this->runJob(delivery: $delivery, logger: $this->createMock(LoggerInterface::class), argument: null);
	}//end testAnEmptyArgumentIsDeliveredAsAnEmptyBatch()

	/**
	 * A failing delivery is logged as a warning and never thrown.
	 *
	 * @return void
	 */
	public function testAFailingDeliveryIsLoggedAndNeverThrown(): void {
		$delivery = $this->createMock(TraceExportDeliveryInterface::class);
		$delivery->method('deliver')->willThrowException(new RuntimeException('collector refused'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with('[TraceExportJob] Trace export failed: collector refused');

		$this->runJob(delivery: $delivery, logger: $logger, argument: ['attempt' => 0]);
	}//end testAFailingDeliveryIsLoggedAndNeverThrown()

	/**
	 * The retry constants are the delivery contract's own.
	 *
	 * @return void
	 */
	public function testTheRetryConstantsComeFromTheDeliveryContract(): void {
		self::assertSame(TraceExportDeliveryInterface::MAX_RETRIES, TraceExportJob::MAX_RETRIES);
		self::assertSame(TraceExportDeliveryInterface::BACKOFF_SECONDS, TraceExportJob::BACKOFF_SECONDS);
		self::assertSame('trace-export', TraceExportJob::CONNECTION_KEY);
	}//end testTheRetryConstantsComeFromTheDeliveryContract()
}//end class
