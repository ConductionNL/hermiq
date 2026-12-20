<?php

/**
 * Hermiq EvalFailCapture unit tests (a failed eval case queues a learnings capture).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\BackgroundJob\SkillLearningsCaptureJob;
use OCA\Hermiq\Service\EvalFailCapture;
use OCA\Hermiq\Service\RecordedEvalRun;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for EvalFailCapture.
 */
class EvalFailCaptureTest extends TestCase {

	/**
	 * A recorded run.
	 *
	 * @param string             $status     The run status.
	 * @param array<int, string> $skillsUsed The skills used.
	 *
	 * @return RecordedEvalRun
	 */
	private function recorded(string $status, array $skillsUsed): RecordedEvalRun {
		$entity = new ObjectEntity();
		$entity->setUuid('run-1');
		$recorded               = new RecordedEvalRun(evalRun: $entity, startedAt: new DateTimeImmutable());
		$recorded->status       = $status;
		$recorded->skillsUsed   = $skillsUsed;
		$recorded->agentId      = 'agent-1';
		$recorded->organisation = 'org-a';
		$recorded->results      = [
			['caseIndex' => 0, 'passed' => true],
			['caseIndex' => 1, 'passed' => false],
			['caseIndex' => 2],
			['caseIndex' => 3, 'passed' => false],
		];
		return $recorded;
	}//end recorded()

	/**
	 * Every failed case of a completed run with skills queues one capture, anchored on the run.
	 *
	 * @return void
	 */
	public function testEachFailedCaseQueuesACapture(): void {
		$added   = [];
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(
			static function (string $job, mixed $argument) use (&$added): void {
				$added[] = [$job, $argument];
			}
		);

		(new EvalFailCapture(jobList: $jobList, logger: $this->createMock(LoggerInterface::class)))
			->enqueueEvalFailCaptures($this->recorded('completed', ['skill-1']));

		self::assertCount(2, $added);
		self::assertSame(SkillLearningsCaptureJob::class, $added[0][0]);
		self::assertSame(
			[
				'runId' => 'run-1',
				'scheduleUuid' => 'run-1',
				'agentId' => 'agent-1',
				'skillIds' => ['skill-1'],
				'organisation' => 'org-a',
				'evalFail' => 'run-1#1',
			],
			$added[0][1]
		);
		self::assertSame('run-1#3', $added[1][1]['evalFail']);
	}//end testEachFailedCaseQueuesACapture()

	/**
	 * A run that did not complete, or used no skill, queues nothing.
	 *
	 * @return void
	 */
	public function testNothingQueuedWithoutCompletionOrSkills(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('add');
		$capture = new EvalFailCapture(jobList: $jobList, logger: $this->createMock(LoggerInterface::class));

		$capture->enqueueEvalFailCaptures($this->recorded('failed', ['skill-1']));
		$capture->enqueueEvalFailCaptures($this->recorded('completed', []));
	}//end testNothingQueuedWithoutCompletionOrSkills()

	/**
	 * A queue failure is logged per case and does not stop the run.
	 *
	 * @return void
	 */
	public function testQueueFailureIsLogged(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willThrowException(new RuntimeException('db gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning')->with(self::stringContains('run run-1: db gone'));

		(new EvalFailCapture(jobList: $jobList, logger: $logger))->enqueueEvalFailCaptures($this->recorded('completed', ['skill-1']));
	}//end testQueueFailureIsLogged()
}//end class
