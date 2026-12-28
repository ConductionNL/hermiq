<?php

/**
 * Pins which queued arguments TalkTurnJob hands to TalkTurnService: only a
 * map with all four turn fields non-empty, passed as strings by name; every
 * other shape is dropped.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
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

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\TalkTurnJob;
use OCA\Hermiq\Service\Talk\TalkTurn;
use OCA\Hermiq\Service\Talk\TalkTurnClaims;
use OCA\Hermiq\Service\Talk\TalkTurnExecutor;
use OCA\Hermiq\Service\Talk\TalkTurnService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The queued Talk turn, argument shape by argument shape.
 */
#[CoversClass(\OCA\Hermiq\BackgroundJob\TalkTurnJob::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurnExecutor::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurnClaims::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\TalkTurn::class)]
final class TalkTurnJobTest extends TestCase {

	/**
	 * A complete turn.
	 *
	 * @var array<string, string>
	 */
	private const TURN = [
		'conversationUuid' => 'conv-1',
		'speakerUid' => 'alice',
		'message' => 'Hallo',
		'roomToken' => 'room-1',
	];

	/**
	 * Run the job with an argument and return the turns the service received.
	 *
	 * @param mixed $argument The queued argument.
	 *
	 * @return array<int, array<int, mixed>> The runTurn calls.
	 */
	private function runJob(mixed $argument): array {
		$calls   = [];
		$service = $this->createMock(TalkTurnService::class);
		$service->method('runTurn')->willReturnCallback(
			static function (TalkTurn $turn) use (&$calls): bool {
				$calls[] = [$turn->conversationUuid, $turn->speakerUid, $turn->message, $turn->roomToken];
				return true;
			}
		);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(false);
		$claims = new TalkTurnClaims($cacheFactory, $this->createMock(IAppConfig::class), $this->createMock(LoggerInterface::class));
		$job = new TalkTurnJob($this->createMock(ITimeFactory::class), new TalkTurnExecutor($claims, $service), $this->createMock(IJobList::class));
		(new ReflectionMethod(TalkTurnJob::class, 'run'))->invoke($job, $argument);

		return $calls;
	}//end runJob()

	/**
	 * Arguments that are not a map never reach the service.
	 *
	 * @return void
	 */
	public function testANonArrayArgumentIsDropped(): void {
		foreach ([null, '', 'conv-1', 42, false] as $argument) {
			$this->assertSame([], $this->runJob($argument), var_export($argument, true));
		}
	}//end testANonArrayArgumentIsDropped()

	/**
	 * A turn missing any one field, or with it empty or null, never reaches the service.
	 *
	 * @return void
	 */
	public function testATurnWithAMissingOrEmptyFieldIsDropped(): void {
		foreach (array_keys(self::TURN) as $field) {
			$missing = self::TURN;
			unset($missing[$field]);
			$this->assertSame([], $this->runJob($missing), $field.' missing');

			foreach (['', null] as $blank) {
				$this->assertSame([], $this->runJob(array_merge(self::TURN, [$field => $blank])), $field.' blank');
			}
		}
	}//end testATurnWithAMissingOrEmptyFieldIsDropped()

	/**
	 * A complete turn is handed on once, field by field, with extra keys
	 * ignored and scalar values passed as strings.
	 *
	 * @return void
	 */
	public function testACompleteTurnIsHandedOnAsStrings(): void {
		$this->assertSame(
			[['conv-1', 'alice', 'Hallo', 'room-1']],
			$this->runJob(['roomToken' => 'room-1', 'message' => 'Hallo', 'speakerUid' => 'alice', 'conversationUuid' => 'conv-1', 'extra' => 'ignored'])
		);

		$this->assertSame(
			[['7', 'alice', '0', '42']],
			$this->runJob(['conversationUuid' => 7, 'speakerUid' => 'alice', 'message' => '0', 'roomToken' => 42])
		);
	}//end testACompleteTurnIsHandedOnAsStrings()

	/**
	 * A turn whose session is busy goes back on the queue; a turn that ran
	 * does not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function testATurnWhoseSessionIsBusyIsRequeued(): void {
		$cache = new \OCA\Hermiq\Tests\Unit\Support\InMemoryMemcache();
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(true);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnArgument(2);
		$claims  = new TalkTurnClaims($cacheFactory, $appConfig, $this->createMock(LoggerInterface::class));
		$service = $this->createMock(TalkTurnService::class);
		$service->method('runTurn')->willReturn(true);

		$turn    = array_merge(self::TURN, ['turnId' => 'turn-2', 'agentId' => 'agent-a', 'after' => 'turn-1', 'afterUntil' => (time() + 360)]);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(TalkTurnJob::class, $turn);
		$job = new TalkTurnJob($this->createMock(ITimeFactory::class), new TalkTurnExecutor($claims, $service), $jobList);
		$run = new ReflectionMethod(TalkTurnJob::class, 'run');

		$run->invoke($job, $turn);

		$claims->markDone(turnId: 'turn-1');
		$run->invoke($job, $turn);
		$this->assertTrue($claims->isDone(turnId: 'turn-2'));
	}//end testATurnWhoseSessionIsBusyIsRequeued()
}//end class
