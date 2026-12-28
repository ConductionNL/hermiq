<?php

/**
 * Unit tests for GroupLastJoined.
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
 * @spec openspec/specs/report-similarity/spec.md#scenario-an-old-report-is-out-of-scope
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ReportSimilarity;

use OCA\Hermiq\Service\ReportSimilarity\GroupLastJoined;
use PHPUnit\Framework\TestCase;

/**
 * Tests for reading when a group last gained a member.
 *
 * @spec openspec/specs/report-similarity/spec.md#scenario-an-old-report-is-out-of-scope
 */
class GroupLastJoinedTest extends TestCase {

	/**
	 * The latest joinedAt across the members wins.
	 *
	 * @return void
	 */
	public function testTheLatestJoinWins(): void {
		$moment = (new GroupLastJoined())->moment(data: [
			'members' => [
				['joinedAt' => '2026-01-05T10:00:00+00:00'],
				['joinedAt' => '2026-03-01T08:30:00+00:00'],
				['joinedAt' => '2026-02-10T00:00:00+00:00'],
			],
		]);

		$this->assertSame(expected: '2026-03-01T08:30:00+00:00', actual: $moment->format(format: 'c'));
	}//end testTheLatestJoinWins()

	/**
	 * A group without members is treated as beginning of time, so it counts as closed.
	 *
	 * @return void
	 */
	public function testNoMembersIsTheEpoch(): void {
		$this->assertSame(expected: 0, actual: (new GroupLastJoined())->moment(data: [])->getTimestamp());
		$this->assertSame(expected: 0, actual: (new GroupLastJoined())->moment(data: ['members' => []])->getTimestamp());
	}//end testNoMembersIsTheEpoch()

	/**
	 * Entries that are not arrays, have no timestamp or an unreadable one are skipped, not fatal.
	 *
	 * @return void
	 */
	public function testUnreadableEntriesAreSkipped(): void {
		$moment = (new GroupLastJoined())->moment(data: [
			'members' => [
				'not-an-array',
				['joinedAt' => ''],
				['name' => 'no timestamp'],
				['joinedAt' => 'definitely not a date'],
				['joinedAt' => '2026-02-02T12:00:00+00:00'],
			],
		]);

		$this->assertSame(expected: '2026-02-02T12:00:00+00:00', actual: $moment->format(format: 'c'));
	}//end testUnreadableEntriesAreSkipped()

	/**
	 * Only unreadable entries leave the group at beginning of time (fails closed).
	 *
	 * @return void
	 */
	public function testOnlyUnreadableEntriesFailClosed(): void {
		$moment = (new GroupLastJoined())->moment(data: ['members' => [['joinedAt' => 'garbage'], 42]]);

		$this->assertSame(expected: 0, actual: $moment->getTimestamp());
	}//end testOnlyUnreadableEntriesFailClosed()
}//end class
