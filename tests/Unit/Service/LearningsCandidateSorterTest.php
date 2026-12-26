<?php

/**
 * Unit tests for LearningsCandidateSorter.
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

use OCA\Hermiq\Service\LearningsCandidateSorter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Bucketing of learnings candidates.
 */
#[CoversClass(LearningsCandidateSorter::class)]
class LearningsCandidateSorterTest extends TestCase {

	/**
	 * Every rule lands its candidate in the right bucket.
	 *
	 * @return void
	 */
	public function testSortsEveryCandidateKind(): void {
		$sorter = new LearningsCandidateSorter(
			threshold: 3,
			dateExpired: fn (string $date): bool => $date === 'old',
			lineExpired: fn (string $line): bool => $line === 'stale'
		);
		$enough  = ['raw' => null, 'runs' => ['a', 'b', 'c', 'c'], 'evalFail' => '', 'date' => 'old'];
		$failed  = ['raw' => null, 'runs' => ['a'], 'evalFail' => 'x', 'date' => 'old'];
		$stale   = ['raw' => null, 'runs' => ['a', 'a'], 'evalFail' => '', 'date' => 'old'];
		$fresh   = ['raw' => null, 'runs' => ['a'], 'evalFail' => '', 'date' => 'new'];
		$legacyOld = ['raw' => 'stale', 'runs' => ['a', 'b', 'c'], 'evalFail' => 'x', 'date' => ''];
		$legacyNew = ['raw' => 'fresh', 'runs' => [], 'evalFail' => '', 'date' => ''];

		$sorted = $sorter->sort(candidates: [$enough, $failed, $stale, $fresh, $legacyOld, $legacyNew]);

		$this->assertSame([$enough, $failed], $sorted['promoted']);
		$this->assertSame([$fresh, $legacyNew], $sorted['kept']);
		$this->assertSame(2, $sorted['dropped']);
	}//end testSortsEveryCandidateKind()
}//end class
