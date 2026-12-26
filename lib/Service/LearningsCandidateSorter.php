<?php

/**
 * Hermiq: sorts learnings candidates into promoted, kept and expired.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use Closure;

/**
 * Buckets parsed learnings candidates; the expiry checks are handed in.
 *
 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
 */
final class LearningsCandidateSorter {

	/**
	 * Constructor.
	 *
	 * @param int     $threshold   Distinct confirming runs that promote a candidate.
	 * @param Closure $dateExpired Whether a `YYYY-MM-DD` date is beyond the expiry window.
	 * @param Closure $lineExpired Whether an unparseable line carries an expired loose date.
	 */
	public function __construct(
		private readonly int $threshold,
		private readonly Closure $dateExpired,
		private readonly Closure $lineExpired
	) {
	}//end __construct()

	/**
	 * Sort parsed candidates into promoted, kept and expired: a candidate with enough
	 * distinct runs or an eval-fail marker promotes, a stale one drops, the rest stay.
	 * An unparseable line is never promoted; it only ages out by its loose date.
	 *
	 * @param array<int, array<string, mixed>> $candidates The parsed candidates.
	 *
	 * @return array{kept: array<int, array<string, mixed>>, promoted: array<int, array<string, mixed>>, dropped: int}
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-promotion-is-a-mechanical-two-stage-background-pass
	 */
	public function sort(array $candidates): array {
		$kept     = [];
		$promoted = [];
		$dropped  = 0;

		foreach ($candidates as $candidate) {
			$bucket = $this->bucket(candidate: $candidate);
			if ($bucket === 'dropped') {
				$dropped++;
				continue;
			}

			if ($bucket === 'promoted') {
				$promoted[] = $candidate;
				continue;
			}

			$kept[] = $candidate;
		}

		return ['kept' => $kept, 'promoted' => $promoted, 'dropped' => $dropped];
	}//end sort()

	/**
	 * The bucket one candidate lands in: `promoted`, `dropped` or `kept`.
	 *
	 * A parsed candidate is promoted on enough distinct confirming runs or an eval
	 * failure, before expiry is considered; otherwise it is dropped once expired.
	 *
	 * @param array<string, mixed> $candidate One candidate.
	 *
	 * @return string The bucket.
	 */
	private function bucket(array $candidate): string {
		if ($candidate['raw'] !== null) {
			// An unparseable/legacy line is never promoted; it only ages out by its loose date.
			return $this->droppedOrKept(expired: ($this->lineExpired)((string)$candidate['raw']));
		}

		if (count(array_unique($candidate['runs'])) >= $this->threshold || $candidate['evalFail'] !== '') {
			return 'promoted';
		}

		return $this->droppedOrKept(expired: ($this->dateExpired)($candidate['date']));
	}//end bucket()

	/**
	 * Dropped once expired, else kept.
	 *
	 * @param bool $expired Whether the candidate is stale.
	 *
	 * @return string The bucket.
	 */
	private function droppedOrKept(bool $expired): string {
		if ($expired === true) {
			return 'dropped';
		}

		return 'kept';
	}//end droppedOrKept()
}//end class
