<?php

/**
 * TalkPostResponseRunner: work after the response runs once, and a failure is logged, not thrown.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkPostResponseRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The post-response runner.
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkPostResponseRunner::class)]
final class TalkPostResponseRunnerTest extends TestCase {

	/**
	 * Lift the time limit a budgeted run sets on this process.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		set_time_limit(0);
		parent::tearDown();
	}//end tearDown()

	/**
	 * The work runs within its budget.
	 *
	 * @return void
	 */
	public function testTheWorkRuns(): void {
		$ran = 0;
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('error');

		(new TalkPostResponseRunner(logger: $logger))->runAfterResponse(
			work: static function () use (&$ran): void {
				$ran++;
			},
			budgetSeconds: 600
		);

		$this->assertSame(1, $ran);
		$this->assertSame('600', ini_get('max_execution_time'));
	}//end testTheWorkRuns()

	/**
	 * A failing turn is logged with its error and does not escape.
	 *
	 * @return void
	 */
	public function testAFailureIsLogged(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			$this->stringContains('queued job recovers it'),
			$this->callback(static fn (array $c): bool => $c['error'] === 'model down')
		);

		(new TalkPostResponseRunner(logger: $logger))->runAfterResponse(
			work: static function (): void {
				throw new RuntimeException('model down');
			},
			budgetSeconds: 0
		);
	}//end testAFailureIsLogged()

	/**
	 * Deferring registers the work for shutdown rather than running it now.
	 *
	 * @return void
	 */
	public function testDeferDoesNotRunTheWorkNow(): void {
		$ran = false;
		(new TalkPostResponseRunner(logger: $this->createMock(originalClassName: LoggerInterface::class)))->defer(
			work: static function () use (&$ran): void {
				$ran = true;
			},
			budgetSeconds: 0
		);

		$this->assertFalse($ran);
	}//end testDeferDoesNotRunTheWorkNow()
}//end class
