<?php

/**
 * Unit tests for CourseEvidenceIndexer.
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
 * @spec openspec/specs/course-recommendations/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\Service\CourseEvidenceIndexer;
use PHPUnit\Framework\TestCase;

/**
 * Tests the per-call evidence lookups for course scoring.
 *
 * @spec openspec/specs/course-recommendations/spec.md
 */
class CourseEvidenceIndexerTest extends TestCase {

	/**
	 * Service under test.
	 *
	 * @var CourseEvidenceIndexer
	 */
	private CourseEvidenceIndexer $indexer;

	/**
	 * Set up the service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->indexer = new CourseEvidenceIndexer();
	}//end setUp()

	/**
	 * Build a learner payload with empty defaults.
	 *
	 * @param array<string, array<int, mixed>> $overrides Keys to replace.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	private function learner(array $overrides = []): array {
		return array_merge(
			['courses' => [], 'enrolments' => [], 'xapiStatements' => [], 'goals' => [], 'gapIds' => []],
			$overrides
		);
	}//end learner()

	/**
	 * An empty learner yields empty lookups.
	 *
	 * @return void
	 */
	public function testEmptyLearnerYieldsEmptyLookups(): void {
		$evidence = $this->indexer->index($this->learner(), new DateTimeImmutable('2026-12-01'));

		foreach (['courses', 'excluded', 'continuedParents', 'continuedProgrammes', 'renewalSlugs', 'recent', 'siblings', 'goalHaystacks', 'gaps'] as $key) {
			$this->assertSame([], $evidence[$key], $key);
		}
	}//end testEmptyLearnerYieldsEmptyLookups()

	/**
	 * Courses are keyed by uuid, skip an empty uuid, and a later duplicate wins.
	 *
	 * @return void
	 */
	public function testCoursesKeyedByUuidLaterDuplicateWins(): void {
		$evidence = $this->indexer->index(
			$this->learner(
				[
					'courses' => [
						['_uuid' => 'a', 'title' => 'first'],
						['title' => 'no uuid'],
						['_uuid' => '', 'title' => 'empty uuid'],
						['_uuid' => 'a', 'title' => 'second'],
					],
				]
			),
			new DateTimeImmutable('2026-12-01')
		);

		$this->assertSame(['a'], array_keys($evidence['courses']));
		$this->assertSame('second', $evidence['courses']['a']['title']);
	}//end testCoursesKeyedByUuidLaterDuplicateWins()

	/**
	 * Only active and completed enrolments exclude a course; continued paths follow.
	 *
	 * @return void
	 */
	public function testEnrolmentsExcludeAndContinuePaths(): void {
		$evidence = $this->indexer->index(
			$this->learner(
				[
					'courses' => [
						['_uuid' => 'c1', 'programmeIds' => ['p1', 'p2']],
						['_uuid' => 'c2', 'programmeIds' => ['p3']],
						['_uuid' => 'c3', 'programmeIds' => ['p4']],
					],
					'enrolments' => [
						['courseId' => 'c1', 'lifecycle' => 'active'],
						['courseId' => 'c2', 'lifecycle' => 'dropped'],
						['courseId' => 'c3', 'lifecycle' => 'completed'],
						['courseId' => '', 'lifecycle' => 'active'],
					],
				]
			),
			new DateTimeImmutable('2026-12-01')
		);

		$this->assertSame(['c1', 'c3'], array_keys($evidence['excluded']));
		$this->assertSame(['c1', 'c3'], array_keys($evidence['continuedParents']));
		$this->assertSame(['p1', 'p2', 'p4'], array_keys($evidence['continuedProgrammes']));
	}//end testEnrolmentsExcludeAndContinuePaths()

	/**
	 * Only completed mandatory enrolments contribute a renewal slug.
	 *
	 * @return void
	 */
	public function testRenewalSlugsOnlyFromCompletedMandatory(): void {
		$evidence = $this->indexer->index(
			$this->learner(
				[
					'courses' => [
						['_uuid' => 'm1', 'renewalCourseSlug' => 'renew-m1'],
						['_uuid' => 'm2', 'renewalCourseSlug' => 'renew-m2'],
						['_uuid' => 'm3', 'renewalCourseSlug' => ''],
						['_uuid' => 'm4', 'renewalCourseSlug' => 'renew-m4'],
					],
					'enrolments' => [
						['courseId' => 'm1', 'lifecycle' => 'completed', 'mandatory' => true],
						['courseId' => 'm2', 'lifecycle' => 'active', 'mandatory' => true],
						['courseId' => 'm3', 'lifecycle' => 'completed', 'mandatory' => true],
						['courseId' => 'm4', 'lifecycle' => 'completed', 'mandatory' => false],
					],
				]
			),
			new DateTimeImmutable('2026-12-01')
		);

		$this->assertSame(['renew-m1' => true], $evidence['renewalSlugs']);
	}//end testRenewalSlugsOnlyFromCompletedMandatory()

	/**
	 * Recent statements fall inside the 90 day window; old, empty and unreadable ones do not.
	 *
	 * @return void
	 */
	public function testRecentCoursesUseNinetyDayWindow(): void {
		$evidence = $this->indexer->index(
			$this->learner(
				[
					'xapiStatements' => [
						['courseId' => 'in', 'timestamp' => '2026-10-15T10:00:00+00:00'],
						['courseId' => 'edge', 'timestamp' => '2026-09-02T00:00:00+00:00'],
						['courseId' => 'old', 'timestamp' => '2026-09-01T23:59:59+00:00'],
						['courseId' => 'bad', 'timestamp' => 'not a date at all'],
						['courseId' => 'none'],
						['courseId' => '', 'timestamp' => '2026-11-30T00:00:00+00:00'],
					],
				]
			),
			new DateTimeImmutable('2026-12-01T00:00:00+00:00')
		);

		$this->assertSame(['in', 'edge'], array_keys($evidence['recent']));
	}//end testRecentCoursesUseNinetyDayWindow()

	/**
	 * Siblings group course uuids by parent, goals fold to lower-case haystacks, gaps are stringified.
	 *
	 * @return void
	 */
	public function testSiblingsGoalsAndGaps(): void {
		$evidence = $this->indexer->index(
			$this->learner(
				[
					'courses' => [
						['_uuid' => 's1', 'parentCourseId' => 'P'],
						['_uuid' => 's2', 'parentCourseId' => 'P'],
						['_uuid' => 's3', 'parentCourseId' => ''],
					],
					'goals' => [
						['domain' => 'Security', 'description' => 'Learn PHISHING'],
						['domain' => '', 'description' => ''],
						['description' => 'Only Description'],
					],
					'gapIds' => [7, 'g8'],
				]
			),
			new DateTimeImmutable('2026-12-01')
		);

		$this->assertSame(['P' => ['s1', 's2']], $evidence['siblings']);
		$this->assertSame(['security learn phishing', 'only description'], $evidence['goalHaystacks']);
		$this->assertSame(['7' => true, 'g8' => true], $evidence['gaps']);
	}//end testSiblingsGoalsAndGaps()
}//end class
