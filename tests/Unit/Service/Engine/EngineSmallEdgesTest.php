<?php

/**
 * Edge branches of small engine helpers: the run tool call counter without a
 * memcache, the turn guard's stop reason and the SQL date-time reformatter.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\RunToolCallCounter;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\Hermiq\Service\Engine\TurnGuard;
use OCA\Hermiq\Service\GuardrailBlockedException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Engine\RunToolCallCounter
 * @covers \OCA\Hermiq\Service\Engine\TurnGuard
 * @covers \OCA\Hermiq\Service\Engine\SanitizesForSaveTrait
 * @covers \OCA\Hermiq\Service\GuardrailBlockedException
 */
class EngineSmallEdgesTest extends TestCase {

	/**
	 * A distributed cache that is not a memcache cannot count, so every call is admitted.
	 *
	 * @return void
	 */
	public function testCounterAdmitsWhenTheCacheIsNotAMemcache(): void {
		$cache   = $this->createMock(ICache::class);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->expects($this->exactly(2))->method('createDistributed')->with('hermiq-run-tool-calls')->willReturn($cache);

		$counter = new RunToolCallCounter(cacheFactory: $factory);

		self::assertTrue($counter->admit(runId: 'run-1', cap: 0));
		self::assertTrue($counter->admit(runId: 'run-1', cap: 0));
	}//end testCounterAdmitsWhenTheCacheIsNotAMemcache()

	/**
	 * An increment the cache refuses admits the call instead of blocking the run.
	 *
	 * @return void
	 */
	public function testCounterAdmitsWhenTheIncrementFails(): void {
		$cache = $this->createMock(IMemcache::class);
		$cache->expects($this->once())->method('add')->with('run-r9', 0, $this->anything());
		$cache->expects($this->once())->method('inc')->with('run-r9')->willReturn(false);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);

		self::assertTrue((new RunToolCallCounter(cacheFactory: $factory))->admit(runId: 'r9', cap: 0));
	}//end testCounterAdmitsWhenTheIncrementFails()

	/**
	 * The guard reports no stop reason until it stops, then the reason it stopped for.
	 *
	 * @return void
	 */
	public function testTurnGuardReportsItsStopReason(): void {
		$guard = new TurnGuard(maxToolCalls: 1);
		self::assertNull($guard->stopReason());
		self::assertNull($guard->admit());
		self::assertSame(TurnGuard::LIMIT_REACHED, $guard->admit());
		self::assertSame(TurnGuard::LIMIT_REACHED, $guard->stopReason());

		$other = new TurnGuard();
		$other->stop(reason: 'halted by owner');
		self::assertSame('halted by owner', $other->stopReason());
	}//end testTurnGuardReportsItsStopReason()

	/**
	 * A string shaped like a SQL date-time that PHP cannot parse is returned unchanged.
	 *
	 * @return void
	 */
	public function testUnparseableSqlDateTimeIsKept(): void {
		$sanitizer = new class {
			use SanitizesForSaveTrait;

			/**
			 * Expose the private sanitizer.
			 *
			 * @param array $data The data.
			 *
			 * @return array
			 */
			public function run(array $data): array {
				return $this->sanitizeForSave(data: $data);
			}//end run()
		};

		$out = $sanitizer->run(data: ['bad' => '2026-13-45 99:99:99', 'good' => '2026-01-02 03:04:05']);

		self::assertSame('2026-13-45 99:99:99', $out['bad']);
		self::assertStringStartsWith('2026-01-02T03:04:05', $out['good']);
	}//end testUnparseableSqlDateTimeIsKept()

	/**
	 * The guardrail exception carries its short reason code.
	 *
	 * @return void
	 */
	public function testGuardrailExceptionExposesItsReason(): void {
		$e = new GuardrailBlockedException(reason: 'prompt_injection');
		self::assertSame('prompt_injection', $e->getReason());
		self::assertSame(422, $e->getCode());
		self::assertStringContainsString('(prompt_injection)', $e->getMessage());
	}//end testGuardrailExceptionExposesItsReason()
}//end class
