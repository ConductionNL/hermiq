<?php

/**
 * Coverage tests for RemoteTaskPollJob: it polls every minute and each run sweeps the remote handoffs once.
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

use OCA\Hermiq\BackgroundJob\RemoteTaskPollJob;
use OCA\Hermiq\Service\Handoff\HandoffSweep;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The minute poll over remote handoffs.
 */
#[CoversClass(\OCA\Hermiq\BackgroundJob\RemoteTaskPollJob::class)]
class RemoteTaskPollJobCoverageTest extends TestCase {

	public function testEachRunSweepsOnceOnAMinuteInterval(): void {
		$sweep = $this->createMock(HandoffSweep::class);
		$sweep->expects($this->once())->method('run');

		$job = new RemoteTaskPollJob($this->createMock(ITimeFactory::class), $sweep);
		(new ReflectionMethod(RemoteTaskPollJob::class, 'run'))->invoke($job, null);

		$this->assertSame(60, (new ReflectionProperty($job, 'interval'))->getValue($job));
	}//end testEachRunSweepsOnceOnAMinuteInterval()
}//end class
