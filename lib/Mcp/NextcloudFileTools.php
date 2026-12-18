<?php

/**
 * Hermiq NextcloudFileTools.
 *
 * The Nextcloud-native file, contact and calendar tool bodies behind
 * HermiqToolProvider.
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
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
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * Nextcloud-native file, contact and calendar read tools.
 *
 * @spec openspec/specs/nc-native-tools/spec.md#requirement-nc-native-capabilities-registered-as-imcptoolprovider-tools
 */
final class NextcloudFileTools {

	/**
	 * Maximum bytes returned by readFile (avoid dumping large binaries into a prompt).
	 *
	 * @var int
	 */
	private const MAX_READ_BYTES = 20000;

	/**
	 * Constructor.
	 *
	 * @param IRootFolder        $rootFolder      The user folders.
	 * @param IContactsManager   $contactsManager The address book.
	 * @param ICalendarManager   $calendarManager The calendars.
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IContactsManager $contactsManager,
		private readonly ICalendarManager $calendarManager,
	) {
	}//end __construct()

	/**
	 * List files in the acting user's folder at $path (IDOR: user folder only).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The folder path relative to the user root.
	 *
	 * @return array<string, mixed> The listing, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	public function listFiles(string $uid, string $path): array {
		$target = $this->listingTarget(userFolder: $this->rootFolder->getUserFolder($uid), path: $path);
		if (($target instanceof Folder) === false) {
			return $target;
		}

		$reportedPath = '/';
		if ($path !== '') {
			$reportedPath = $path;
		}

		return ['path' => $reportedPath, 'entries' => $this->folderEntries(folder: $target)];
	}//end listFiles()

	/**
	 * The folder a listing reads: the user's root for an empty path, else the folder
	 * at the path, or the error for a missing path or one that is not a folder.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param string $path The requested path.
	 *
	 * @return Folder|array<string, mixed> The folder, or an error envelope.
	 */
	private function listingTarget(Folder $userFolder, string $path): Folder|array {
		if (trim($path, '/') === '') {
			return $userFolder;
		}

		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'Path not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof Folder) === false) {
			return $this->error(code: 'not_a_folder', message: 'Path is not a folder.');
		}

		return $node;

	}//end listingTarget()

	/**
	 * Each entry of a folder with its name, type (file or folder) and size.
	 *
	 * @param Folder $folder The folder.
	 *
	 * @return array<int, array<string, mixed>> The entries.
	 */
	private function folderEntries(Folder $folder): array {
		$entries = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$type = 'file';
			if (($node instanceof Folder) === true) {
				$type = 'folder';
			}

			$entries[] = [
				'name' => $node->getName(),
				'type' => $type,
				'size' => $node->getSize(),
			];
		}

		return $entries;

	}//end folderEntries()

	/**
	 * Read a text file from the acting user's folder (IDOR: user folder only; size-capped).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The file path relative to the user root.
	 *
	 * @return array<string, mixed> The content, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	public function readFile(string $uid, string $path): array {
		if (trim($path, '/') === '') {
			return $this->error(code: 'invalid_argument', message: 'A file path is required.');
		}

		$userFolder = $this->rootFolder->getUserFolder($uid);
		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'File not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof File) === false) {
			return $this->error(code: 'not_a_file', message: 'Path is not a file.');
		}

		$content = (string)$node->getContent();
		$truncated = false;
		if (strlen($content) > self::MAX_READ_BYTES) {
			$content = substr($content, 0, self::MAX_READ_BYTES);
			$truncated = true;
		}

		return [
			'path' => $path,
			'content' => $content,
			'truncated' => $truncated,
		];

	}//end readFile()

	/**
	 * Search the acting user's address books (IDOR: IManager uses the user context).
	 *
	 * @param string $query The search term.
	 *
	 * @return array<string, mixed> The matches, or an error envelope.
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md
	 */
	public function searchContacts(string $query): array {
		if (trim($query) === '') {
			return $this->error(code: 'invalid_argument', message: 'A search query is required.');
		}

		$matches = $this->contactsManager->search($query, ['FN', 'EMAIL'], ['limit' => 25]);

		$results = [];
		foreach ($matches as $contact) {
			$email = ($contact['EMAIL'] ?? '');
			if (is_array($email) === true) {
				$email = reset($email);
			}

			$results[] = [
				'name' => (string)($contact['FN'] ?? ''),
				'email' => (string)$email,
			];
		}

		return ['query' => $query, 'results' => $results];
	}//end searchContacts()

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

	/**
	 * Build a structured tool error.
	 *
	 * @param string $code    The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function error(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end error()
}//end class
