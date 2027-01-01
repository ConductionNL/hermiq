<?php

/**
 * Hermiq GeneratedImageFiles: reading a provider's image output and saving it.
 *
 * Files is a set of doubles; the step under test is real.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\GeneratedImageFiles;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;

/**
 * Tests for GeneratedImageFiles.
 */
class GeneratedImageFilesTest extends TestCase {

	/**
	 * Bytes are returned as they are, without asking Files.
	 *
	 * @return void
	 */
	public function testBytesAreReturnedAsTheyAre(): void {
		$root = $this->createMock(type: IRootFolder::class);
		$root->expects($this->never())->method('getFirstNodeById');

		$this->assertSame(expected: "\x89PNG", actual: (new GeneratedImageFiles(rootFolder: $root))->outputBytes(output: "\x89PNG"));
	}//end testBytesAreReturnedAsTheyAre()

	/**
	 * A file id is read from Files.
	 *
	 * @return void
	 */
	public function testAFileIdIsReadFromFiles(): void {
		$file = $this->createStub(type: File::class);
		$file->method('getContent')->willReturn('image-bytes');
		$root = $this->createMock(type: IRootFolder::class);
		$root->expects($this->once())->method('getFirstNodeById')->with(42)->willReturn($file);

		$this->assertSame(expected: 'image-bytes', actual: (new GeneratedImageFiles(rootFolder: $root))->outputBytes(output: 42));
	}//end testAFileIdIsReadFromFiles()

	/**
	 * An id that is not a file, an unknown id and any other output give no bytes.
	 *
	 * @return void
	 */
	public function testAnythingElseGivesNoBytes(): void {
		$root = $this->createStub(type: IRootFolder::class);
		$folder = $this->createStub(type: Folder::class);
		$root->method('getFirstNodeById')->willReturnMap([[7, $folder], [8, null]]);
		$images = new GeneratedImageFiles(rootFolder: $root);

		$this->assertNull(actual: $images->outputBytes(output: 7));
		$this->assertNull(actual: $images->outputBytes(output: 8));
		$this->assertNull(actual: $images->outputBytes(output: ['url' => 'x']));
		$this->assertNull(actual: $images->outputBytes(output: null));
	}//end testAnythingElseGivesNoBytes()

	/**
	 * Saving creates the missing folders, picks a free png name and writes the bytes there.
	 *
	 * @return void
	 */
	public function testSavingWritesAPngIntoTheGeneratedImagesFolder(): void {
		$saved = $this->createStub(type: File::class);

		$images = $this->createMock(type: Folder::class);
		$images->expects($this->once())->method('getNonExistingName')
			->with($this->matchesRegularExpression(pattern: '/^image-\d{4}-\d{2}-\d{2}-\d{6}\.png$/'))
			->willReturn('image-free.png');
		$images->expects($this->once())->method('newFile')->with('image-free.png', 'bytes')->willReturn($saved);

		$hermiq = $this->createMock(type: Folder::class);
		$hermiq->expects($this->once())->method('nodeExists')->with('Generated images')->willReturn(false);
		$hermiq->expects($this->once())->method('newFolder')->with('Generated images')->willReturn($images);

		$home = $this->createMock(type: Folder::class);
		$home->expects($this->once())->method('nodeExists')->with('Hermiq')->willReturn(true);
		$home->expects($this->once())->method('get')->with('Hermiq')->willReturn($hermiq);
		$home->expects($this->never())->method('newFolder');

		$root = $this->createMock(type: IRootFolder::class);
		$root->expects($this->once())->method('getUserFolder')->with('alice')->willReturn($home);

		$this->assertSame(expected: $saved, actual: (new GeneratedImageFiles(rootFolder: $root))->save(uid: 'alice', bytes: 'bytes'));
	}//end testSavingWritesAPngIntoTheGeneratedImagesFolder()
}//end class
