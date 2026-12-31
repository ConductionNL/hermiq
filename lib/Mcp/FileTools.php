<?php

/**
 * Hermiq: The file tools: list a folder and read a file as the acting user.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Mcp
 * @package  OCA\Hermiq\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Mcp;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * The file tools: list a folder and read a file as the acting user.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class FileTools {

	/**
	 * Maximum bytes returned by readFile (avoid dumping large binaries into a prompt).
	 *
	 * @var int
	 */
	private const MAX_READ_BYTES = 20000;

	/**
	 * Constructor.
	 *
	 * @param IRootFolder $rootFolder Injected.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRootFolder $rootFolder,
	) {
	}//end __construct()

	/**
	 * List files in the acting user's folder at $path (IDOR: user folder only).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The folder path relative to the user root.
	 *
	 * @return array<string, mixed> The listing, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	public function listFiles(string $uid, string $path): array {
		$target = $this->listingTarget(userFolder: $this->rootFolder->getUserFolder($uid), path: $path);
		if (($target instanceof Folder) === false) {
			return $target;
		}

		$reportedPath = '/';
		if ($path !== '') {
			$reportedPath = $path;
		}

		return ['path' => $reportedPath, 'entries' => $this->folderEntries(folder: $target)];
	}//end listFiles()

	/**
	 * Read a text file from the acting user's folder (IDOR: user folder only; size-capped).
	 *
	 * @param string $uid The acting user id.
	 * @param string $path The file path relative to the user root.
	 *
	 * @return array<string, mixed> The content, or an error envelope.
	 * @spec openspec/specs/nc-native-tools/spec.md#REQ-SPCOV-005
	 */
	public function readFile(string $uid, string $path): array {
		if (trim($path, '/') === '') {
			return $this->error(code: 'invalid_argument', message: 'A file path is required.');
		}

		$userFolder = $this->rootFolder->getUserFolder($uid);
		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'File not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof File) === false) {
			return $this->error(code: 'not_a_file', message: 'Path is not a file.');
		}

		$content = (string)$node->getContent();
		$truncated = false;
		if (strlen($content) > self::MAX_READ_BYTES) {
			$content = substr($content, 0, self::MAX_READ_BYTES);
			$truncated = true;
		}

		return [
			'path' => $path,
			'content' => $content,
			'truncated' => $truncated,
		];

	}//end readFile()

	/**
	 * The folder a listing reads: the user's root for an empty path, else the folder
	 * at the path, or the error for a missing path or one that is not a folder.
	 *
	 * @param Folder $userFolder The acting user's folder.
	 * @param string $path The requested path.
	 *
	 * @return Folder|array<string, mixed> The folder, or an error envelope.
	 */
	private function listingTarget(Folder $userFolder, string $path): Folder|array {
		if (trim($path, '/') === '') {
			return $userFolder;
		}

		if ($userFolder->nodeExists($path) === false) {
			return $this->error(code: 'not_found', message: 'Path not found in your files.');
		}

		$node = $userFolder->get($path);
		if (($node instanceof Folder) === false) {
			return $this->error(code: 'not_a_folder', message: 'Path is not a folder.');
		}

		return $node;

	}//end listingTarget()

	/**
	 * Each entry of a folder with its name, type (file or folder) and size.
	 *
	 * @param Folder $folder The folder.
	 *
	 * @return array<int, array<string, mixed>> The entries.
	 */
	private function folderEntries(Folder $folder): array {
		$entries = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$type = 'file';
			if (($node instanceof Folder) === true) {
				$type = 'folder';
			}

			$entries[] = [
				'name' => $node->getName(),
				'type' => $type,
				'size' => $node->getSize(),
			];
		}

		return $entries;

	}//end folderEntries()

	/**
	 * Build a structured error envelope (a tool call never throws).
	 *
	 * @param string $code    The machine error code.
	 * @param string $message The human-readable message.
	 *
	 * @return array<string, mixed> The error envelope.
	 */
	private function error(string $code, string $message): array {
		return ['error' => ['code' => $code, 'message' => $message]];
	}//end error()
}//end class
