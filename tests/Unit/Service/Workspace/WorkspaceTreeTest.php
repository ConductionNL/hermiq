<?php

/**
 * Unit tests for WorkspaceTree.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Workspace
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCA\Hermiq\Service\Workspace\WorkspaceTree;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Covers the directory helpers against real temporary directories.
 */
class WorkspaceTreeTest extends TestCase {

	private string $base;

	private WorkspaceTree $tree;

	protected function setUp(): void {
		$this->base = sys_get_temp_dir() . '/hermiq-tree-' . bin2hex(random_bytes(6));
		mkdir($this->base, 0700, true);
		$this->tree = new WorkspaceTree();
	}//end setUp()

	protected function tearDown(): void {
		if (is_dir($this->base) === true) {
			$this->tree->removeTree(path: $this->base);
		}
	}//end tearDown()

	public function testUsageCountsBytesAndFiles(): void {
		mkdir($this->base . '/sub');
		file_put_contents($this->base . '/a.txt', 'abcd');
		file_put_contents($this->base . '/sub/b.txt', 'xy');

		self::assertSame(['bytes' => 6, 'files' => 2], $this->tree->usage(root: $this->base));
	}//end testUsageCountsBytesAndFiles()

	public function testRemoveDeletesTreeButNotLinkTarget(): void {
		$outside = $this->base . '/outside';
		$inside = $this->base . '/inside';
		mkdir($outside);
		mkdir($inside);
		file_put_contents($outside . '/keep.txt', 'keep');
		mkdir($inside . '/nested');
		file_put_contents($inside . '/nested/f.txt', 'f');
		symlink($outside, $inside . '/link');

		$this->tree->removeTree(path: $inside);

		self::assertDirectoryDoesNotExist($inside);
		self::assertFileExists($outside . '/keep.txt');
	}//end testRemoveDeletesTreeButNotLinkTarget()

	public function testExtractArchiveUnpacksIntoRepoDirectory(): void {
		$archive = $this->makeZip(['a/b.txt' => 'hello']);
		$dir = $this->base . '/ws';

		$this->tree->extractArchive(archivePath: $archive, dir: $dir);

		self::assertSame('hello', file_get_contents($dir . '/repo/a/b.txt'));
	}//end testExtractArchiveUnpacksIntoRepoDirectory()

	public function testExtractArchiveReplacesAnExistingWorkspace(): void {
		$dir = $this->base . '/ws';
		mkdir($dir);
		file_put_contents($dir . '/stale.txt', 'old');
		$archive = $this->makeZip(['new.txt' => 'n']);

		$this->tree->extractArchive(archivePath: $archive, dir: $dir);

		self::assertFileDoesNotExist($dir . '/stale.txt');
		self::assertFileExists($dir . '/repo/new.txt');
	}//end testExtractArchiveReplacesAnExistingWorkspace()

	public function testExtractArchiveRejectsMissingFile(): void {
		$this->expectException(WorkspaceException::class);
		$this->tree->extractArchive(archivePath: $this->base . '/nope.zip', dir: $this->base . '/ws');
	}//end testExtractArchiveRejectsMissingFile()

	public function testExtractArchiveRejectsClimbingEntry(): void {
		$archive = $this->makeZip(['x/../../evil.txt' => 'bad']);

		$this->expectException(WorkspaceException::class);
		$this->tree->extractArchive(archivePath: $archive, dir: $this->base . '/ws');
	}//end testExtractArchiveRejectsClimbingEntry()

	public function testExtractArchiveRejectsAbsoluteEntry(): void {
		$archive = $this->makeZip(['/abs.txt' => 'bad']);

		$this->expectException(WorkspaceException::class);
		$this->tree->extractArchive(archivePath: $archive, dir: $this->base . '/ws');
	}//end testExtractArchiveRejectsAbsoluteEntry()

	public function testReadMetaReturnsDecodedArray(): void {
		file_put_contents($this->base . '/meta.json', '{"lifetime":"run","lastUsedAt":5}');

		self::assertSame(['lifetime' => 'run', 'lastUsedAt' => 5], $this->tree->readMeta(dir: $this->base));
	}//end testReadMetaReturnsDecodedArray()

	public function testReadMetaIsNullWhenMissingOrInvalid(): void {
		self::assertNull($this->tree->readMeta(dir: $this->base));

		file_put_contents($this->base . '/meta.json', 'not json');
		self::assertNull($this->tree->readMeta(dir: $this->base));
	}//end testReadMetaIsNullWhenMissingOrInvalid()

	/**
	 * Build a zip with the given name => content entries.
	 *
	 * @param array<string, string> $entries The entries.
	 *
	 * @return string The archive path.
	 */
	private function makeZip(array $entries): string {
		$path = $this->base . '/' . bin2hex(random_bytes(4)) . '.zip';
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE);
		foreach ($entries as $name => $content) {
			$zip->addFromString($name, $content);
		}

		$zip->close();
		return $path;
	}//end makeZip()
}//end class
