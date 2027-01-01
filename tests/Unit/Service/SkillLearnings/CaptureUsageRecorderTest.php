<?php

/**
 * Hermiq capture usage recorder: a learnings capture's tokens land on its schedule's usage.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\SkillLearnings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SkillLearnings;

use OCA\Hermiq\Service\SkillLearnings\CaptureUsage;
use OCA\Hermiq\Service\SkillLearnings\CaptureUsageRecorder;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the capture usage recorder.
 */
#[CoversClass(CaptureUsageRecorder::class)]
#[UsesClass(CaptureUsage::class)]
class CaptureUsageRecorderTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The audit trail mapper double.
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper $audit;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(type: ObjectService::class);
		$this->audit   = $this->createMock(type: AuditTrailMapper::class);
		$this->logger  = $this->createMock(type: LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the recorder under test.
	 *
	 * @param TraceExportQueue|null $queue The trace export queue, or null.
	 *
	 * @return CaptureUsageRecorder
	 */
	private function recorder(?TraceExportQueue $queue=null): CaptureUsageRecorder {
		return new CaptureUsageRecorder(
			objectService: $this->objects,
			auditTrailMapper: $this->audit,
			logger: $this->logger,
			traceExportQueue: $queue
		);
	}//end recorder()

	/**
	 * A usage with the given schedule and token counts.
	 *
	 * @param string $schedule   The schedule uuid.
	 * @param int    $prompt     The prompt tokens.
	 * @param int    $completion The completion tokens.
	 *
	 * @return CaptureUsage
	 */
	private function usage(string $schedule='sched-1', int $prompt=10, int $completion=5): CaptureUsage {
		return new CaptureUsage(
			scheduleUuid: $schedule,
			agentId: 'agent-1',
			runId: 'run-1',
			promptTokens: $prompt,
			completionTokens: $completion
		);
	}//end usage()

	/**
	 * A usage with no schedule, or with no tokens, records nothing and looks nothing up.
	 *
	 * @return void
	 */
	public function testAUsageWithoutAScheduleOrTokensRecordsNothing(): void {
		$this->objects->expects($this->never())->method('find');
		$this->audit->expects($this->never())->method('recordObjectEvent');

		$this->recorder()->record(usage: $this->usage(schedule: ''));
		$this->recorder()->record(usage: $this->usage(prompt: 0, completion: 0));
	}//end testAUsageWithoutAScheduleOrTokensRecordsNothing()

	/**
	 * A usage on a live schedule is written as a run event with its tokens and handed to the export queue.
	 *
	 * @return void
	 */
	public function testAUsageOnALiveScheduleIsRecordedAsARunEvent(): void {
		$schedule = new ObjectEntity();
		$this->objects->method('find')->willReturn($schedule);

		$this->audit->expects($this->once())
			->method('recordObjectEvent')
			->with($this->isInstanceOf(className: ObjectAuditEvent::class));

		$queue = $this->createMock(type: TraceExportQueue::class);
		$queue->expects($this->once())
			->method('enqueueRun')
			->with(
				[
					'status'  => 'skill_capture',
					'runType' => 'skill-capture',
					'runId'   => 'run-1',
					'agentId' => 'agent-1',
					'dryRun'  => false,
					'usage'   => ['promptTokens' => 10, 'completionTokens' => 5],
				],
				'skill'
			)
			->willReturn(true);

		$this->recorder(queue: $queue)->record(usage: $this->usage());
	}//end testAUsageOnALiveScheduleIsRecordedAsARunEvent()

	/**
	 * A schedule that is gone is logged and nothing is recorded.
	 *
	 * @return void
	 */
	public function testAGoneScheduleIsLoggedAndNothingIsRecorded(): void {
		$this->objects->method('find')->willReturn(null);
		$this->audit->expects($this->never())->method('recordObjectEvent');
		$this->logger->expects($this->once())
			->method('info')
			->with($this->stringContains(string: 'schedule sched-1 gone'));

		$this->recorder()->record(usage: $this->usage());
	}//end testAGoneScheduleIsLoggedAndNothingIsRecorded()

	/**
	 * A failure while recording is logged as a warning and never reaches the caller.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedAndSwallowed(): void {
		$this->objects->method('find')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())
			->method('warning')
			->with($this->stringContains(string: 'run run-1: db down'));

		$this->recorder()->record(usage: $this->usage());
	}//end testAFailureIsLoggedAndSwallowed()
}//end class
