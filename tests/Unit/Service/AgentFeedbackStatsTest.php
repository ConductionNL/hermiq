<?php

/**
 * Unit tests for AgentFeedbackStats.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTime;
use OCA\Hermiq\Service\AgentFeedbackStats;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * How feedback is read page by page, kept to the visible agents, tallied, and
 * how the latest low ratings are picked.
 *
 * @covers \OCA\Hermiq\Service\AgentFeedbackStats
 * @uses   \OCA\Hermiq\Service\FeedbackTally
 */
final class AgentFeedbackStatsTest extends TestCase {

	/**
	 * The ObjectService double.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The queries the double was asked.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $queries = [];

	/**
	 * Set up an ObjectService double that answers the given pages in turn.
	 *
	 * @param array<int, array{results: array<int, mixed>, total: int}> $pages The pages, first to last.
	 *
	 * @return AgentFeedbackStats
	 */
	private function stats(array $pages): AgentFeedbackStats {
		$this->objects = $this->createMock(originalClassName: ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->objects->method('searchObjectsPaginated')->willReturnCallback(
			function (array $query) use (&$pages): array {
				$this->queries[] = $query;
				return (array_shift($pages) ?? ['results' => [], 'total' => 0]);
			}
		);

		return new AgentFeedbackStats(objectService: $this->objects);
	}//end stats()

	/**
	 * A feedback object.
	 *
	 * @param array<string, mixed> $data    Its data.
	 * @param string|null          $created When it was created.
	 *
	 * @return ObjectEntity
	 */
	private function feedback(array $data, ?string $created='2026-12-01T10:00:00+00:00'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		if ($created !== null) {
			$entity->setCreated(new DateTime($created));
		}

		return $entity;
	}//end feedback()

	/**
	 * Feedback of visible agents is tallied per agent; rows of hidden agents and other types are left out.
	 *
	 * @return void
	 */
	public function testTheTallyCountsOnlyVisibleAgents(): void {
		$result = $this->stats(
			pages: [
				[
					'results' => [
						$this->feedback(data: ['agentId' => 'a1', 'type' => 'positive']),
						$this->feedback(data: ['agentId' => 'a1', 'type' => 'negative']),
						$this->feedback(data: ['agentId' => 'a2', 'type' => 'positive']),
						$this->feedback(data: ['agentId' => 'hidden', 'type' => 'negative']),
						$this->feedback(data: ['agentId' => 'a1', 'type' => 'neutral']),
						['agentId' => 'a1', 'type' => 'positive'],
					],
					'total'   => 6,
				],
			]
		)->tally(visibleAgents: ['a1' => 'Ada', 'a2' => ''], agentId: null, perAgent: []);

		$this->assertSame(expected: ['positive' => 2, 'negative' => 1, 'helpfulRate' => 0.6667], actual: $result['feedback']);
		$this->assertSame(expected: 1, actual: $result['perAgent']['a1']['positive']);
		$this->assertSame(expected: 1, actual: $result['perAgent']['a1']['negative']);
		$this->assertSame(expected: 'Ada', actual: $result['perAgent']['a1']['name']);
		$this->assertSame(expected: 'a2', actual: $result['perAgent']['a2']['name']);
		$this->assertArrayNotHasKey(key: 'hidden', array: $result['perAgent']);
		$this->assertSame(expected: [['_limit' => 500, '_offset' => 0]], actual: $this->queries);
	}//end testTheTallyCountsOnlyVisibleAgents()

	/**
	 * Pages are read until the total is reached, and one agent's query names that agent.
	 *
	 * @return void
	 */
	public function testFeedbackIsReadPageByPage(): void {
		$page = ['results' => [$this->feedback(data: ['agentId' => 'a1', 'type' => 'positive'])], 'total' => 1200];

		$result = $this->stats(pages: [$page, $page, $page, $page])
			->tally(visibleAgents: ['a1' => 'Ada'], agentId: 'a1', perAgent: []);

		$this->assertSame(expected: [0, 500, 1000], actual: array_column($this->queries, '_offset'));
		$this->assertSame(expected: ['a1', 'a1', 'a1'], actual: array_column($this->queries, 'agentId'));
		$this->assertSame(expected: 3, actual: $result['feedback']['positive']);
	}//end testFeedbackIsReadPageByPage()

	/**
	 * An empty page stops the reading even when the total says there is more.
	 *
	 * @return void
	 */
	public function testAnEmptyPageStopsTheReading(): void {
		$this->stats(pages: [['results' => [], 'total' => 9000]])
			->tally(visibleAgents: ['a1' => 'Ada'], agentId: '', perAgent: []);

		$this->assertSame(expected: [['_limit' => 500, '_offset' => 0]], actual: $this->queries);
	}//end testAnEmptyPageStopsTheReading()

	/**
	 * With no visible agent nothing is read and the tally is empty.
	 *
	 * @return void
	 */
	public function testNoVisibleAgentReadsNothing(): void {
		$result = $this->stats(pages: [])->tally(visibleAgents: [], agentId: null, perAgent: []);

		$this->assertSame(expected: [], actual: $this->queries);
		$this->assertSame(expected: ['positive' => 0, 'negative' => 0, 'helpfulRate' => null], actual: $result['feedback']);
	}//end testNoVisibleAgentReadsNothing()

	/**
	 * Only negative feedback with a comment counts as a low rating, newest first, at most ten.
	 *
	 * @return void
	 */
	public function testTheLatestLowRatingsAreNewestFirstAndCapped(): void {
		$results = [
			$this->feedback(data: ['agentId' => 'a1', 'type' => 'positive', 'comment' => 'Great']),
			$this->feedback(data: ['agentId' => 'a1', 'type' => 'negative', 'comment' => '   ']),
			$this->feedback(data: ['agentId' => 'a2', 'type' => 'negative', 'comment' => 'Other agent']),
		];
		for ($day = 1; $day <= 12; $day++) {
			$results[] = $this->feedback(
				data: ['agentId' => 'a1', 'type' => 'negative', 'comment' => ' Wrong '.$day.' ', 'conversationId' => 'c'.$day],
				created: sprintf('2026-11-%02dT08:00:00+00:00', $day)
			);
		}

		$low = $this->stats(pages: [['results' => $results, 'total' => count($results)]])->latestLowRatings(agentId: 'a1');

		$this->assertCount(expectedCount: 10, haystack: $low);
		$this->assertSame(
			expected: ['comment' => 'Wrong 12', 'date' => '2026-11-12T08:00:00+00:00', 'conversationId' => 'c12'],
			actual: $low[0]
		);
		$this->assertSame(expected: 'Wrong 3', actual: $low[9]['comment']);
	}//end testTheLatestLowRatingsAreNewestFirstAndCapped()

	/**
	 * A feedback object without a creation date gets a null date.
	 *
	 * @return void
	 */
	public function testAMissingCreationDateIsNull(): void {
		$low = $this->stats(
			pages: [['results' => [$this->feedback(data: ['agentId' => 'a1', 'type' => 'negative', 'comment' => 'Slow'], created: null)], 'total' => 1]]
		)->latestLowRatings(agentId: 'a1');

		$this->assertSame(expected: [['comment' => 'Slow', 'date' => null, 'conversationId' => '']], actual: $low);
	}//end testAMissingCreationDateIsNull()
}//end class
