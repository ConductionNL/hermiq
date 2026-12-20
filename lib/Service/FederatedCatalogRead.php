<?php

/**
 * Hermiq FederatedCatalogRead.
 *
 * The store's install-time repository reads through OpenRegister's shared
 * engine, `FederatedConfigService::fetchPackage()`, when this instance has it:
 * a bundle (its manifest plus `skills/` and `agents/`) and a skill's auxiliary
 * files. The engine reads one tarball where it can, else the tree and one file
 * at a time, names hermiq and the acting user on a brokered read, and retries
 * anonymously when the broker refuses. Without the engine, or when it throws
 * or finds nothing, the answer is null and the store reads GitHub itself.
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
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\GitHubTemplateCatalogServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Read store packages through OpenRegister's federated config engine.
 *
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
 */
final class FederatedCatalogRead {

	/**
	 * Constructor.
	 *
	 * @param FederatedEngineLocator $locator Finds the engine and builds the broker identity.
	 * @param LoggerInterface        $logger  Where a failed engine read is noted.
	 */
	public function __construct(
		private readonly FederatedEngineLocator $locator,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * A bundle's manifest and its `skills/` and `agents/` files.
	 *
	 * @param CatalogFetch $fetch    The repository, ref and caller.
	 * @param string       $manifest The manifest path.
	 * @param array<int, string> $prefixes The folder prefixes the bundle keeps (each ending in `/`).
	 *
	 * @return array{files: array<string, string>, truncated: bool}|null The bundle, or null when the
	 *         engine is absent, failed, or found no manifest.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
	 */
	public function bundle(CatalogFetch $fetch, string $manifest, array $prefixes): ?array {
		$package = $this->package(fetch: $fetch, paths: array_merge([$manifest], $prefixes));
		if ($package === null || isset($package['files'][$manifest]) === false) {
			return null;
		}

		return ['files' => $package['files'], 'truncated' => $package['truncated']];
	}//end bundle()

	/**
	 * A repository's files that `$accept` keeps, collected into the fetch within its file and byte bounds.
	 *
	 * @param CatalogFetch $fetch  The repository, ref, caller and bounds; its files are filled in.
	 * @param callable     $accept Whether a path belongs in the set: `fn (string $path): bool`.
	 *
	 * @return bool True when the engine answered, false when the store must read GitHub itself.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-3
	 */
	public function collect(CatalogFetch $fetch, callable $accept): bool {
		$package = $this->package(fetch: $fetch, paths: []);
		if ($package === null) {
			return false;
		}

		foreach ($package['files'] as $path => $contents) {
			if ($accept((string)$path) === false) {
				continue;
			}

			if ($fetch->isFull() === true) {
				$fetch->truncated = true;
				break;
			}

			$fetch->bytes += strlen($contents);
			$fetch->files[(string)$path] = $contents;
		}

		if ($package['truncated'] === true) {
			$fetch->truncated = true;
		}

		return true;
	}//end collect()

	/**
	 * A repository's package for a store kind: its own package file (unwrapped when it
	 * is an engine envelope), else for a skill the `hermiq-skill.json` envelope an
	 * engine-published repository carries; both asked for in one engine read.
	 *
	 * @param CatalogFetch $fetch       The repository, ref and caller.
	 * @param string       $kind        The store kind.
	 * @param string       $packageFile The kind's own package file name.
	 *
	 * @return string|null The package text, or null when there is none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function packageFile(CatalogFetch $fetch, string $kind, string $packageFile): string|null {
		$skill = ($kind === GitHubTemplateCatalogServiceInterface::KIND_SKILL);
		$paths = [$packageFile];
		if ($skill === true) {
			$paths[] = EnginePackageEnvelope::SKILL_FILE;
		}

		$files = $this->files(fetch: $fetch, paths: $paths);
		$envelope = new EnginePackageEnvelope();
		if (isset($files[$packageFile]) === true) {
			return ($envelope->packageOf(kind: $kind, contents: $files[$packageFile]) ?? $files[$packageFile]);
		}

		if ($skill === true && isset($files[EnginePackageEnvelope::SKILL_FILE]) === true) {
			return $envelope->packageOf(kind: $kind, contents: $files[EnginePackageEnvelope::SKILL_FILE]);
		}

		return null;
	}//end packageFile()

	/**
	 * Whether a repository path is the engine-format envelope of a skill, which is
	 * the package and never one of its auxiliary files.
	 *
	 * @param string $kind The store kind.
	 * @param string $path The repo-relative path.
	 *
	 * @return bool Whether it is.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-1
	 */
	public function isEnvelopeOf(string $kind, string $path): bool {
		return ($kind === GitHubTemplateCatalogServiceInterface::KIND_SKILL && $path === EnginePackageEnvelope::SKILL_FILE);
	}//end isEnvelopeOf()

	/**
	 * A repository's files at exact paths (and prefixes ending in `/`), as the engine read them.
	 *
	 * @param CatalogFetch       $fetch The repository, ref and caller.
	 * @param array<int, string> $paths The paths; [] reads every file.
	 *
	 * @return array<string, string> The files read; none when the engine is absent, failed or found none.
	 *
	 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
	 */
	public function files(CatalogFetch $fetch, array $paths): array {
		return ($this->package(fetch: $fetch, paths: $paths)['files'] ?? []);
	}//end files()

	/**
	 * The engine's read of a repository's files, or null when there is none to have.
	 *
	 * @param CatalogFetch       $fetch The repository, ref and caller.
	 * @param array<int, string> $paths Exact paths, and prefixes ending in `/`; [] for every file.
	 *
	 * @return array{files: array<string, string>, truncated: bool}|null The files, or null.
	 */
	private function package(CatalogFetch $fetch, array $paths): ?array {
		$engine = $this->locator->engineWith(method: 'fetchPackage');
		if ($engine === null) {
			return null;
		}

		try {
			$answer = (array)$engine->fetchPackage(
				repo: $fetch->owner . '/' . $fetch->repo,
				ref: $fetch->ref,
				paths: $paths,
				credentialId: $fetch->credentialId,
				identity: $this->locator->identityFor(actingUserId: $fetch->actingUserId)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[FederatedCatalogRead] engine read failed, the store read nothing: ' . $e->getMessage(),
				context: ['file' => __FILE__, 'line' => __LINE__]
			);
			return null;
		}

		$files = array_filter((array)($answer['files'] ?? []), 'is_string');
		if ($files === []) {
			// Nothing read: an unreachable repository or an engine that could not get in.
			return null;
		}

		return ['files' => $files, 'truncated' => (($answer['truncated'] ?? false) === true)];
	}//end package()
}//end class
