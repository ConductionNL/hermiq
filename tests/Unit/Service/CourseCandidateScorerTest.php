<?php

/**
 * Unit tests for CourseCandidateScorer.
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
 * @spec openspec/changes/ai-course-recommendations/specs/course-recommendations/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\Service\CourseCandidateScorer;
use PHPUnit\Framework\TestCase;

/**
 * Which published courses become candidates, which signals each one matches,
 * what it scores and how the recommendations are ranked.
 *
 * @covers \OCA\Hermiq\Service\CourseCandidateScorer
 * @uses   \OCA\Hermiq\Service\CourseEvidenceIndexer
 */
class CourseCandidateScorerTest extends TestCase {

	/**
	 * A learner with the given courses and evidence; everything else empty.
	 *
	 * @param array<int, array<string, mixed>> $courses The catalogue.
	 * @param array<string, mixed>             $extra   Enrolments, goals, statements or gap ids.
	 *
	 * @return array<string, mixed>
	 */
	private function learner(array $courses, array $extra=[]): array {
		return $extra + [
			'courses'        => $courses,
			'enrolments'     => [],
			'xapiStatements' => [],
			'goals'          => [],
			'gapIds'         => [],
		];
	}//end learner()

	/**
	 * Score a learner at a fixed moment.
	 *
	 * @param array<string, mixed> $learner The learner.
	 *
	 * @return array{candidateCount: int, recommendations: list<array<string, mixed>>}
	 */
	private function score(array $learner): array {
		return (new CourseCandidateScorer())->score(learner: $learner, now: new DateTimeImmutable('2026-06-15T12:00:00+00:00'));
	}//end score()

	/**
	 * Only published courses the learner is not active in or finished count as candidates,
	 * and a candidate without any signal is counted but not recommended.
	 *
	 * @return void
	 */
	public function testOnlyPublishedUnenrolledCoursesAreCandidates(): void {
		$result = $this->score(
			learner: $this->learner(
				courses: [
					['_uuid' => 'draft', 'lifecycle' => 'draft', 'code' => 'D', 'tags' => ['security']],
					['_uuid' => 'done', 'lifecycle' => 'published', 'code' => 'X', 'tags' => ['security']],
					['_uuid' => 'free', 'lifecycle' => 'published', 'code' => 'F', 'tags' => ['cooking']],
					['_uuid' => 'match', 'lifecycle' => 'published', 'code' => 'M', 'name' => 'Security basics', 'tags' => ['Security']],
				],
				extra: [
					'enrolments' => [['courseId' => 'done', 'lifecycle' => 'completed']],
					'goals'      => [['domain' => 'IT', 'description' => 'Learn security']],
				]
			)
		);

		$this->assertSame(expected: 2, actual: $result['candidateCount']);
		$this->assertSame(
			expected: [
				[
					'courseId'       => 'match',
					'courseCode'     => 'M',
					'courseName'     => 'Security basics',
					'score'          => 40.0,
					'matchedSignals' => [CourseCandidateScorer::SIGNAL_GOAL_ALIGNMENT],
					'rank'           => 1,
				],
			],
			actual: $result['recommendations']
		);
	}//end testOnlyPublishedUnenrolledCoursesAreCandidates()

	/**
	 * A course matching every signal lists them in the fixed order and scores their summed weights.
	 *
	 * @return void
	 */
	public function testEverySignalIsListedInOrderAndWeighted(): void {
		$result = $this->score(
			learner: $this->learner(
				courses: [
					['_uuid' => 'base', 'lifecycle' => 'published', 'code' => 'BASE', 'renewalCourseSlug' => 'ALL', 'programmeIds' => ['p1']],
					[
						'_uuid'          => 'all',
						'lifecycle'      => 'published',
						'code'           => 'ALL',
						'tags'           => ['privacy'],
						'parentCourseId' => 'base',
						'competencyIds'  => [7],
					],
				],
				extra: [
					'enrolments'     => [['courseId' => 'base', 'lifecycle' => 'completed', 'mandatory' => true]],
					'goals'          => [['domain' => 'Privacy law']],
					'xapiStatements' => [['courseId' => 'base', 'timestamp' => '2026-06-01T10:00:00+00:00']],
					'gapIds'         => ['7'],
				]
			)
		);

		$this->assertSame(expected: 1, actual: $result['candidateCount']);
		$this->assertSame(
			expected: [
				CourseCandidateScorer::SIGNAL_GOAL_ALIGNMENT,
				CourseCandidateScorer::SIGNAL_CURRICULUM_PATH,
				CourseCandidateScorer::SIGNAL_MANDATORY_RENEWAL,
				CourseCandidateScorer::SIGNAL_ENGAGEMENT_RECENCY,
				CourseCandidateScorer::SIGNAL_COMPETENCY_GAP,
			],
			actual: $result['recommendations'][0]['matchedSignals']
		);
		$this->assertSame(expected: 165.0, actual: $result['recommendations'][0]['score']);
	}//end testEverySignalIsListedInOrderAndWeighted()

	/**
	 * A programme the learner is enrolled in makes its other courses continue the curriculum path.
	 *
	 * @return void
	 */
	public function testAnEnrolledProgrammeContinuesThePath(): void {
		$result = $this->score(
			learner: $this->learner(
				courses: [
					['_uuid' => 'a', 'lifecycle' => 'published', 'code' => 'A', 'programmeIds' => ['prog']],
					['_uuid' => 'b', 'lifecycle' => 'published', 'code' => 'B', 'programmeIds' => ['prog']],
				],
				extra: ['enrolments' => [['courseId' => 'a', 'lifecycle' => 'active']]]
			)
		);

		$this->assertSame(expected: ['b'], actual: array_column($result['recommendations'], 'courseId'));
		$this->assertSame(expected: [CourseCandidateScorer::SIGNAL_CURRICULUM_PATH], actual: $result['recommendations'][0]['matchedSignals']);
	}//end testAnEnrolledProgrammeContinuesThePath()

	/**
	 * Recent activity on a sibling course counts; activity on the candidate itself or older than
	 * the recency window does not.
	 *
	 * @return void
	 */
	public function testRecentActivityOnASiblingCounts(): void {
		$courses = [
			['_uuid' => 'x', 'lifecycle' => 'published', 'code' => 'X', 'parentCourseId' => 'root'],
			['_uuid' => 'y', 'lifecycle' => 'published', 'code' => 'Y', 'parentCourseId' => 'root'],
		];

		$recent  = ['xapiStatements' => [['courseId' => 'x', 'timestamp' => '2026-06-10T00:00:00+00:00']]];
		$sibling = $this->score(learner: $this->learner(courses: $courses, extra: $recent));
		$this->assertSame(expected: ['y'], actual: array_column($sibling['recommendations'], 'courseId'));

		$old   = ['xapiStatements' => [['courseId' => 'x', 'timestamp' => '2026-01-01T00:00:00+00:00']]];
		$stale = $this->score(learner: $this->learner(courses: $courses, extra: $old));
		$this->assertSame(expected: [], actual: $stale['recommendations']);
	}//end testRecentActivityOnASiblingCounts()

	/**
	 * Higher scores rank first, equal scores rank by course code, and ranks count from one.
	 *
	 * @return void
	 */
	public function testRecommendationsAreRankedByScoreThenCode(): void {
		$result = $this->score(
			learner: $this->learner(
				courses: [
					['_uuid' => 'c', 'lifecycle' => 'published', 'code' => 'C', 'tags' => ['data']],
					['_uuid' => 'a', 'lifecycle' => 'published', 'code' => 'A', 'tags' => ['data']],
					['_uuid' => 'g', 'lifecycle' => 'published', 'code' => 'G', 'competencyIds' => ['gap-1'], 'tags' => ['data']],
				],
				extra: [
					'goals'  => [['description' => 'Data skills']],
					'gapIds' => ['gap-1'],
				]
			)
		);

		$this->assertSame(expected: ['G', 'A', 'C'], actual: array_column($result['recommendations'], 'courseCode'));
		$this->assertSame(expected: [65.0, 40.0, 40.0], actual: array_column($result['recommendations'], 'score'));
		$this->assertSame(expected: [1, 2, 3], actual: array_column($result['recommendations'], 'rank'));
	}//end testRecommendationsAreRankedByScoreThenCode()

	/**
	 * Empty tags never match a goal, and without gaps no course closes one.
	 *
	 * @return void
	 */
	public function testEmptyTagsAndNoGapsMatchNothing(): void {
		$result = $this->score(
			learner: $this->learner(
				courses: [['_uuid' => 'e', 'lifecycle' => 'published', 'code' => 'E', 'tags' => ['', null], 'competencyIds' => ['c1']]],
				extra: ['goals' => [['description' => 'anything at all']]]
			)
		);

		$this->assertSame(expected: 1, actual: $result['candidateCount']);
		$this->assertSame(expected: [], actual: $result['recommendations']);
	}//end testEmptyTagsAndNoGapsMatchNothing()
}//end class
