<?php

/**
 * Hermiq ContextFileReader.
 *
 * Reads the `files` entries of a Context from the acting user's Nextcloud
 * folder. Split out of ContextAssembler to keep that class within the
 * method-count limit; a failure is logged and skipped, never fatal.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/changes/archive/2026-09-06-agent-context-system/tasks.md#2-contextassembler
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads a Context's file entries from the acting user's folder.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-context-system/tasks.md#2-contextassembler
 */
class ContextFileReader {

	/**
	 * Constructor.
	 *
	 * @param IRootFolder $rootFolder Files root (scoped per acting user).
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Per-file read cap (bytes) — a defensive bound against a pathologically large
	 * file blowing memory, distinct from the charBudget nudge contract: this is
	 * logged, not silently applied (mirrors `HermiqToolProvider::readFile()`).
	 *
	 * @var int
	 */
	private const MAX_FILE_BYTES = 20000;

	/**
	 * Read each `files` entry from the acting user's Nextcloud folder. A missing file,
	 * a path resolving to a folder, or a read failure is skipped (logged) — it never
	 * aborts the whole assembly.
	 *
	 * @param mixed $files The Context's `files` value.
	 * @param string $actingUserId The acting user id.
	 *
	 * @return array<int, string> One formatted block per resolved file.
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) One skip-and-log loop: each per-file
	 *   guard (array shape, non-empty path, exists, is-a-file, size cap, read failure)
	 *   is a single flat condition preserving the never-fatal contract.
	 * @SuppressWarnings(PHPMD.NPathComplexity)      Same: independent skips multiply
	 *   paths without nesting.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-context-system/tasks.md#2-contextassembler
	 */
	public function resolveFiles(mixed $files, string $actingUserId): array {
		if (is_array($files) === false || $files === [] || $actingUserId === '') {
			return [];
		}

		$userFolder = $this->openUserFolder(actingUserId: $actingUserId);
		if ($userFolder === null) {
			return [];
		}

		return $this->readFiles(userFolder: $userFolder, files: $files);
	}//end resolveFiles()

	/**
	 * Open the acting user's Nextcloud folder; a failure is logged.
	 *
	 * @param string $actingUserId The acting user id.
	 *
	 * @return Folder|null The user's folder, or null when it cannot be opened.
	 */
	private function openUserFolder(string $actingUserId): ?Folder {
		try {
			return $this->rootFolder->getUserFolder($actingUserId);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq ContextAssembler could not open the folder for %s: %s', $actingUserId, $e->getMessage()),
				['exception' => $e]
			);
			return null;
		}

	}//end openUserFolder()

	/**
	 * Read every `files` entry from the user's folder, skipping the ones that yield nothing.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param array<mixed> $files The Context's `files` entries.
	 *
	 * @return array<int, string> One formatted block per resolved file.
	 */
	private function readFiles(Folder $userFolder, array $files): array {
		$blocks = [];
		foreach ($files as $file) {
			$block = $this->resolveFile(userFolder: $userFolder, file: $file);
			if ($block !== null) {
				$blocks[] = $block;
			}
		}

		return $blocks;

	}//end readFiles()

	/**
	 * Resolve one `files` entry; an entry without a usable path yields nothing.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param mixed $file One `files` entry.
	 *
	 * @return string|null The `Source:` block, or null when skipped.
	 */
	private function resolveFile(Folder $userFolder, mixed $file): ?string {
		if (is_array($file) === false) {
			return null;
		}

		$path = (string)($file['path'] ?? '');
		if (trim($path, '/') === '') {
			return null;
		}

		return $this->readFileBlock(userFolder: $userFolder, path: $path);

	}//end resolveFile()

	/**
	 * Read one file into a `Source: {path}` block; a read failure is logged.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param string $path The file path inside the folder.
	 *
	 * @return string|null The block, or null when the file is missing, not a file or unreadable.
	 */
	private function readFileBlock(Folder $userFolder, string $path): ?string {
		try {
			$content = $this->readFileContent(userFolder: $userFolder, path: $path);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq ContextAssembler could not read file %s: %s', $path, $e->getMessage()),
				['exception' => $e]
			);
			return null;
		}

		if ($content === null) {
			return null;
		}

		return sprintf("Source: %s\n%s", $path, $content);

	}//end readFileBlock()

	/**
	 * The content of one file, capped at the per-file read limit; a missing path or a
	 * path that is not a file is logged and yields null.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param string $path The file path inside the folder.
	 *
	 * @return string|null The (capped) content, or null when skipped.
	 */
	private function readFileContent(Folder $userFolder, string $path): ?string {
		if ($userFolder->nodeExists($path) === false) {
			$this->logger->info(sprintf('Hermiq ContextAssembler: file not found, skipping: %s', $path));
			return null;
		}

		$node = $userFolder->get($path);
		if (($node instanceof File) === false) {
			$this->logger->info(sprintf('Hermiq ContextAssembler: path is not a file, skipping: %s', $path));
			return null;
		}

		return $this->capFileContent(content: (string)$node->getContent(), path: $path);

	}//end readFileContent()

	/**
	 * Cap file content at the per-file read limit, logging when it was cut.
	 *
	 * @param string $content The file content.
	 * @param string $path The file path (for the log line).
	 *
	 * @return string The content, at most MAX_FILE_BYTES long.
	 */
	private function capFileContent(string $content, string $path): string {
		if (strlen($content) <= self::MAX_FILE_BYTES) {
			return $content;
		}

		$capped = substr($content, 0, self::MAX_FILE_BYTES);
		$this->logger->info(sprintf('Hermiq ContextAssembler: file capped at %d bytes: %s', self::MAX_FILE_BYTES, $path));
		return $capped;

	}//end capFileContent()
}//end class
