<?php

/**
 * Hermiq WorkspaceTree.
 *
 * Filesystem helpers for a workspace directory: size, removal, archive unpacking and metadata.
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
 * Stateless helpers over a workspace directory tree.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */
final class WorkspaceTree {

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
	 * Remove a directory tree without following links out of it.
	 *
	 * @param string $path The directory.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function remove(string $path): void {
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
	}//end remove()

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
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function extractArchive(string $archivePath, string $dir): void {
		$zip = new ZipArchive();
		if (is_file($archivePath) === false || $zip->open($archivePath) !== true) {
			throw new WorkspaceException(errorCode: WorkspaceException::INVALID_ARGUMENT, message: 'The build archive could not be read.');
		}

		try {
			$this->assertArchivePaths(zip: $zip);
			if (is_dir($dir) === true) {
				$this->remove(path: $dir);
			}

			mkdir($dir . '/repo', 0700, true);
			if ($zip->extractTo($dir . '/repo') !== true) {
				$this->remove(path: $dir);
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
}//end class
