<?php

/**
 * Unit tests for NextcloudFileTools.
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use DateTimeImmutable;
use OCA\Hermiq\Mcp\NextcloudFileTools;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Covers the user-scoped file, contact and calendar tools.
 */
class NextcloudFileToolsTest extends TestCase {

	private Folder&MockObject $userFolder;

	private IContactsManager&MockObject $contacts;

	private ICalendarManager&MockObject $calendars;

	private NextcloudFileTools $tools;

	protected function setUp(): void {
		$this->userFolder = $this->createMock(Folder::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($this->userFolder);
		$this->contacts = $this->createMock(IContactsManager::class);
		$this->calendars = $this->createMock(ICalendarManager::class);
		$this->tools = new NextcloudFileTools(rootFolder: $root, contactsManager: $this->contacts, calendarManager: $this->calendars);
	}//end setUp()

	public function testListFilesOfTheRootListsEntries(): void {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('a.txt');
		$file->method('getSize')->willReturn(3);
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn('docs');
		$folder->method('getSize')->willReturn(0);
		$this->userFolder->method('getDirectoryListing')->willReturn([$file, $folder]);

		$result = $this->tools->listFiles(uid: 'u', path: '');

		self::assertSame('/', $result['path']);
		self::assertSame('file', $result['entries'][0]['type']);
		self::assertSame('folder', $result['entries'][1]['type']);
	}//end testListFilesOfTheRootListsEntries()

	public function testListFilesRefusesMissingAndNonFolderPaths(): void {
		$this->userFolder->method('nodeExists')->willReturnMap([['nope', false], ['f.txt', true]]);
		$this->userFolder->method('get')->willReturn($this->createMock(File::class));

		self::assertSame('not_found', $this->tools->listFiles(uid: 'u', path: 'nope')['error']['code']);
		self::assertSame('not_a_folder', $this->tools->listFiles(uid: 'u', path: 'f.txt')['error']['code']);
	}//end testListFilesRefusesMissingAndNonFolderPaths()

	public function testListFilesOfASubfolder(): void {
		$sub = $this->createMock(Folder::class);
		$sub->method('getDirectoryListing')->willReturn([]);
		$this->userFolder->method('nodeExists')->willReturn(true);
		$this->userFolder->method('get')->willReturn($sub);

		self::assertSame(['path' => 'docs', 'entries' => []], $this->tools->listFiles(uid: 'u', path: 'docs'));
	}//end testListFilesOfASubfolder()

	public function testReadFileRejectsEmptyMissingAndNonFile(): void {
		$this->userFolder->method('nodeExists')->willReturnMap([['gone', false], ['dir', true]]);
		$this->userFolder->method('get')->willReturn($this->createMock(Folder::class));

		self::assertStringContainsString('required', json_encode($this->tools->readFile(uid: 'u', path: '/')));
		self::assertStringContainsString('not found', strtolower(json_encode($this->tools->readFile(uid: 'u', path: 'gone'))));
		self::assertStringContainsString('not a file', strtolower(json_encode($this->tools->readFile(uid: 'u', path: 'dir'))));
	}//end testReadFileRejectsEmptyMissingAndNonFile()

	public function testReadFileReturnsAndTruncatesContent(): void {
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturnOnConsecutiveCalls('short', str_repeat('x', 25000));
		$this->userFolder->method('nodeExists')->willReturn(true);
		$this->userFolder->method('get')->willReturn($file);

		$short = $this->tools->readFile(uid: 'u', path: 'a.txt');
		$long = $this->tools->readFile(uid: 'u', path: 'b.txt');

		self::assertSame(['path' => 'a.txt', 'content' => 'short', 'truncated' => false], $short);
		self::assertSame(20000, strlen($long['content']));
		self::assertTrue($long['truncated']);
	}//end testReadFileReturnsAndTruncatesContent()

	public function testSearchContactsRejectsEmptyQueryAndMapsMatches(): void {
		self::assertStringContainsString('required', json_encode($this->tools->searchContacts(query: ' ')));

		$this->contacts->method('search')->willReturn([
			['FN' => 'Ann', 'EMAIL' => ['ann@example.com', 'b@example.com']],
			['FN' => 'Bob', 'EMAIL' => 'bob@example.com'],
			['EMAIL' => null],
		]);

		$result = $this->tools->searchContacts(query: 'a');

		self::assertSame('ann@example.com', $result['results'][0]['email']);
		self::assertSame('bob@example.com', $result['results'][1]['email']);
		self::assertSame('', $result['results'][2]['name']);
	}//end testSearchContactsRejectsEmptyQueryAndMapsMatches()

	public function testListCalendarEventsClampsWindowAndMapsEvents(): void {
		$calendar = $this->createMock(ICalendar::class);
		$calendar->method('getDisplayName')->willReturn('Work');
		$calendar->method('search')->willReturn([
			['objects' => [['SUMMARY' => ['Meet'], 'DTSTART' => [new DateTimeImmutable('2026-12-20T10:00:00+00:00'), []]]]],
			['objects' => []],
		]);
		$this->calendars->method('getCalendarsForPrincipal')->with('principals/users/u')->willReturn([$calendar]);

		$result = $this->tools->listCalendarEvents(uid: 'u', days: 500);

		self::assertSame(90, $result['windowDays']);
		self::assertSame('Work', $result['events'][1]['calendar']);
		self::assertSame('', $result['events'][1]['start']);
	}//end testListCalendarEventsClampsWindowAndMapsEvents()
}//end class
