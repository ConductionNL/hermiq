<?php

/**
 * A path below a person's Files root is walked, creating what is missing.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Files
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
 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-3-the-route-the-saved-file-and-its-mark
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Files;

use OCA\Hermiq\Service\Files\UserFolders;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Existing folders are reused, missing ones and files in the way are replaced
 * by new folders.
 */
#[CoversClass(UserFolders::class)]
final class UserFoldersTest extends TestCase {

	/**
	 * Existing segments are walked without creating anything.
	 *
	 * @return void
	 */
	public function testExistingFoldersAreReused(): void {
		$inner = $this->createMock(type: Folder::class);
		$inner->expects($this->never())->method('newFolder');

		$outer = $this->createMock(type: Folder::class);
		$outer->method('nodeExists')->with('Hermiq')->willReturn(true);
		$outer->method('get')->with('Hermiq')->willReturn($inner);
		$outer->expects($this->never())->method('newFolder');

		self::assertSame(expected: $inner, actual: UserFolders::open(folder: $outer, path: 'Hermiq'));
	}//end testExistingFoldersAreReused()

	/**
	 * A missing segment is created and the walk continues in it.
	 *
	 * @return void
	 */
	public function testMissingSegmentsAreCreated(): void {
		$translations = $this->createStub(type: Folder::class);

		$hermiq = $this->createMock(type: Folder::class);
		$hermiq->method('nodeExists')->with('Translations')->willReturn(false);
		$hermiq->expects($this->once())->method('newFolder')->with('Translations')->willReturn($translations);

		$root = $this->createMock(type: Folder::class);
		$root->method('nodeExists')->with('Hermiq')->willReturn(true);
		$root->method('get')->with('Hermiq')->willReturn($hermiq);

		self::assertSame(expected: $translations, actual: UserFolders::open(folder: $root, path: 'Hermiq/Translations'));
	}//end testMissingSegmentsAreCreated()

	/**
	 * A file where a folder is wanted is not entered: a new folder is made instead.
	 *
	 * @return void
	 */
	public function testAFileInTheWayGetsAFolderMade(): void {
		$created = $this->createStub(type: Folder::class);

		$root = $this->createMock(type: Folder::class);
		$root->method('nodeExists')->with('Hermiq')->willReturn(true);
		$root->method('get')->with('Hermiq')->willReturn($this->createStub(type: File::class));
		$root->expects($this->once())->method('newFolder')->with('Hermiq')->willReturn($created);

		self::assertSame(expected: $created, actual: UserFolders::open(folder: $root, path: 'Hermiq'));
	}//end testAFileInTheWayGetsAFolderMade()
}//end class
