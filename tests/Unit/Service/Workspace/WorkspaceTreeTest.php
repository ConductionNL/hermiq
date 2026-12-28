<?php

/**
 * The workspace tree: archive unpacking and its path guard, usage, meta files, tool records and removal.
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCA\Hermiq\Service\Workspace\WorkspaceTree;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The tree operations over a real temporary directory.
 *
 * @covers \OCA\Hermiq\Service\Workspace\WorkspaceTree
 */
class WorkspaceTreeTest extends TestCase {
	/**
	 * The tree under test.
	 *
	 * @var WorkspaceTree
	 */
	private WorkspaceTree $tree;

	/**
	 * The scratch directory of this test.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * A fresh scratch directory and tree.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->tree = new WorkspaceTree();
		$this->base = sys_get_temp_dir() . '/hermiq-tree-' . bin2hex(random_bytes(6));
		mkdir($this->base, 0700, true);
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
	 * A zip with the given entries, written under the scratch directory.
	 *
	 * @param array<string, string> $entries The entry names and their contents.
	 *
	 * @return string The archive path.
	 */
	private function zip(array $entries): string {
		$path = $this->base . '/build.zip';
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		foreach ($entries as $name => $content) {
			$zip->addFromString($name, $content);
		}

		$zip->close();

		return $path;
	}//end zip()

	/**
	 * An archive is unpacked into the workspace's repo directory.
	 *
	 * @return void
	 */
	public function testAnArchiveIsUnpackedIntoTheRepoDirectory(): void {
		$dir = $this->base . '/ws';
		$this->tree->extractArchive(archivePath: $this->zip(entries: ['src/a.txt' => 'hello', 'b.txt' => 'world']), dir: $dir);

		$this->assertSame(expected: 'hello', actual: file_get_contents($dir . '/repo/src/a.txt'));
		$this->assertSame(expected: 'world', actual: file_get_contents($dir . '/repo/b.txt'));
	}//end testAnArchiveIsUnpackedIntoTheRepoDirectory()

	/**
	 * Unpacking replaces whatever the workspace directory held.
	 *
	 * @return void
	 */
	public function testUnpackingReplacesAnEarlierWorkspace(): void {
		$dir = $this->base . '/ws';
		mkdir($dir . '/repo', 0700, true);
		file_put_contents($dir . '/repo/stale.txt', 'old');

		$this->tree->extractArchive(archivePath: $this->zip(entries: ['new.txt' => 'fresh']), dir: $dir);

		$this->assertFileDoesNotExist(filename: $dir . '/repo/stale.txt');
		$this->assertFileExists(filename: $dir . '/repo/new.txt');
	}//end testUnpackingReplacesAnEarlierWorkspace()

	/**
	 * A missing archive is refused.
	 *
	 * @return void
	 */
	public function testAMissingArchiveIsRefused(): void {
		try {
			$this->tree->extractArchive(archivePath: $this->base . '/nope.zip', dir: $this->base . '/ws');
			$this->fail(message: 'A missing archive must be refused.');
		} catch (WorkspaceException $e) {
			$this->assertSame(expected: WorkspaceException::INVALID_ARGUMENT, actual: $e->getErrorCode());
			$this->assertSame(expected: 'The build archive could not be read.', actual: $e->getMessage());
		}
	}//end testAMissingArchiveIsRefused()

	/**
	 * An entry that climbs out of the workspace is refused, and nothing is unpacked.
	 *
	 * @return void
	 */
	public function testAnEntryThatClimbsOutIsRefused(): void {
		$dir = $this->base . '/ws';
		try {
			$this->tree->extractArchive(archivePath: $this->zip(entries: ['ok.txt' => 'x', 'a/../../evil.txt' => 'y']), dir: $dir);
			$this->fail(message: 'A path outside the workspace must be refused.');
		} catch (WorkspaceException $e) {
			$this->assertSame(expected: WorkspaceException::INVALID_ARGUMENT, actual: $e->getErrorCode());
			$this->assertSame(expected: 'The build archive names a path outside the workspace.', actual: $e->getMessage());
		}

		$this->assertDirectoryDoesNotExist(directory: $dir);
		$this->assertFileDoesNotExist(filename: $this->base . '/evil.txt');
	}//end testAnEntryThatClimbsOutIsRefused()

	/**
	 * An absolute entry is refused.
	 *
	 * @return void
	 */
	public function testAnAbsoluteEntryIsRefused(): void {
		$this->expectException(exception: WorkspaceException::class);
		$this->expectExceptionMessage(message: 'outside the workspace');
		$this->tree->extractArchive(archivePath: $this->zip(entries: ['/etc/evil' => 'y']), dir: $this->base . '/ws');
	}//end testAnAbsoluteEntryIsRefused()

	/**
	 * Usage counts every file and its bytes, nested ones included.
	 *
	 * @return void
	 */
	public function testUsageCountsFilesAndBytes(): void {
		$root = $this->base . '/tree';
		mkdir($root . '/deep/er', 0700, true);
		file_put_contents($root . '/a.txt', '12345');
		file_put_contents($root . '/deep/b.txt', '123');
		file_put_contents($root . '/deep/er/c.txt', '');

		$this->assertSame(expected: ['bytes' => 8, 'files' => 3], actual: $this->tree->usage(root: $root));
	}//end testUsageCountsFilesAndBytes()

	/**
	 * Meta written can be read back; a missing or broken file reads as null.
	 *
	 * @return void
	 */
	public function testMetaRoundTripsAndABrokenFileReadsAsNull(): void {
		$this->assertNull(actual: $this->tree->readMeta(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['id' => 'w1', 'tools' => []]);
		$this->assertSame(expected: ['id' => 'w1', 'tools' => []], actual: $this->tree->readMeta(dir: $this->base));

		file_put_contents($this->base . '/meta.json', 'not json');
		$this->assertNull(actual: $this->tree->readMeta(dir: $this->base));
	}//end testMetaRoundTripsAndABrokenFileReadsAsNull()

	/**
	 * A tool is appended, and an earlier record of the same manager and package is replaced.
	 *
	 * @return void
	 */
	public function testAToolReplacesAnEarlierRecordOfTheSamePackage(): void {
		$meta = ['tools' => [
			['manager' => 'pip', 'package' => 'csvkit', 'version' => '1.0'],
			['manager' => 'npm', 'package' => 'csvkit', 'version' => '9'],
		]];

		$updated = $this->tree->withTool(meta: $meta, tool: ['manager' => 'pip', 'package' => 'csvkit', 'version' => '2.0']);

		$this->assertSame(
			expected: [
				['manager' => 'npm', 'package' => 'csvkit', 'version' => '9'],
				['manager' => 'pip', 'package' => 'csvkit', 'version' => '2.0'],
			],
			actual: $updated['tools']
		);
	}//end testAToolReplacesAnEarlierRecordOfTheSamePackage()

	/**
	 * A workspace is open with its meta and its checkout, and not with either alone.
	 *
	 * @return void
	 */
	public function testAWorkspaceIsOpenOnlyWithMetaAndCheckout(): void {
		$this->assertFalse(condition: $this->tree->isOpen(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['id' => 'w1']);
		$this->assertFalse(condition: $this->tree->isOpen(dir: $this->base));

		mkdir($this->base . '/repo');
		$this->assertTrue(condition: $this->tree->isOpen(dir: $this->base));
	}//end testAWorkspaceIsOpenOnlyWithMetaAndCheckout()

	/**
	 * The recorded tools come back in install order; nothing without meta.
	 *
	 * @return void
	 */
	public function testToolsComeBackInInstallOrder(): void {
		$this->assertSame(expected: [], actual: $this->tree->toolsOf(dir: $this->base));

		$this->tree->writeMeta(dir: $this->base, meta: ['tools' => [['package' => 'a'], 'junk', ['package' => 'b']]]);

		$this->assertSame(expected: [['package' => 'a'], ['package' => 'b']], actual: $this->tree->toolsOf(dir: $this->base));
	}//end testToolsComeBackInInstallOrder()

	/**
	 * Removing a tree does not follow a link out of it.
	 *
	 * @return void
	 */
	public function testRemovingATreeDoesNotFollowALinkOutOfIt(): void {
		$outside = $this->base . '/outside';
		mkdir($outside, 0700, true);
		file_put_contents($outside . '/keep.txt', 'keep');
		$victim = $this->base . '/victim';
		mkdir($victim . '/sub', 0700, true);
		file_put_contents($victim . '/sub/f.txt', 'x');
		symlink($outside, $victim . '/link');

		$this->tree->removeTree(path: $victim);

		$this->assertDirectoryDoesNotExist(directory: $victim);
		$this->assertFileExists(filename: $outside . '/keep.txt');
	}//end testRemovingATreeDoesNotFollowALinkOutOfIt()
}//end class
