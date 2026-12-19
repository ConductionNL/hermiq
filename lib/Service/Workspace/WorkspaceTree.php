<?php

/**
 * Hermiq WorkspaceTree
 *
 * The file operations a server-side workspace needs that do not depend on
 * which workspace they serve: unpacking a build archive safely, measuring a
 * tree, reading and writing the workspace's meta.json, and removing a tree.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Workspace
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

namespace OCA\Hermiq\Service\Workspace;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Stateless directory-tree, archive and meta.json operations for ServerSideWorkspaceProvider.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */
final class WorkspaceTree {

	/**
	 * Unpack a build archive into a fresh `<dir>/repo`, refusing a path outside it.
	 *
	 * @param string $archivePath The zip archive.
	 * @param string $dir         The workspace directory.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException When the archive cannot be read or names a path outside the workspace.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
	 */
	public function extractArchive(string $archivePath, string $dir): void {
		$zip = new ZipArchive();
		if (is_file($archivePath) === false || $zip->open($archivePath) !== true) {
			throw new WorkspaceException(errorCode: WorkspaceException::INVALID_ARGUMENT, message: 'The build archive could not be read.');
		}

		try {
			$this->assertArchivePaths(zip: $zip);
			if (is_dir($dir) === true) {
				$this->removeTree(path: $dir);
			}

			mkdir($dir . '/repo', 0700, true);
			if ($zip->extractTo($dir . '/repo') !== true) {
				$this->removeTree(path: $dir);
				throw new WorkspaceException(errorCode: WorkspaceException::INVALID_ARGUMENT, message: 'The build archive could not be read.');
			}
		} finally {
			$zip->close();
		}
	}//end extractArchive()

	/**
	 * Refuse an archive entry that is empty, absolute or climbs out with `..`.
	 *
	 * @param ZipArchive $zip The open archive.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException When an entry names a path outside the workspace.
	 */
	private function assertArchivePaths(ZipArchive $zip): void {
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$name = (string)$zip->getNameIndex($index);
			if ($name === '' || str_starts_with($name, '/') === true || in_array('..', explode('/', $name), true) === true) {
				throw new WorkspaceException(errorCode: WorkspaceException::INVALID_ARGUMENT, message: 'The build archive names a path outside the workspace.');
			}
		}
	}//end assertArchivePaths()

	/**
	 * The size and file count of a tree, its metadata directory included.
	 *
	 * @param string $root The repository root.
	 *
	 * @return array{bytes: int, files: int}
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function usage(string $root): array {
		$bytes = 0;
		$files = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
		);
		foreach ($iterator as $file) {
			$files++;
			$bytes += (int)$file->getSize();
		}

		return ['bytes' => $bytes, 'files' => $files];
	}//end usage()

	/**
	 * Read a workspace's metadata.
	 *
	 * @param string $dir The workspace directory.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function readMeta(string $dir): ?array {
		$file = $dir . '/meta.json';
		if (is_file($file) === false) {
			return null;
		}

		$meta = json_decode((string)file_get_contents($file), true);
		if (is_array($meta) === false) {
			return null;
		}

		return $meta;
	}//end readMeta()

	/**
	 * Write a workspace's metadata.
	 *
	 * @param string               $dir  The workspace directory.
	 * @param array<string, mixed> $meta The metadata.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function writeMeta(string $dir, array $meta): void {
		file_put_contents($dir . '/meta.json', (string)json_encode($meta));
	}//end writeMeta()

	/**
	 * Remove a directory tree without following links out of it.
	 *
	 * @param string $path The directory.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function removeTree(string $path): void {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $file) {
			if ($file->isDir() === true && $file->isLink() === false) {
				rmdir($file->getPathname());
				continue;
			}

			unlink($file->getPathname());
		}

		rmdir($path);
	}//end removeTree()
	/**
	 * The meta with `$tool` recorded, replacing an earlier record of the same
	 * manager and package.
	 *
	 * @param array<string, mixed> $meta The workspace meta.
	 * @param array<string, mixed> $tool The installed tool (manager, package, ...).
	 *
	 * @return array<string, mixed> The updated meta.
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 */
	public function withTool(array $meta, array $tool): array {
		$tools = [];
		foreach ((array)($meta['tools'] ?? []) as $known) {
			$same = (is_array($known) === true
				&& ($known['manager'] ?? null) === ($tool['manager'] ?? null)
				&& ($known['package'] ?? null) === ($tool['package'] ?? null));
			if ($same === false) {
				$tools[] = $known;
			}
		}

		$tools[] = $tool;
		$meta['tools'] = $tools;

		return $meta;
	}//end withTool()
	/**
	 * Whether a workspace directory holds an open workspace: its meta and its checkout.
	 *
	 * @param string $dir The workspace directory.
	 *
	 * @return boolean Whether it is open.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
	 */
	public function isOpen(string $dir): bool {
		return $this->readMeta(dir: $dir) !== null && is_dir($dir . '/repo') === true;
	}//end isOpen()

	/**
	 * The tools recorded as installed in a workspace, in install order.
	 *
	 * @param string $dir The workspace directory.
	 *
	 * @return array<int, array<string, mixed>> The tool records; empty when the workspace has no meta.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-an-agent-owner-can-publish-a-build-that-pins-files-and-installed-tools-req-build-001
	 */
	public function toolsOf(string $dir): array {
		$meta = $this->readMeta(dir: $dir);
		if ($meta === null) {
			return [];
		}

		return array_values(array_filter((array)($meta['tools'] ?? []), 'is_array'));
	}//end toolsOf()
}//end class
