<?php

/**
 * Unit tests for ScheduleEngineNextRunSync.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Schedule\ScheduleEngineNextRunSync;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The engine's next run lands on flow-delegated schedules only.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
 */
class ScheduleEngineNextRunSyncTest extends TestCase {

	/**
	 * The schedule service the sync writes through.
	 *
	 * @var ScheduleServiceInterface&MockObject
	 */
	private ScheduleServiceInterface $scheduleService;

	/**
	 * What the container hands out for OpenRegister's scheduler.
	 *
	 * @var mixed
	 */
	private mixed $scheduler = null;

	/**
	 * Set up the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->scheduleService = $this->createMock(originalClassName: ScheduleServiceInterface::class);
	}//end setUp()

	/**
	 * Build the sync with the current scheduler.
	 *
	 * @return ScheduleEngineNextRunSync
	 */
	private function sync(): ScheduleEngineNextRunSync {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) {
				if ($this->scheduler === null) {
					throw new RuntimeException('no such service: ' . $id);
				}

				return $this->scheduler;
			}
		);

		return new ScheduleEngineNextRunSync(
			scheduleService: $this->scheduleService,
			container: $container,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end sync()

	/**
	 * A scheduler stand-in that answers nextRuns() with a fixed map.
	 *
	 * @param array<string, DateTimeInterface> $runs The next run per flow uuid.
	 *
	 * @return object
	 */
	private function scheduler(array $runs): object {
		return new class($runs) {
			/**
			 * Constructor.
			 *
			 * @param array<string, DateTimeInterface> $runs The answer.
			 */
			public function __construct(private readonly array $runs) {
			}

			/**
			 * The fixed answer.
			 *
			 * @param DateTimeInterface $now Ignored.
			 *
			 * @return array<string, DateTimeInterface>
			 */
			public function nextRuns(DateTimeInterface $now): array {
				return $this->runs;
			}
		};
	}//end scheduler()

	/**
	 * A schedule entity.
	 *
	 * @param string $uuid The uuid.
	 * @param array<string, mixed> $payload The body.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end schedule()

	/**
	 * Only an enabled, flow-delegated schedule whose stored nextRun differs from
	 * the engine's gets the engine's next run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function testOnlyADriftedDelegatedScheduleTakesTheEnginesNextRun(): void {
		$engine = new DateTimeImmutable('2026-11-29T07:00:00+00:00');
		$this->scheduler = $this->scheduler(runs: ['flow-a' => $engine, 'flow-b' => $engine, 'flow-c' => $engine]);
		$drifted = $this->schedule(uuid: 'drifted', payload: ['enabled' => true, 'engineFlowId' => 'flow-a', 'nextRun' => '2026-11-29T06:00:00+00:00']);
		$inStep = $this->schedule(uuid: 'in-step', payload: ['enabled' => true, 'engineFlowId' => 'flow-b', 'nextRun' => '2026-11-29T08:00:00+01:00']);
		$disabled = $this->schedule(uuid: 'disabled', payload: ['enabled' => false, 'engineFlowId' => 'flow-c', 'nextRun' => '2026-11-29T06:00:00+00:00']);
		$local = $this->schedule(uuid: 'local', payload: ['enabled' => true, 'engineFlowId' => '', 'nextRun' => '2026-11-29T06:00:00+00:00']);
		$unknown = $this->schedule(uuid: 'unknown', payload: ['enabled' => true, 'engineFlowId' => 'flow-gone', 'nextRun' => '2026-11-29T06:00:00+00:00']);
		$written = [];
		$this->scheduleService->method('markEngineNextRun')->willReturnCallback(
			static function (ObjectEntity $schedule, DateTimeInterface $nextRun) use (&$written): void {
				$written[(string)$schedule->getUuid()] = $nextRun->format(DATE_ATOM);
			}
		);

		$moved = $this->sync()->syncSchedules(
			schedules: [$drifted, $inStep, $disabled, $local, $unknown, 'not a schedule'],
			now: new DateTimeImmutable('2026-11-29T05:00:00+00:00')
		);

		$this->assertSame(expected: 1, actual: $moved);
		$this->assertSame(expected: ['drifted' => '2026-11-29T07:00:00+00:00'], actual: $written);
	}//end testOnlyADriftedDelegatedScheduleTakesTheEnginesNextRun()

	/**
	 * A delegated schedule without a stored nextRun takes the engine's.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function testAnEmptyNextRunTakesTheEnginesNextRun(): void {
		$this->scheduler = $this->scheduler(runs: ['flow-a' => new DateTimeImmutable('2026-11-29T07:00:00+00:00')]);
		$this->scheduleService->expects($this->once())->method('markEngineNextRun');

		$moved = $this->sync()->syncSchedules(
			schedules: [$this->schedule(uuid: 's', payload: ['enabled' => true, 'engineFlowId' => 'flow-a', 'nextRun' => ''])],
			now: new DateTimeImmutable('2026-11-29T05:00:00+00:00')
		);

		$this->assertSame(expected: 1, actual: $moved);
	}//end testAnEmptyNextRunTakesTheEnginesNextRun()

	/**
	 * An OpenRegister without the scheduler, or without its nextRuns() read,
	 * changes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function testAnOpenRegisterWithoutTheReadChangesNothing(): void {
		$this->scheduleService->expects($this->never())->method('markEngineNextRun');
		$schedules = [$this->schedule(uuid: 's', payload: ['enabled' => true, 'engineFlowId' => 'flow-a', 'nextRun' => ''])];
		$now = new DateTimeImmutable('2026-11-29T05:00:00+00:00');

		$this->assertSame(expected: 0, actual: $this->sync()->syncSchedules(schedules: $schedules, now: $now));

		$this->scheduler = new \stdClass();
		$this->assertSame(expected: 0, actual: $this->sync()->syncSchedules(schedules: $schedules, now: $now));
	}//end testAnOpenRegisterWithoutTheReadChangesNothing()

	/**
	 * A write that fails for one schedule is logged and the next one still moves.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function testAFailedWriteDoesNotStopTheRest(): void {
		$engine = new DateTimeImmutable('2026-11-29T07:00:00+00:00');
		$this->scheduler = $this->scheduler(runs: ['flow-a' => $engine, 'flow-b' => $engine]);
		$this->scheduleService->method('markEngineNextRun')->willReturnCallback(
			static function (ObjectEntity $schedule): void {
				if ($schedule->getUuid() === 'first') {
					throw new RuntimeException('save refused');
				}
			}
		);

		$moved = $this->sync()->syncSchedules(
			schedules: [
				$this->schedule(uuid: 'first', payload: ['enabled' => true, 'engineFlowId' => 'flow-a', 'nextRun' => '']),
				$this->schedule(uuid: 'second', payload: ['enabled' => true, 'engineFlowId' => 'flow-b', 'nextRun' => '']),
			],
			now: new DateTimeImmutable('2026-11-29T05:00:00+00:00')
		);

		$this->assertSame(expected: 1, actual: $moved);
	}//end testAFailedWriteDoesNotStopTheRest()

	/**
	 * An unreadable stored nextRun is replaced by the engine's; a scheduler
	 * whose read answers no list changes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function testAnUnreadableNextRunIsReplacedAndANonListReadChangesNothing(): void {
		$engine = new DateTimeImmutable('2026-11-29T07:00:00+00:00');
		$this->scheduler = $this->scheduler(runs: ['flow-a' => $engine]);
		$written = [];
		$this->scheduleService->method('markEngineNextRun')->willReturnCallback(
			static function (ObjectEntity $schedule, DateTimeInterface $nextRun) use (&$written): void {
				$written[(string)$schedule->getUuid()] = $nextRun->format(DATE_ATOM);
			}
		);
		$schedules = [$this->schedule(uuid: 'garbled', payload: ['enabled' => true, 'engineFlowId' => 'flow-a', 'nextRun' => 'not a date'])];
		$now = new DateTimeImmutable('2026-11-29T05:00:00+00:00');

		$this->assertSame(expected: 1, actual: $this->sync()->syncSchedules(schedules: $schedules, now: $now));
		$this->assertSame(expected: ['garbled' => '2026-11-29T07:00:00+00:00'], actual: $written);

		$this->scheduler = new class {
			/**
			 * A read that answers no list.
			 *
			 * @param DateTimeInterface $now Ignored.
			 *
			 * @return string
			 */
			public function nextRuns(DateTimeInterface $now): string {
				return 'not a list';
			}
		};
		$this->assertSame(expected: 0, actual: $this->sync()->syncSchedules(schedules: $schedules, now: $now));
		$this->assertCount(expectedCount: 1, haystack: $written);
	}//end testAnUnreadableNextRunIsReplacedAndANonListReadChangesNothing()
}//end class
