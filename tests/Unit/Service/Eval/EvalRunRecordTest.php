<?php

/**
 * Hermiq EvalRunRecord unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Eval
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

namespace OCA\Hermiq\Tests\Unit\Service\Eval;

use DateTimeImmutable;
use OCA\Hermiq\Service\Eval\EvalRunRecord;
use OCA\Hermiq\Service\Eval\EvalRunScores;
use OCA\Hermiq\Service\Eval\EvalRunSubject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for EvalRunRecord.
 */
class EvalRunRecordTest extends TestCase {
	/**
	 * The record flattens the subject and the scores onto its own fields.
	 *
	 * @return void
	 */
	public function testRecordFlattensSubjectAndScores(): void {
		$started = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
		$ended   = new DateTimeImmutable('2026-12-01T10:05:00+00:00');
		$results = [['case' => 'a', 'passed' => true], ['case' => 'b', 'passed' => false]];

		$record = new EvalRunRecord(
			new EvalRunSubject('dataset-1', 'agent-1', 'org-1', 'version-9'),
			'completed',
			$started,
			$ended,
			new EvalRunScores($results, 0.5, 'fail', 0.75, 10),
			['baselineMode' => 'paired']
		);

		$this->assertSame('dataset-1', $record->datasetId);
		$this->assertSame('agent-1', $record->agentId);
		$this->assertSame('org-1', $record->organisation);
		$this->assertSame('version-9', $record->agentVersionId);
		$this->assertSame($results, $record->results);
		$this->assertSame(0.5, $record->passRate);
		$this->assertSame('fail', $record->regressionGateResult);
		$this->assertSame(0.75, $record->previousPassRate);
		$this->assertSame(10, $record->regressionThresholdPercent);
		$this->assertSame('completed', $record->status);
		$this->assertSame($started, $record->startedAt);
		$this->assertSame($ended, $record->endedAt);
		$this->assertSame(['baselineMode' => 'paired'], $record->extra);
	}

	/**
	 * A first run has no previous pass rate and no version, and extra defaults to empty.
	 *
	 * @return void
	 */
	public function testNullablesAndDefaultExtra(): void {
		$now    = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
		$record = new EvalRunRecord(
			new EvalRunSubject('d', 'a', 'o', null),
			'failed',
			$now,
			$now,
			new EvalRunScores([], 0.0, 'pass', null, 5)
		);

		$this->assertNull($record->agentVersionId);
		$this->assertNull($record->previousPassRate);
		$this->assertSame([], $record->extra);
		$this->assertSame([], $record->results);
		$this->assertSame('failed', $record->status);
	}
}
