<?php

/**
 * ContextFileReader: which of an agent's context files reach the prompt, as
 * "Source: <path>" blocks, and which are skipped, capped or logged.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-context-system/spec.md#requirement-context-assembly-resolves-object-queries-and-files
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ContextFileReader;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(ContextFileReader::class)]
class ContextFileReaderTest extends TestCase {

	private IRootFolder&MockObject $rootFolder;

	private LoggerInterface&MockObject $logger;

	private Folder&MockObject $folder;

	protected function setUp(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->logger     = $this->createMock(LoggerInterface::class);
		$this->folder     = $this->createMock(Folder::class);
	}//end setUp()

	private function reader(): ContextFileReader {
		return new ContextFileReader(rootFolder: $this->rootFolder, logger: $this->logger);
	}//end reader()

	private function fileWith(string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn($content);

		return $file;
	}//end fileWith()

	private function userHasFiles(array $files): void {
		$this->rootFolder->method('getUserFolder')->willReturn($this->folder);
		$this->folder->method('nodeExists')->willReturnCallback(
			static fn (string $path): bool => isset($files[$path])
		);
		$this->folder->method('get')->willReturnCallback(
			static fn (string $path): mixed => $files[$path]
		);
	}//end userHasFiles()

	public function testNothingIsReadForAnythingButAListOfFiles(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->assertSame([], $this->reader()->resolveFiles(files: 'notes.md', actingUserId: 'sanne'));
		$this->assertSame([], $this->reader()->resolveFiles(files: [], actingUserId: 'sanne'));
	}//end testNothingIsReadForAnythingButAListOfFiles()

	public function testNothingIsReadWithoutAnActingUser(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->assertSame([], $this->reader()->resolveFiles(files: [['path' => 'notes.md']], actingUserId: ''));
	}//end testNothingIsReadWithoutAnActingUser()

	public function testAnUnopenableUserFolderYieldsNothingAndIsLogged(): void {
		$this->rootFolder->method('getUserFolder')->willThrowException(new RuntimeException('no home'));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('could not open the folder for sanne: no home'));

		$this->assertSame([], $this->reader()->resolveFiles(files: [['path' => 'notes.md']], actingUserId: 'sanne'));
	}//end testAnUnopenableUserFolderYieldsNothingAndIsLogged()

	public function testAFileBecomesASourceBlock(): void {
		$this->userHasFiles(['notes.md' => $this->fileWith('Line one')]);

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'notes.md']], actingUserId: 'sanne');

		$this->assertSame(["Source: notes.md\nLine one"], $blocks);
	}//end testAFileBecomesASourceBlock()

	public function testBlocksKeepTheOrderOfTheFiles(): void {
		$this->userHasFiles(['b.md' => $this->fileWith('B'), 'a.md' => $this->fileWith('A')]);

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'b.md'], ['path' => 'a.md']], actingUserId: 'sanne');

		$this->assertSame(["Source: b.md\nB", "Source: a.md\nA"], $blocks);
	}//end testBlocksKeepTheOrderOfTheFiles()

	public function testEntriesWithoutAUsablePathAreSkipped(): void {
		$this->userHasFiles([]);
		$this->folder->expects($this->never())->method('nodeExists');

		$blocks = $this->reader()->resolveFiles(
			files: ['notes.md', ['name' => 'x'], ['path' => ''], ['path' => '//']],
			actingUserId: 'sanne'
		);

		$this->assertSame([], $blocks);
	}//end testEntriesWithoutAUsablePathAreSkipped()

	public function testAMissingFileIsSkippedAndTheRestStillRead(): void {
		$this->userHasFiles(['here.md' => $this->fileWith('Here')]);
		$this->logger->expects($this->once())->method('info')->with($this->stringContains('file not found, skipping: gone.md'));

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'gone.md'], ['path' => 'here.md']], actingUserId: 'sanne');

		$this->assertSame(["Source: here.md\nHere"], $blocks);
	}//end testAMissingFileIsSkippedAndTheRestStillRead()

	public function testAFolderIsNotRead(): void {
		$this->userHasFiles(['docs' => $this->createMock(Folder::class)]);
		$this->logger->expects($this->once())->method('info')->with($this->stringContains('path is not a file, skipping: docs'));

		$this->assertSame([], $this->reader()->resolveFiles(files: [['path' => 'docs']], actingUserId: 'sanne'));
	}//end testAFolderIsNotRead()

	public function testAFileThatFailsToReadIsSkippedAndLogged(): void {
		$broken = $this->createMock(File::class);
		$broken->method('getContent')->willThrowException(new RuntimeException('locked'));
		$this->userHasFiles(['broken.md' => $broken, 'ok.md' => $this->fileWith('Fine')]);
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('could not read file broken.md: locked'));

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'broken.md'], ['path' => 'ok.md']], actingUserId: 'sanne');

		$this->assertSame(["Source: ok.md\nFine"], $blocks);
	}//end testAFileThatFailsToReadIsSkippedAndLogged()

	public function testALongFileIsCappedAtTwentyThousandBytes(): void {
		$this->userHasFiles(['big.md' => $this->fileWith(str_repeat('a', 20000) . 'TAIL')]);
		$this->logger->expects($this->once())->method('info')->with($this->stringContains('file capped at 20000 bytes: big.md'));

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'big.md']], actingUserId: 'sanne');

		$this->assertSame("Source: big.md\n" . str_repeat('a', 20000), $blocks[0]);
	}//end testALongFileIsCappedAtTwentyThousandBytes()

	public function testAFileOfExactlyTheCapIsNotCut(): void {
		$content = str_repeat('b', 20000);
		$this->userHasFiles(['edge.md' => $this->fileWith($content)]);
		$this->logger->expects($this->never())->method('info');

		$blocks = $this->reader()->resolveFiles(files: [['path' => 'edge.md']], actingUserId: 'sanne');

		$this->assertSame("Source: edge.md\n" . $content, $blocks[0]);
	}//end testAFileOfExactlyTheCapIsNotCut()
}//end class
