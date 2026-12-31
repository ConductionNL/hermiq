<?php

/**
 * Coverage tests for TraceExportJob: a delivery that fails is logged as a warning, not thrown.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\TraceExportJob;
use OCA\Hermiq\Kernel\Contracts\TraceExportDeliveryInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Failure path of delivering a trace export.
 */
#[CoversClass(\OCA\Hermiq\BackgroundJob\TraceExportJob::class)]
class TraceExportJobCoverageTest extends TestCase {

	public function testAFailingDeliveryIsLoggedNotThrown(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1700000000);
		$delivery = $this->createMock(TraceExportDeliveryInterface::class);
		$delivery->expects($this->once())->method('deliver')->with(['runId' => 'run-1'], 1700000000)
			->willThrowException(new RuntimeException('endpoint down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[TraceExportJob] Trace export failed: endpoint down');

		$job = new TraceExportJob($time, $delivery, $logger);
		(new ReflectionMethod(TraceExportJob::class, 'run'))->invoke($job, ['runId' => 'run-1']);
	}//end testAFailingDeliveryIsLoggedNotThrown()
}//end class
