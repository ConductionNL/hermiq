<?php

/**
 * Hermiq GitHubCommitWriter.
 *
 * Lands one commit on a repository for FederatedStorePublisher, through
 * OpenRegister's federated config engine (`publishFiles()`, which resolves the
 * branch tip, uploads the blobs, builds the tree on the tip's tree and moves the
 * branch). This class only names the files: the package at its kind's file name,
 * and the auxiliary or bundle files whose paths are safe.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-never-hold-or-log-the-github-token
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * One commit through OpenRegister's federated config engine.
 *
 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-never-hold-or-log-the-github-token
 */
final class GitHubCommitWriter {

	/**
	 * The commit message of a bundle publish.
	 *
	 * @var string
	 */
	private const BUNDLE_MESSAGE = 'chore: publish agent skill bundle from Hermiq';

	/**
	 * Per-kind repo-root file name the committed package is written to (mirrors
	 * `FederatedStoreCatalog::PACKAGE_FILES` — the same convention on both
	 * sides of the publish/install round-trip).
	 *
	 * @var array<string,string>
	 */
	private const PACKAGE_FILES = [
		FederatedStorePublisher::KIND_AGENT_TEMPLATE => 'hermiq-agent-template.json',
		FederatedStorePublisher::KIND_SKILL => 'hermiq-skill.md',
	];

	/**
	 * Build the writer.
	 *
	 * @param LoggerInterface         $logger Where a skipped unsafe path is logged.
	 * @param FederatedPackagePublish $engine The commit through OpenRegister's shared engine.
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly FederatedPackagePublish $engine,
	) {
	}//end __construct()

	/**
	 * Commit the serialized package as a single blob on the run's branch
	 * (created by `auto_init: true`, which already carries one README commit),
	 * together with its auxiliary files.
	 *
	 * @param GitHubPublishRun $run The publish.
	 * @param PackagePayload $payload The package and its auxiliary files.
	 *
	 * @return string The new commit SHA.
	 *
	 * @throws RuntimeException On API failure.
	 *
	 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function commitPackage(GitHubPublishRun $run, PackagePayload $payload): string {
		$files = $this->packageFiles(run: $run, payload: $payload);

		return $this->committed(sha: $this->engine->commit(run: $run, files: $files, message: $this->commitMessageFor(kind: $run->kind)));
	}//end commitPackage()

	/**
	 * The engine's commit sha, or the publish fails: there is no commit of hermiq's own.
	 *
	 * @param string|null $sha The engine's commit sha, or null when it did not commit.
	 *
	 * @return string The commit sha.
	 *
	 * @throws RuntimeException When the engine did not commit.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	private function committed(?string $sha): string {
		if ($sha === null) {
			throw new RuntimeException('GitHub publish: OpenRegister\'s federated config engine did not commit; nothing was published.');
		}

		return $sha;
	}//end committed()

	/**
	 * The package and its safely named auxiliary files as one `path => contents` map.
	 *
	 * @param GitHubPublishRun $run     The publish.
	 * @param PackagePayload   $payload The package and its auxiliary files.
	 *
	 * @return array<string, string> The files to commit.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
	 */
	private function packageFiles(GitHubPublishRun $run, PackagePayload $payload): array {
		$files = [$this->packageFileFor(kind: $run->kind) => $payload->package];
		foreach ($payload->auxFiles as $auxFile) {
			$auxName = '';
			if (is_array($auxFile) === true) {
				$auxName = (string)($auxFile['name'] ?? '');
			}

			if ($auxName !== '' && $this->isSafeRepoPath(path: $auxName) === true) {
				$files[$auxName] = (string)($auxFile['content'] ?? '');
			}
		}

		return $files;
	}//end packageFiles()

	/**
	 * Commit an arbitrary `path => contents` tree in ONE commit.
	 *
	 * The map-based sibling of commitPackage(): the caller supplies the whole tree
	 * rather than a package plus auxiliaries; unsafe paths are skipped with a warning.
	 *
	 * @param GitHubPublishRun $run The bundle publish.
	 * @param array<string,string> $files The tree to commit.
	 *
	 * @return string The new commit SHA.
	 *
	 * @throws RuntimeException On API failure.
	 *
	 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function commitTree(GitHubPublishRun $run, array $files): string {
		$files = $this->safeFiles(files: $files);
		if ($files === []) {
			throw new RuntimeException('GitHub bundle publish: no publishable entries after path validation.');
		}

		return $this->committed(sha: $this->engine->commit(run: $run, files: $files, message: self::BUNDLE_MESSAGE));
	}//end commitTree()

	/**
	 * The files whose paths are safe to commit; the others are skipped with a warning.
	 *
	 * @param array<string,string> $files The `path => contents` tree.
	 *
	 * @return array<string,string> The safe files.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
	 */
	private function safeFiles(array $files): array {
		$safe = [];
		foreach ($files as $path => $contents) {
			$path = (string)$path;
			if ($path === '' || $this->isSafeRepoPath(path: $path) === false) {
				$this->logger->warning('Hermiq bundle publish: skipped unsafe path.', ['path' => $path]);
				continue;
			}

			$safe[$path] = (string)$contents;
		}

		return $safe;
	}//end safeFiles()

	/**
	 * Resolve a kind's repo-root package file name (hermiq-github-store),
	 * falling back to `KIND_AGENT_TEMPLATE`'s file name for an unrecognised kind.
	 *
	 * @param string $kind The publish kind.
	 *
	 * @return string The repo-relative package file name.
	 */
	private function packageFileFor(string $kind): string {
		return self::PACKAGE_FILES[$kind] ?? self::PACKAGE_FILES[FederatedStorePublisher::KIND_AGENT_TEMPLATE];
	}//end packageFileFor()

	/**
	 * Kind-appropriate commit message (hermiq-github-store).
	 *
	 * @param string $kind The publish kind.
	 *
	 * @return string The commit message.
	 */
	private function commitMessageFor(string $kind): string {
		if ($kind === FederatedStorePublisher::KIND_SKILL) {
			return 'chore: publish agent skill from Hermiq';
		}

		return 'chore: publish agent template from Hermiq';
	}//end commitMessageFor()

	/**
	 * Whether an auxiliary file name is a safe repo-relative path: no absolute
	 * paths, no `..` traversal, no backslashes, sane length.
	 *
	 * @param string $path The candidate repo path.
	 *
	 * @return bool True when safe to commit.
	 *
	 * @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-can-be-published-to-a-tagged-github-repository-as-the-primary-path
	 */
	private function isSafeRepoPath(string $path): bool {
		if (strlen($path) > 200 || str_starts_with($path, '/') === true || str_contains($path, '\\') === true) {
			return false;
		}

		return $this->hasOnlyNamedSegments(path: $path);
	}//end isSafeRepoPath()

	/**
	 * Whether no segment of a path is empty, `.` or `..`.
	 *
	 * @param string $path The repository-relative path.
	 *
	 * @return bool True when every segment names something.
	 */
	private function hasOnlyNamedSegments(string $path): bool {
		foreach (explode('/', $path) as $segment) {
			if (in_array($segment, ['', '.', '..'], true) === true) {
				return false;
			}
		}

		return true;
	}//end hasOnlyNamedSegments()
}//end class
