<?php

/**
 * Hermiq CalendarTools unit tests (the agent's read-only calendar listing).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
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
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use DateTimeImmutable;
use OCA\Hermiq\Mcp\CalendarTools;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CalendarTools.
 */
class CalendarToolsTest extends TestCase {

	/**
	 * Events of every calendar of the user's principal are listed with their summary and start.
	 *
	 * @return void
	 */
	public function testListsEventsOfEveryCalendar(): void {
		$ranges   = [];
		$calendar = $this->createMock(ICalendar::class);
		$calendar->method('getDisplayName')->willReturn('Work');
		$calendar->method('search')->willReturnCallback(
			static function (string $pattern, array $props, array $options, ?int $limit) use (&$ranges): array {
				$ranges[] = [$options, $limit];
				return [
					['objects' => [['SUMMARY' => ['Stand-up'], 'DTSTART' => [new DateTimeImmutable('2026-12-21T09:00:00+00:00')]]]],
					['objects' => [['DTSTART' => ['not a date']]]],
					[],
				];
			}
		);
		$manager = $this->createMock(IManager::class);
		$manager->expects(self::once())->method('getCalendarsForPrincipal')->with('principals/users/alice')->willReturn([$calendar]);

		$result = (new CalendarTools(calendarManager: $manager))->listCalendarEvents('alice', 7);

		self::assertSame(7, $result['windowDays']);
		self::assertSame(
			[
				['calendar' => 'Work', 'summary' => 'Stand-up', 'start' => '2026-12-21T09:00:00+00:00'],
				['calendar' => 'Work', 'summary' => '', 'start' => ''],
				['calendar' => 'Work', 'summary' => '', 'start' => ''],
			],
			$result['events']
		);
		self::assertSame(50, $ranges[0][1]);
		$range = $ranges[0][0]['timerange'];
		self::assertSame(7, $range['start']->diff($range['end'])->days);
	}//end testListsEventsOfEveryCalendar()

	/**
	 * The window is clamped to 1..90 days.
	 *
	 * @return void
	 */
	public function testWindowIsClamped(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([]);
		$tools = new CalendarTools(calendarManager: $manager);

		self::assertSame(1, $tools->listCalendarEvents('alice', 0)['windowDays']);
		self::assertSame(90, $tools->listCalendarEvents('alice', 365)['windowDays']);
		self::assertSame([], $tools->listCalendarEvents('alice', 3)['events']);
	}//end testWindowIsClamped()
}//end class
