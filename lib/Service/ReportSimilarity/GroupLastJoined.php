<?php

/**
 * Hermiq GroupLastJoined.
 *
 * When a report group last gained a member, which is what keeps it open for new
 * reports of its type.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\ReportSimilarity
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
 * @spec openspec/specs/report-similarity/spec.md#scenario-an-old-report-is-out-of-scope
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\ReportSimilarity;

use DateTimeImmutable;
use Throwable;

/**
 * Reads the moment a group last gained a member from its stored data.
 *
 * @spec openspec/specs/report-similarity/spec.md#scenario-an-old-report-is-out-of-scope
 */
final class GroupLastJoined {
	/**
	 * When a group last gained a member, which is what keeps it open. A group with
	 * no readable timestamp is treated as beginning of time and therefore closed:
	 * failing closed here means an extra group, never a wrong merge.
	 *
	 * @param array<string, mixed> $data The group's data.
	 *
	 * @return DateTimeImmutable The moment.
	 *
	 * @spec openspec/specs/report-similarity/spec.md#scenario-an-old-report-is-out-of-scope
	 */
	public function moment(array $data): DateTimeImmutable {
		$latest = new DateTimeImmutable('@0');

		foreach ((array)($data['members'] ?? []) as $member) {
			$moment = $this->joinedAt(member: $member);
			if ($moment !== null && $moment > $latest) {
				$latest = $moment;
			}
		}//end foreach

		return $latest;
	}//end moment()

	/**
	 * The moment one member joined, or null when it is absent or unreadable.
	 *
	 * @param mixed $member A stored member.
	 *
	 * @return DateTimeImmutable|null
	 */
	private function joinedAt(mixed $member): DateTimeImmutable|null {
		if (is_array($member) === false || (string)($member['joinedAt'] ?? '') === '') {
			return null;
		}

		$joinedAt = (string)$member['joinedAt'];

		try {
			return new DateTimeImmutable($joinedAt);
		} catch (Throwable $e) {
			return null;
		}
	}//end joinedAt()
}//end class
