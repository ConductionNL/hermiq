<?php

/**
 * Hermiq: the calendar tool: the acting user's events in the next days.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use OCP\Calendar\IManager as ICalendarManager;

/**
 * Lists the calendar events of the acting user.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class CalendarTools {

	/**
	 * Constructor.
	 *
	 * @param ICalendarManager $calendarManager Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ICalendarManager $calendarManager,
	) {
	}//end __construct()

	/**
	 * List upcoming events from the acting user's calendars (IDOR: user's principal).
	 *
	 * @param string $uid The acting user id.
	 * @param int $days The look-ahead window in days.
	 *
	 * @return array<string, mixed> The events, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-006
	 */
	public function listCalendarEvents(string $uid, int $days): array {
		$window = max(1, min(90, $days));
		$principal = 'principals/users/' . $uid;
		$calendars = $this->calendarManager->getCalendarsForPrincipal($principal);

		$start = new DateTimeImmutable();
		$range = ['timerange' => ['start' => $start, 'end' => $start->add(new DateInterval('P' . $window . 'D'))]];

		$events = [];
		foreach ($calendars as $calendar) {
			foreach ($calendar->search('', [], $range, 50) as $event) {
				$object = ($event['objects'][0] ?? []);
				$events[] = [
					'calendar' => $calendar->getDisplayName(),
					'summary' => (string)($object['SUMMARY'][0] ?? ''),
					'start' => $this->eventStart(value: ($object['DTSTART'][0] ?? null)),
				];
			}
		}

		return ['windowDays' => $window, 'events' => $events];
	}//end listCalendarEvents()

	/**
	 * An event's start as ISO 8601, or '' when it has none.
	 *
	 * CalDAV search returns a once-only property as ONE `[value, parameters]` pair
	 * (CalDavBackend::transformSearchData()), and a date-time value as a
	 * DateTimeInterface, so the value is index 0, not `[0][0]`.
	 *
	 * @param mixed $value The DTSTART value from the search result.
	 *
	 * @return string The start, or ''.
	 */
	private function eventStart(mixed $value): string {
		if ($value instanceof DateTimeInterface) {
			return $value->format(DateTimeInterface::ATOM);
		}

		return '';
	}//end eventStart()
}//end class
