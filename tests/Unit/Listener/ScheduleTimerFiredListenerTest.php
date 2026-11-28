<?php

/**
 * Unit tests for ScheduleTimerFiredListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Listener\ScheduleTimerFiredListener;
use OCA\OpenRegister\Db\FlowTimer;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\FlowTimerFiredEvent;
use OCA\OpenRegister\Service\Flow\Timer\TimerFiring;
use OCA\OpenRegister\Service\ObjectService;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A fired hermiq timer runs its once schedule, and only then.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
 */
class ScheduleTimerFiredListenerTest extends TestCase {

	/**
	 * Mock schedule service.
	 *
	 * @var ScheduleServiceInterface&MockObject
	 */
	private ScheduleServiceInterface $scheduleService;

	/**
	 * Mock object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Wire the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->scheduleService = $this->createMock(originalClassName: ScheduleServiceInterface::class);
		$this->objectService = $this->createMock(originalClassName: ObjectService::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
	}//end setUp()

	/**
	 * The listener under test.
	 *
	 * @return ScheduleTimerFiredListener
	 */
	private function listener(): ScheduleTimerFiredListener {
		return new ScheduleTimerFiredListener(
			scheduleService: $this->scheduleService,
			objectService: $this->objectService,
			logger: $this->logger
		);
	}//end listener()

	/**
	 * A fired-timer event.
	 *
	 * @param string $appId The timer's app.
	 * @param string $kind The firing kind.
	 * @param array<string, mixed>|null $metadata The timer metadata.
	 *
	 * @return FlowTimerFiredEvent
	 */
	private function fired(
		string $appId = 'hermiq',
		string $kind = 'expiry',
		?array $metadata = ['hermiq' => ['scheduleId' => 'sched-1']],
	): FlowTimerFiredEvent {
		$timer = new FlowTimer();
		$timer->setUuid('timer-1');
		$timer->setAppId($appId);
		$timer->setMetadata($metadata);

		return new FlowTimerFiredEvent(timer: $timer, firing: new TimerFiring(kind: $kind, transition: 'expiry:none'));
	}//end fired()

	/**
	 * The schedule the object service finds.
	 *
	 * @param array<string, mixed> $payload The schedule payload.
	 *
	 * @return ObjectEntity
	 */
	private function scheduleFound(array $payload): ObjectEntity {
		$schedule = new ObjectEntity();
		$schedule->setUuid('sched-1');
		$schedule->setObject($payload + ['kind' => 'once', 'enabled' => true, 'engineTimerId' => 'timer-1']);
		$this->objectService->method('find')->willReturn($schedule);

		return $schedule;
	}//end scheduleFound()

	/**
	 * The schedule's own timer firing runs it through runNow().
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testTheSchedulesOwnTimerRunsIt(): void {
		$schedule = $this->scheduleFound(payload: []);
		$this->scheduleService->expects($this->once())->method('runNow')->with($this->identicalTo(value: $schedule));

		$this->listener()->handle($this->fired());

	}//end testTheSchedulesOwnTimerRunsIt()

	/**
	 * A leftover timer (the schedule names another timer, or none), a disabled
	 * schedule and a deleted one run nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testALeftoverTimerOrDisabledScheduleRunsNothing(): void {
		$this->scheduleService->expects($this->never())->method('runNow');

		$this->scheduleFound(payload: ['engineTimerId' => 'timer-2']);
		$this->listener()->handle($this->fired());

		$this->setUp();
		$this->scheduleService->expects($this->never())->method('runNow');
		$this->scheduleFound(payload: ['engineTimerId' => '']);
		$this->listener()->handle($this->fired());

		$this->setUp();
		$this->scheduleService->expects($this->never())->method('runNow');
		$this->scheduleFound(payload: ['enabled' => false]);
		$this->listener()->handle($this->fired());

		$this->setUp();
		$this->scheduleService->expects($this->never())->method('runNow');
		$this->objectService->method('find')->willThrowException(new RuntimeException('gone'));
		$this->listener()->handle($this->fired());

	}//end testALeftoverTimerOrDisabledScheduleRunsNothing()

	/**
	 * Foreign timers, rung firings, timers without the hermiq marker and other
	 * events are ignored without a lookup.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testForeignFiringsAreIgnored(): void {
		$this->objectService->expects($this->never())->method('find');
		$this->scheduleService->expects($this->never())->method('runNow');
		$listener = $this->listener();

		$listener->handle($this->fired(appId: 'procest'));
		$listener->handle($this->fired(kind: 'rung'));
		$listener->handle($this->fired(metadata: null));
		$listener->handle($this->fired(metadata: ['hermiq' => ['approvalUuid' => 'a-1']]));
		$listener->handle(new Event());

	}//end testForeignFiringsAreIgnored()

	/**
	 * A run that fails is logged, never thrown into the timer worker.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function testAFailingRunIsLoggedNotThrown(): void {
		$this->scheduleFound(payload: []);
		$this->scheduleService->method('runNow')->willThrowException(new RuntimeException('commit failed'));
		$this->logger->expects($this->once())->method('error')->with($this->stringContains(string: 'commit failed'));

		$this->listener()->handle($this->fired());

	}//end testAFailingRunIsLoggedNotThrown()

	/**
	 * A retry timer runs the schedule whose retry marker names it, and is
	 * refused when only the occurrence marker names it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function testARetryTimerIsMatchedAgainstTheRetryMarker(): void {
		$schedule = new ObjectEntity();
		$schedule->setUuid('sched-1');
		$schedule->setObject(['kind' => 'cron', 'enabled' => true, 'engineFlowId' => 'flow-1', 'engineRetryTimerId' => 'timer-1']);
		$wrong = new ObjectEntity();
		$wrong->setUuid('sched-1');
		$wrong->setObject(['kind' => 'cron', 'enabled' => true, 'engineFlowId' => 'flow-1', 'engineTimerId' => 'timer-1']);
		$this->objectService->method('find')->willReturnOnConsecutiveCalls($schedule, $wrong);
		$this->scheduleService->expects($this->once())->method('runNow')->with($this->identicalTo(value: $schedule));

		$retry = ['hermiq' => ['scheduleId' => 'sched-1', 'clock' => 'retry']];
		$this->listener()->handle($this->fired(metadata: $retry));
		$this->listener()->handle($this->fired(metadata: $retry));

	}//end testARetryTimerIsMatchedAgainstTheRetryMarker()
}//end class
