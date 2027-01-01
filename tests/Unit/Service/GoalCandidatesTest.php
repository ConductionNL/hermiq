<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\GoalCandidates;
use PHPUnit\Framework\TestCase;

/**
 * The candidate goals of a suggestion keep the caller's goals and the goals as sent, by position.
 *
 * @covers \OCA\Hermiq\Service\GoalCandidates
 */
final class GoalCandidatesTest extends TestCase {
	public function testItKeepsTheOriginalGoalsAndTheGoalsAsSent(): void {
		$candidates = new GoalCandidates([0 => ['id' => 'a'], 1 => 'plain goal'], [0 => 'a', 1 => 'plain goal']);

		$this->assertSame([0 => ['id' => 'a'], 1 => 'plain goal'], $candidates->original);
		$this->assertSame([0 => 'a', 1 => 'plain goal'], $candidates->goals);
	}

	public function testGoalsAsSentKeepTheirPositionsInTheOriginal(): void {
		$candidates = new GoalCandidates([0 => 'x', 1 => ['bad'], 2 => 'z'], [0 => 'x', 2 => 'z']);

		$this->assertSame([0, 2], array_keys($candidates->goals));
		$this->assertSame(3, count($candidates->original));
	}
}
