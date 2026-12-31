<?php

/**
 * Unit tests for FileTools::readFile.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\FileTools;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An agent reads `notes/besluit.txt` from Alice's own files: a missing path,
 * a folder and an empty path are refused, a large file is cut at 20000 bytes.
 */
#[CoversClass(\OCA\Hermiq\Mcp\FileTools::class)]
final class FileToolsReadTest extends TestCase {

	/**
	 * The tools over Alice's folder holding the given nodes.
	 *
	 * @param array<string, object> $nodes The nodes by path.
	 *
	 * @return FileTools
	 */
	private function tools(array $nodes): FileTools {
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturnCallback(static fn (string $path): bool => isset($nodes[$path]));
		$folder->method('get')->willReturnCallback(static fn (string $path): object => $nodes[$path]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);

		return new FileTools(rootFolder: $root);
	}//end tools()

	/**
	 * A text file with the given content.
	 *
	 * @param string $content The content.
	 *
	 * @return File
	 */
	private function file(string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getContent')->willReturn($content);

		return $file;
	}//end file()

	/**
	 * A small file comes back whole.
	 *
	 * @return void
	 */
	public function testASmallFileIsReadWhole(): void {
		$result = $this->tools(['notes/besluit.txt' => $this->file('Besluit: toegekend.')])->readFile('alice', 'notes/besluit.txt');

		$this->assertSame(['path' => 'notes/besluit.txt', 'content' => 'Besluit: toegekend.', 'truncated' => false], $result);
	}//end testASmallFileIsReadWhole()

	/**
	 * A large file is cut at 20000 bytes and says so.
	 *
	 * @return void
	 */
	public function testALargeFileIsTruncated(): void {
		$result = $this->tools(['big.txt' => $this->file(str_repeat('a', 20001))])->readFile('alice', 'big.txt');

		$this->assertSame(20000, strlen($result['content']));
		$this->assertTrue($result['truncated']);
	}//end testALargeFileIsTruncated()

	/**
	 * An empty path, a missing path and a folder are refused with their own code.
	 *
	 * @return void
	 */
	public function testAnUnreadablePathIsRefused(): void {
		$tools = $this->tools(['notes' => $this->createMock(Folder::class)]);

		$this->assertSame('invalid_argument', $tools->readFile('alice', '/')['error']['code']);
		$this->assertSame('not_found', $tools->readFile('alice', 'missing.txt')['error']['code']);
		$this->assertSame('not_a_file', $tools->readFile('alice', 'notes')['error']['code']);
	}//end testAnUnreadablePathIsRefused()

	/**
	 * A tool call on behalf of Alice for a file only Bob holds is denied and carries
	 * none of Bob's content: the path is resolved inside the acting user's own
	 * folder and nowhere else.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nc-native-tools/spec.md#scenario-an-agent-tool-call-targets-an-object-outside-the-callers-access
	 */
	public function testAFileOutsideTheCallersAccessIsDeniedWithoutItsContent(): void {
		$bobsFile = $this->createMock(File::class);
		$bobsFile->method('getContent')->willReturn('Bob: salary 4200');
		$bob = $this->createMock(Folder::class);
		$bob->method('nodeExists')->willReturn(true);
		$bob->method('get')->willReturn($bobsFile);

		$alice = $this->createMock(Folder::class);
		$alice->method('nodeExists')->willReturn(false);
		$alice->expects($this->never())->method('get');

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(static fn (string $uid): Folder => ($uid === 'bob' ? $bob : $alice));

		$result = (new FileTools(rootFolder: $root))->readFile('alice', 'salary.txt');

		$this->assertSame('not_found', $result['error']['code']);
		$this->assertStringNotContainsString('4200', json_encode($result, JSON_THROW_ON_ERROR));
	}//end testAFileOutsideTheCallersAccessIsDeniedWithoutItsContent()
}//end class
