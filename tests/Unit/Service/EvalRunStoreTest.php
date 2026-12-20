<?php

/**
 * Hermiq EvalRunStore unit tests (eval runs and paired l5 evidence in OpenRegister).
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

use DateTime;
use DateTimeImmutable;
use OCA\Hermiq\Service\Eval\EvalRunRecord;
use OCA\Hermiq\Service\Eval\EvalRunScores;
use OCA\Hermiq\Service\Eval\EvalRunSubject;
use OCA\Hermiq\Service\EvalRunStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for EvalRunStore.
 */
class EvalRunStoreTest extends TestCase {

	/**
	 * Object service mock.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The store under test.
	 *
	 * @return EvalRunStore
	 */
	private function store(): EvalRunStore {
		return new EvalRunStore(objectService: $this->objects, logger: $this->logger);
	}//end store()

	/**
	 * A stored eval run.
	 *
	 * @param array<string, mixed> $data    The run data.
	 * @param string|null          $created The creation moment.
	 *
	 * @return ObjectEntity
	 */
	private function stored(array $data, ?string $created): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		if ($created !== null) {
			$entity->setCreated(new DateTime($created));
		}

		return $entity;
	}//end stored()

	/**
	 * The previous run is the newest completed run of the same dataset and agent.
	 *
	 * @return void
	 */
	public function testPreviousRunIsTheNewestCompletedMatch(): void {
		$match   = ['datasetId' => 'ds-1', 'agentId' => 'agent-1', 'status' => 'completed'];
		$older   = $this->stored($match, '2026-12-01');
		$newest  = $this->stored($match, '2026-12-10');
		$undated = $this->stored($match, null);
		$this->objects->method('findAll')->willReturn(
			[
				$older,
				$this->stored(['datasetId' => 'ds-1', 'agentId' => 'agent-1', 'status' => 'failed'], '2026-12-15'),
				$this->stored(['datasetId' => 'ds-2', 'agentId' => 'agent-1', 'status' => 'completed'], '2026-12-15'),
				$this->stored(['datasetId' => 'ds-1', 'agentId' => 'agent-2', 'status' => 'completed'], '2026-12-15'),
				['datasetId' => 'ds-1'],
				$newest,
				$undated,
			]
		);

		self::assertSame($newest, $this->store()->findPreviousCompletedRun('ds-1', 'agent-1'));
	}//end testPreviousRunIsTheNewestCompletedMatch()

	/**
	 * No match, or a failing read, gives no previous run.
	 *
	 * @return void
	 */
	public function testNoPreviousRun(): void {
		$this->objects->method('findAll')->willReturnOnConsecutiveCalls([], self::throwException(new RuntimeException('db gone')));
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('db gone'));

		self::assertNull($this->store()->findPreviousCompletedRun('ds-1', 'agent-1'));
		self::assertNull($this->store()->findPreviousCompletedRun('ds-1', 'agent-1'));
	}//end testNoPreviousRun()

	/**
	 * A run is persisted with its organisation in @self and the paired extras merged in.
	 *
	 * @return void
	 */
	public function testPersistEvalRun(): void {
		$saved = new ObjectEntity();
		$this->objects->expects(self::once())->method('saveObject')->with(
			self::callback(
				static fn (array $data): bool => $data['datasetId'] === 'ds-1'
					&& $data['agentVersionId'] === 'v-1'
					&& $data['@self'] === ['organisation' => 'org-a']
					&& $data['startedAt'] === '2026-12-20T01:00:00+00:00'
					&& $data['regressionGateResult'] === 'passed'
					&& $data['baselineMode'] === true
			),
			self::callback(static fn (ObjectSaveOptions $o): bool => $o->target->register === 'hermiq' && $o->target->schema === 'evalrun')
		)->willReturn($saved);

		$record = new EvalRunRecord(
			subject: new EvalRunSubject(datasetId: 'ds-1', agentId: 'agent-1', organisation: 'org-a', agentVersionId: 'v-1'),
			status: 'completed',
			startedAt: new DateTimeImmutable('2026-12-20T01:00:00+00:00'),
			endedAt: new DateTimeImmutable('2026-12-20T01:05:00+00:00'),
			scores: new EvalRunScores(results: [], passRate: 1.0, regressionGateResult: 'passed', previousPassRate: 0.5, regressionThresholdPercent: 10),
			extra: ['baselineMode' => true]
		);

		self::assertSame($saved, $this->store()->persistEvalRun($record));
	}//end testPersistEvalRun()

	/**
	 * A completed paired run writes l5 evidence on each resolvable skill and skips the rest.
	 *
	 * @return void
	 */
	public function testPairedEvidenceIsWrittenOnEachSkill(): void {
		$skill = new ObjectEntity();
		$skill->setObject(['name' => 'triage', 'levelEvidence' => ['l4' => ['ok' => true]]]);
		$this->objects->method('find')->willReturnCallback(
			static function (...$args) use ($skill) {
				$id = $args['id'] ?? $args[0];
				if ($id === 'skill-1') {
					return $skill;
				}

				if ($id === 'skill-3') {
					throw new RuntimeException('boom');
				}

				return null;
			}
		);
		$writes = [];
		$this->objects->method('saveObject')->willReturnCallback(
			static function (...$args) use (&$writes): ObjectEntity {
				$writes[] = [($args['object'] ?? $args[0]), ($args['options'] ?? $args[1])];
				return new ObjectEntity();
			}
		);
		$this->logger->expects(self::exactly(2))->method('warning');

		$this->store()->recordPairedEvidence(
			run: ['datasetId' => 'ds-1', 'mode' => 'joint'],
			outcome: [
				'status' => 'completed',
				'endedAt' => new DateTimeImmutable('2026-12-20T02:00:00+00:00'),
				'paired' => [
					'skillResults' => [
						['skillId' => 'skill-1', 'passRateWith' => 0.75, 'baselineDelta' => 0.25],
						['skillId' => ''],
						['skillId' => 'skill-2'],
						['skillId' => 'skill-3'],
					],
				],
			]
		);

		self::assertCount(1, $writes);
		self::assertSame('skill-1', $writes[0][1]->uuid);
		self::assertSame(['ok' => true], $writes[0][0]['levelEvidence']['l4']);
		self::assertSame(
			['evalDatasetId' => 'ds-1', 'passRate' => 0.75, 'baselineDelta' => 0.25, 'lastValidated' => '2026-12-20T02:00:00+00:00', 'mode' => 'joint'],
			$writes[0][0]['levelEvidence']['l5']
		);
	}//end testPairedEvidenceIsWrittenOnEachSkill()

	/**
	 * A failed or unpaired run writes no evidence.
	 *
	 * @return void
	 */
	public function testNoEvidenceForFailedOrUnpairedRuns(): void {
		$this->objects->expects(self::never())->method('saveObject');

		$this->store()->recordPairedEvidence(run: [], outcome: ['status' => 'completed']);
		$this->store()->recordPairedEvidence(run: [], outcome: ['status' => 'failed', 'paired' => ['skillResults' => [['skillId' => 's']]]]);
	}//end testNoEvidenceForFailedOrUnpairedRuns()

	/**
	 * The recorded run copies the run's usage, skills, agent and organisation.
	 *
	 * @return void
	 */
	public function testRecordedRun(): void {
		$entity    = new ObjectEntity();
		$startedAt = new DateTimeImmutable();
		$recorded  = $this->store()->recordedRun(
			$entity,
			['startedAt' => $startedAt, 'usage' => ['t' => 1], 'skillsUsed' => ['s'], 'agentId' => 'a', 'organisation' => 'o']
		);

		self::assertSame($entity, $recorded->evalRun);
		self::assertSame($startedAt, $recorded->startedAt);
		self::assertSame(['t' => 1], $recorded->usage);
		self::assertSame(['s'], $recorded->skillsUsed);
		self::assertSame('a', $recorded->agentId);
		self::assertSame('o', $recorded->organisation);
	}//end testRecordedRun()
}//end class
