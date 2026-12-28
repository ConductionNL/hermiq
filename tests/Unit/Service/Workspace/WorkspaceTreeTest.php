<?php

/**
 * Tests for WorkspaceTree: archive unpacking, usage, meta and tool records.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Workspace
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCA\Hermiq\Service\Workspace\WorkspaceTree;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * @covers \OCA\Hermiq\Service\Workspace\WorkspaceTree
 */
#[UsesClass(WorkspaceException::class)]
class WorkspaceTreeTest extends TestCase {

	private string $base;

	private WorkspaceTree $tree;

	/**
	 * A scratch directory per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->base = sys_get_temp_dir() . '/hermiq-tree-' . bin2hex(random_bytes(6));
		mkdir($this->base, 0700, true);
		$this->tree = new WorkspaceTree();
	}//end setUp()

	/**
	 * Remove the scratch directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if (is_dir($this->base) === true) {
			$this->tree->removeTree(path: $this->base);
		}
	}//end tearDown()

	/**
	 * Build a zip with the given entries and answer its path.
	 *
	 * @param array<string, string> $entries Entry name to content.
	 *
	 * @return string The archive path.
	 */
	private function zip(array $entries): string {
		$path = $this->base . '/build.zip';
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		foreach ($entries as $name => $content) {
			$zip->addFromString($name, $content);
		}

		$zip->close();

		return $path;
	}//end zip()

	/**
	 * A valid archive unpacks into `<dir>/repo`, replacing an earlier workspace.
	 *
	 * @return void
	 */
	public function testExtractArchiveUnpacksIntoRepo(): void {
		$dir = $this->base . '/ws';
		mkdir($dir, 0700, true);
		file_put_contents($dir . '/stale.txt', 'old');

		$this->tree->extractArchive(archivePath: $this->zip(['src/a.txt' => 'hello']), dir: $dir);

		$this->assertSame('hello', file_get_contents($dir . '/repo/src/a.txt'));
		$this->assertFileDoesNotExist($dir . '/stale.txt');
	}//end testExtractArchiveUnpacksIntoRepo()

	/**
	 * A missing archive is refused.
	 *
	 * @return void
	 */
	public function testExtractArchiveRefusesAMissingFile(): void {
		$this->expectException(WorkspaceException::class);
		$this->tree->extractArchive(archivePath: $this->base . '/none.zip', dir: $this->base . '/ws');
	}//end testExtractArchiveRefusesAMissingFile()

	/**
	 * An entry that climbs out of the workspace is refused and nothing is unpacked.
	 *
	 * @return void
	 */
	public function testExtractArchiveRefusesAPathOutsideTheWorkspace(): void {
		$dir = $this->base . '/ws';
		try {
			$this->tree->extractArchive(archivePath: $this->zip(['a/../../evil.txt' => 'x']), dir: $dir);
			$this->fail('A path outside the workspace must be refused.');
		} catch (WorkspaceException $exception) {
			$this->assertStringContainsString('outside the workspace', $exception->getMessage());
		}

		$this->assertDirectoryDoesNotExist($dir . '/repo');
	}//end testExtractArchiveRefusesAPathOutsideTheWorkspace()

	/**
	 * Usage counts every file and its bytes, nested ones included.
	 *
	 * @return void
	 */
	public function testUsageCountsFilesAndBytes(): void {
		mkdir($this->base . '/root/sub', 0700, true);
		file_put_contents($this->base . '/root/a.txt', '12345');
		file_put_contents($this->base . '/root/sub/b.txt', '123');

		$this->assertSame(['bytes' => 8, 'files' => 2], $this->tree->usage(root: $this->base . '/root'));
	}//end testUsageCountsFilesAndBytes()

	/**
	 * Meta round-trips, and an absent or corrupt file reads as null.
	 *
	 * @return void
	 */
	public function testMetaRoundTripsAndRejectsGarbage(): void {
		$this->assertNull($this->tree->readMeta(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['run' => 'r1']);
		$this->assertSame(['run' => 'r1'], $this->tree->readMeta(dir: $this->base));

		file_put_contents($this->base . '/meta.json', 'not json');
		$this->assertNull($this->tree->readMeta(dir: $this->base));
	}//end testMetaRoundTripsAndRejectsGarbage()

	/**
	 * A workspace is open only with both its meta and its checkout.
	 *
	 * @return void
	 */
	public function testIsOpenNeedsMetaAndCheckout(): void {
		$this->assertFalse($this->tree->isOpen(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['run' => 'r1']);
		$this->assertFalse($this->tree->isOpen(dir: $this->base));

		mkdir($this->base . '/repo');
		$this->assertTrue($this->tree->isOpen(dir: $this->base));
	}//end testIsOpenNeedsMetaAndCheckout()

	/**
	 * A tool record replaces an earlier one of the same manager and package.
	 *
	 * @return void
	 */
	public function testWithToolReplacesTheSameManagerAndPackage(): void {
		$meta = ['tools' => [
			['manager' => 'pip', 'package' => 'csvkit', 'version' => '1'],
			['manager' => 'pip', 'package' => 'jq'],
		]];

		$updated = $this->tree->withTool(meta: $meta, tool: ['manager' => 'pip', 'package' => 'csvkit', 'version' => '2']);

		$this->assertSame(
			[['manager' => 'pip', 'package' => 'jq'], ['manager' => 'pip', 'package' => 'csvkit', 'version' => '2']],
			$updated['tools']
		);
	}//end testWithToolReplacesTheSameManagerAndPackage()

	/**
	 * Tools of a workspace come back in install order; no meta means none.
	 *
	 * @return void
	 */
	public function testToolsOfListsTheRecordedTools(): void {
		$this->assertSame([], $this->tree->toolsOf(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['tools' => [['package' => 'a'], 'junk', ['package' => 'b']]]);
		$this->assertSame([['package' => 'a'], ['package' => 'b']], $this->tree->toolsOf(dir: $this->base));
	}//end testToolsOfListsTheRecordedTools()
}//end class
