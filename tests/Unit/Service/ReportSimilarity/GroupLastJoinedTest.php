<?php

/**
 * GroupLastJoined finds the latest join moment.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\ReportSimilarity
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
 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ReportSimilarity;

use OCA\Hermiq\Service\ReportSimilarity\GroupLastJoined;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The newest member join of a report group.
 */
#[CoversClass(\OCA\Hermiq\Service\ReportSimilarity\GroupLastJoined::class)]
final class GroupLastJoinedTest extends TestCase {

	/**
	 * The latest valid joinedAt wins; malformed members and unreadable dates are skipped.
	 */
	public function testTheLatestValidJoinWins(): void {
		$moment = (new GroupLastJoined())->moment(data: [
			'members' => [
				['joinedAt' => '2026-01-05T10:00:00+00:00'],
				'broken',
				['joinedAt' => ''],
				['joinedAt' => 'not a date'],
				['joinedAt' => '2026-03-01T08:30:00+00:00'],
				['joinedAt' => '2026-02-01T00:00:00+00:00'],
				['name' => 'no joinedAt'],
			],
		]);

		$this->assertSame('2026-03-01T08:30:00+00:00', $moment->format('c'));
	}//end testTheLatestValidJoinWins()

	/**
	 * A group without members reports the epoch.
	 */
	public function testNoMembersReportsTheEpoch(): void {
		$this->assertSame(0, (new GroupLastJoined())->moment(data: [])->getTimestamp());
	}//end testNoMembersReportsTheEpoch()
}//end class
