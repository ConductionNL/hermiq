<?php

/**
 * Hermiq task calendar object (tools-nextcloud-tasks).
 *
 * Builds a new VTODO and completes an existing one as iCalendar text, without
 * Sabre VObject (the server ships it; this app's vendor tree does not). Building
 * works on text this class writes itself. Completing is a line edit on the
 * user's own object: it removes the four properties it owns from the top-level
 * VTODO and adds them back before that VTODO ends, and every other line,
 * folded continuations and nested alarms included, stays byte for byte. That is
 * a stronger guarantee than parsing and re-serialising, which reorders and
 * refolds what the user wrote.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\NcNative
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-an-agent-can-complete-a-task-without-losing-what-the-user-wrote-req-nctask-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\NcNative;

use DateTimeImmutable;
use DateTimeZone;

/**
 * VTODO text for create and complete.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\NcNative
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-an-agent-can-complete-a-task-without-losing-what-the-user-wrote-req-nctask-003
 */
class TaskCalendarObject {

	/**
	 * The properties completing owns; every other property is left alone.
	 *
	 * @var array<int, string>
	 */
	private const COMPLETION_PROPERTIES = ['STATUS', 'COMPLETED', 'PERCENT-COMPLETE', AgentArtefactMarker::OBJECT_PROPERTY];

	/**
	 * RFC 5545 3.1: content lines are folded at 75 octets.
	 */
	private const FOLD_AT = 75;

	/**
	 * Build a new marked VTODO.
	 *
	 * @param string $taskUid The task's UID.
	 * @param array<string, mixed> $fields summary, description, due (validated ISO-8601), priority.
	 * @param string $markValue The ADR-088 mark value.
	 * @param DateTimeImmutable $now The creation time.
	 *
	 * @return string The iCalendar object.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-an-agent-can-create-a-task-in-the-users-own-list-marked-as-agent-authored-req-nctask-002
	 */
	public function build(string $taskUid, array $fields, string $markValue, DateTimeImmutable $now): string {
		$lines = array_merge(
			['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Conduction//Hermiq//EN', 'BEGIN:VTODO'],
			$this->identityLines(taskUid: $taskUid, now: $now),
			['SUMMARY:' . $this->escape(text: trim((string)($fields['summary'] ?? '')))],
			$this->optionalLines(fields: $fields),
			// ADR-088: the mark sits inside the same object that is stored, so the task
			// cannot exist unmarked even for a moment.
			['STATUS:NEEDS-ACTION', AgentArtefactMarker::OBJECT_PROPERTY . ':' . $markValue, 'END:VTODO', 'END:VCALENDAR']
		);

		return implode("\r\n", array_map(fn (string $line): string => $this->fold(line: $line), $lines)) . "\r\n";

	}//end build()

	/**
	 * The new task's UID and its stamp, created and last-modified times, all now.
	 *
	 * @param string $taskUid The task's UID.
	 * @param DateTimeImmutable $now The creation time.
	 *
	 * @return array<int, string> The content lines.
	 */
	private function identityLines(string $taskUid, DateTimeImmutable $now): array {
		$stamp = $this->utc(moment: $now);

		return ['UID:' . $this->escape(text: $taskUid), 'DTSTAMP:' . $stamp, 'CREATED:' . $stamp, 'LAST-MODIFIED:' . $stamp];

	}//end identityLines()

	/**
	 * The description, due and priority lines, each only when the field is given.
	 *
	 * @param array<string, mixed> $fields description, due (validated ISO-8601), priority.
	 *
	 * @return array<int, string> The content lines.
	 */
	private function optionalLines(array $fields): array {
		$lines = $this->descriptionLines(fields: $fields);

		$due = trim((string)($fields['due'] ?? ''));
		if ($due !== '') {
			$lines[] = $this->dueLine(due: $due);
		}

		$priority = ($fields['priority'] ?? null);
		if (is_numeric($priority) === true) {
			$lines[] = 'PRIORITY:' . (int)$priority;
		}

		return $lines;

	}//end optionalLines()

	/**
	 * The DESCRIPTION line, only when a description is given.
	 *
	 * @param array<string, mixed> $fields The task fields.
	 *
	 * @return array<int, string> Zero or one content line.
	 */
	private function descriptionLines(array $fields): array {
		$description = trim((string)($fields['description'] ?? ''));
		if ($description === '') {
			return [];
		}

		return ['DESCRIPTION:' . $this->escape(text: $description)];

	}//end descriptionLines()

	/**
	 * Complete the first top-level VTODO of an object, or null when it has none.
	 *
	 * @param string $ics The stored object, as the user's client wrote it.
	 * @param string $markValue The ADR-088 mark value.
	 * @param DateTimeImmutable $now The completion time.
	 *
	 * @return string|null The rewritten object, or null when there is no task to complete.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#requirement-an-agent-can-complete-a-task-without-losing-what-the-user-wrote-req-nctask-003
	 */
	public function complete(string $ics, string $markValue, DateTimeImmutable $now): ?string {
		$logical = $this->logicalLines(physical: preg_split('/\r\n|\n/', $ics));
		$start = $this->firstTaskStart(logical: $logical);
		if ($start === null) {
			return null;
		}

		$rewritten = $this->rewriteTask(logical: $logical, start: $start, added: $this->completionLines(markValue: $markValue, now: $now));
		if ($rewritten === null) {
			return null;
		}

		return implode($this->newlineOf(ics: $ics), array_merge(...$rewritten));

	}//end complete()

	/**
	 * The newline the object uses: CRLF when it has one, else LF.
	 *
	 * @param string $ics The stored object.
	 *
	 * @return string The newline.
	 */
	private function newlineOf(string $ics): string {
		if (str_contains($ics, "\r\n") === true) {
			return "\r\n";
		}

		return "\n";

	}//end newlineOf()

	/**
	 * The index of the first BEGIN:VTODO logical line, or null when there is none.
	 *
	 * @param array<int, array<int, string>> $logical The logical lines.
	 *
	 * @return int|null The index.
	 */
	private function firstTaskStart(array $logical): ?int {
		foreach ($logical as $index => $group) {
			if (strtoupper($group[0]) === 'BEGIN:VTODO') {
				return $index;
			}
		}

		return null;

	}//end firstTaskStart()

	/**
	 * The lines completing adds: completed now, at 100%, and marked.
	 *
	 * @param string $markValue The ADR-088 mark value.
	 * @param DateTimeImmutable $now The completion time.
	 *
	 * @return array<int, string> The content lines.
	 */
	private function completionLines(string $markValue, DateTimeImmutable $now): array {
		return [
			'STATUS:COMPLETED',
			'COMPLETED:' . $this->utc(moment: $now),
			'PERCENT-COMPLETE:100',
			AgentArtefactMarker::OBJECT_PROPERTY . ':' . $markValue,
		];

	}//end completionLines()

	/**
	 * Group physical lines into logical content lines: a line that starts with a
	 * space or tab continues the one above it.
	 *
	 * @param array<int, string> $physical The physical lines.
	 *
	 * @return array<int, array<int, string>> The logical lines, each its physical lines.
	 */
	private function logicalLines(array $physical): array {
		$logical = [];
		foreach ($physical as $line) {
			if ($logical !== [] && self::isContinuation(line: $line) === true) {
				$logical[(count($logical) - 1)][] = $line;
				continue;
			}

			$logical[] = [$line];
		}

		return $logical;

	}//end logicalLines()

	/**
	 * Whether a physical line continues the one above it (it starts with a space or tab).
	 *
	 * @param string $line The physical line.
	 *
	 * @return bool True for a folded continuation line.
	 */
	private static function isContinuation(string $line): bool {
		return ($line !== '' && ($line[0] === ' ' || $line[0] === "\t"));

	}//end isContinuation()

	/**
	 * Drop the completion properties of the task that begins at `$start` and add
	 * the new ones before that task ends; every other logical line is kept whole.
	 *
	 * @param array<int, array<int, string>> $logical The logical lines.
	 * @param int $start The index of BEGIN:VTODO.
	 * @param array<int, string> $added The lines to add.
	 *
	 * @return array<int, array<int, string>>|null The rewritten lines, or null when the task never ends.
	 */
	private function rewriteTask(array $logical, int $start, array $added): ?array {
		$depth = 0;
		$count = count($logical);
		for ($index = ($start + 1); $index < $count; $index++) {
			$upper = strtoupper($logical[$index][0]);
			if ($depth === 0 && $upper === 'END:VTODO') {
				array_splice($logical, $index, 0, [$added]);

				return array_values($logical);
			}

			$depth += $this->depthChange(upper: $upper);
			$name = (string)preg_split('/[;:]/', $upper, 2)[0];
			if ($depth === 0 && in_array($name, self::COMPLETION_PROPERTIES, true) === true) {
				$logical[$index] = [];
			}
		}

		return null;

	}//end rewriteTask()

	/**
	 * How a content line changes the component nesting depth.
	 *
	 * @param string $upper The line, upper-cased.
	 *
	 * @return int 1 for BEGIN, -1 for END, 0 otherwise.
	 */
	private function depthChange(string $upper): int {
		if (str_starts_with($upper, 'BEGIN:') === true) {
			return 1;
		}

		if (str_starts_with($upper, 'END:') === true) {
			return -1;
		}

		return 0;

	}//end depthChange()

	/**
	 * The DUE line: a date-only due stays a DATE, a date-time is stored in UTC.
	 *
	 * @param string $due A validated ISO-8601 date or date-time.
	 *
	 * @return string The content line.
	 */
	private function dueLine(string $due): string {
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1) {
			return 'DUE;VALUE=DATE:' . str_replace('-', '', $due);
		}

		return 'DUE:' . $this->utc(moment: new DateTimeImmutable($due));

	}//end dueLine()

	/**
	 * Format a moment as an iCalendar UTC date-time.
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return string The UTC value, e.g. 20260930T103456Z.
	 */
	private function utc(DateTimeImmutable $moment): string {
		return $moment->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');

	}//end utc()

	/**
	 * Escape a TEXT value (RFC 5545 3.3.11).
	 *
	 * @param string $text The raw text.
	 *
	 * @return string The escaped value.
	 */
	private function escape(string $text): string {
		$text = str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $text);

		return str_replace(["\r\n", "\r", "\n"], '\\n', $text);

	}//end escape()

	/**
	 * Fold a content line at 75 octets without splitting a UTF-8 character.
	 *
	 * @param string $line The unfolded line.
	 *
	 * @return string The folded line.
	 */
	private function fold(string $line): string {
		if (strlen($line) <= self::FOLD_AT) {
			return $line;
		}

		return $this->foldLong(line: $line);

	}//end fold()

	/**
	 * Fold a line longer than 75 octets, one UTF-8 character at a time.
	 *
	 * @param string $line The unfolded line.
	 *
	 * @return string The folded line.
	 */
	private function foldLong(string $line): string {
		$folded = '';
		$current = '';
		$limit = self::FOLD_AT;
		foreach (mb_str_split($line, 1, 'UTF-8') as $character) {
			if ((strlen($current) + strlen($character)) > $limit) {
				$folded .= $current . "\r\n ";
				$current = '';
				// A continuation line starts with the space, which counts.
				$limit = (self::FOLD_AT - 1);
			}

			$current .= $character;
		}

		return $folded . $current;

	}//end foldLong()

}//end class
