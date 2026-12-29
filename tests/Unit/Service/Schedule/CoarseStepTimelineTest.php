<?php

/**
 * Hermiq CoarseStepTimeline unit tests (the step list rebuilt from a run's coarse timings).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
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
 * @spec exclude Internal helper of run replay, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use DateTimeImmutable;
use OCA\Hermiq\Service\Schedule\CoarseStepTimeline;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CoarseStepTimeline.
 */
class CoarseStepTimelineTest extends TestCase {

	/**
	 * The legs are laid end to end backwards from the anchor: the LLM leg ends at the anchor and context comes first.
	 *
	 * @return void
	 */
	public function testLegsChainBackwardFromTheAnchor(): void {
		$anchor = new DateTimeImmutable('2026-12-29T12:00:10+00:00');
		$steps  = (new CoarseStepTimeline())->fromTimings(
			['context' => '1.5s', 'history' => '2s', 'llm' => '4s'],
			$anchor
		);

		$this->assertSame(['Context retrieval', 'History build', 'LLM generation'], array_column($steps, 'name'));
		$this->assertSame([0, 1, 2], array_column($steps, 'seq'));
		$this->assertSame([1500, 2000, 4000], array_column($steps, 'durationMs'));
		$this->assertSame('2026-12-29T12:00:10+00:00', $steps[2]['endedAt']);
		$this->assertSame('2026-12-29T12:00:06+00:00', $steps[2]['startedAt']);
		$this->assertSame($steps[2]['startedAt'], $steps[1]['endedAt']);
		$this->assertSame('2026-12-29T12:00:02+00:00', $steps[0]['startedAt']);
		$this->assertSame('ok', $steps[0]['outcome']);
	}//end testLegsChainBackwardFromTheAnchor()

	/**
	 * A leg without a usable timing is left out and the others still chain from the anchor.
	 *
	 * @return void
	 */
	public function testUnusableTimingsAreSkipped(): void {
		$anchor = new DateTimeImmutable('2026-12-29T12:00:10+00:00');
		$steps  = (new CoarseStepTimeline())->fromTimings(
			['context' => 'fast', 'history' => 3, 'llm' => '500ms'],
			$anchor
		);

		$this->assertSame([], $steps);

		$steps = (new CoarseStepTimeline())->fromTimings(['context' => 'fast', 'llm' => '0.25s'], $anchor);
		$this->assertSame(['LLM generation'], array_column($steps, 'name'));
		$this->assertSame(250, $steps[0]['durationMs']);
		$this->assertSame(0, $steps[0]['seq']);
	}//end testUnusableTimingsAreSkipped()

	/**
	 * The timeline includes a tool call only when one of its steps has the tool type.
	 *
	 * @return void
	 */
	public function testIncludesToolCallLooksForAToolStep(): void {
		$timeline = new CoarseStepTimeline();

		$this->assertTrue($timeline->includesToolCall([['type' => 'llm'], ['type' => 'tool']]));
		$this->assertFalse($timeline->includesToolCall([['type' => 'llm'], ['name' => 'x']]));
		$this->assertFalse($timeline->includesToolCall([]));
	}//end testIncludesToolCallLooksForAToolStep()
}//end class
