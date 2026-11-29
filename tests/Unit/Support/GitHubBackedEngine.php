<?php

/**
 * A federated config engine double that searches and reads a fake GitHub.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Support;

use OCA\OpenRegister\Service\Config\BrokerIdentity;
use OCA\OpenRegister\Service\Config\FederatedConfigService;
use OCA\OpenRegister\Service\Config\RepoFilesPublish;
use OCP\Http\Client\IClientService;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Answers `discoverOutcome()` and `fetchPackage()` the way OpenRegister's engine
 * does, from the repository search, git tree and contents a test's fake GitHub
 * serves, so a store test keeps its GitHub fixtures while the store searches and
 * reads only through the engine.
 *
 * A thrown client error throws here too: the engine failed.
 *
 * @spec openspec/changes/archive/2026-11-29-store-through-federated-config/tasks.md#task-3-4
 */
class GitHubBackedEngine extends FederatedConfigService {
	/**
	 * Every search's topic, term, credential and identity, in order.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string|null, 3: BrokerIdentity|null}>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param IClientService|null $clientService The fake GitHub searches and reads go to; none for a publish-only engine.
	 */
	public function __construct(private readonly ?IClientService $clientService = null) {
	}//end __construct()

	/**
	 * Search the fake GitHub for the topic and term, and answer as the engine does.
	 *
	 * @param string              $topic        The bare topic.
	 * @param string              $term         The free-text term.
	 * @param string|null         $credentialId The credential.
	 * @param BrokerIdentity|null $identity     The identity.
	 *
	 * @return array<string, mixed> `{outcome, cards, brokerUsed, rateLimited, status}`.
	 */
	public function discoverOutcome(string $topic, string $term = '', ?string $credentialId = null, ?BrokerIdentity $identity = null): array {
		$this->calls[] = [$topic, $term, $credentialId, $identity];
		if ($this->clientService === null) {
			throw new RuntimeException('engine search failed: no fake GitHub');
		}

		$query = trim('topic:' . $topic . ' ' . $term);
		try {
			$response = $this->clientService->newClient()->get(
				'https://api.github.com/search/repositories?q=' . rawurlencode($query) . '&per_page=30',
				['headers' => ['Accept' => 'application/vnd.github+json']]
			);
		} catch (Throwable $e) {
			// The engine reports a throttled transport as rate-limited and fails on anything else.
			if (str_contains($e->getMessage(), '403') === true || str_contains($e->getMessage(), '429') === true) {
				return ['outcome' => 'rate_limited', 'cards' => [], 'brokerUsed' => false, 'rateLimited' => true, 'status' => 0];
			}

			throw new RuntimeException('engine search failed: ' . $e->getMessage());
		}

		$status = $response->getStatusCode();
		$rateLimited = ($status === 403 || $status === 429);
		$outcome = 'error';
		if ($status >= 200 && $status < 300) {
			$outcome = 'ok';
		} else if ($rateLimited === true) {
			$outcome = 'rate_limited';
		}

		$decoded = json_decode((string)$response->getBody(), true);
		$items = [];
		if (is_array($decoded) === true) {
			$items = (array)($decoded['items'] ?? []);
		}

		$cards = [];
		foreach ($items as $item) {
			if (is_array($item) === true) {
				$cards[] = self::cardOf(item: $item);
			}
		}

		return [
			'outcome' => $outcome,
			'cards' => $cards,
			'brokerUsed' => ($credentialId !== null && $credentialId !== ''),
			'rateLimited' => $rateLimited,
			'status' => $status,
		];
	}//end discoverOutcome()

	/**
	 * Every package read's repository, ref, paths and credential, in order.
	 *
	 * @var array<int, array{0: string, 1: string|null, 2: array<int, string>, 3: string|null}>
	 */
	public array $reads = [];

	/**
	 * Every package read's broker identity, in order.
	 *
	 * @var array<int, BrokerIdentity|null>
	 */
	public array $identities = [];

	/**
	 * Every publish request, in order.
	 *
	 * @var array<int, RepoFilesPublish>
	 */
	public array $publishes = [];

	/**
	 * The commit sha a publish answers, or null to fail it.
	 *
	 * @var string|null
	 */
	public ?string $commitSha = 'engine-commit-sha';

	/**
	 * Record a publish and answer with the configured commit, or fail.
	 *
	 * @param RepoFilesPublish $request The files, message, target, credential and identity.
	 *
	 * @return array<string, mixed> `{commit, repo, branch}`.
	 */
	public function publishFiles(RepoFilesPublish $request): array {
		$this->publishes[] = $request;
		if ($this->commitSha === null) {
			throw new RuntimeException('engine publish failed');
		}

		return ['commit' => $this->commitSha, 'repo' => $request->target->repo, 'branch' => $request->target->branch];
	}//end publishFiles()

	/**
	 * Read a repository's files from the fake GitHub: its recursive tree, then each
	 * wanted blob through the contents API, as the engine's per-file read does.
	 *
	 * @param string              $repo         The `owner/repo`.
	 * @param string|null         $ref          The ref, or null for the default branch.
	 * @param array<int, string>  $paths        Exact paths, and prefixes ending in `/`; [] reads every file.
	 * @param string|null         $credentialId The credential.
	 * @param BrokerIdentity|null $identity     The identity.
	 *
	 * @return array{files: array<string, string>, truncated: bool}
	 */
	public function fetchPackage(
		string $repo,
		?string $ref = null,
		array $paths = [],
		?string $credentialId = null,
		?BrokerIdentity $identity = null
	): array {
		$this->reads[] = [$repo, $ref, $paths, $credentialId];
		$this->identities[] = $identity;
		$base = 'https://api.github.com/repos/' . $repo;
		$treeRef = 'HEAD';
		if ($ref !== null && $ref !== '') {
			$treeRef = $ref;
		}

		$entries = $this->entries(base: $base, treeRef: $treeRef, paths: $paths);

		$files = [];
		foreach ($entries as $entry) {
			$path = (string)($entry['path'] ?? '');
			if ((string)($entry['type'] ?? '') !== 'blob' || $path === '' || self::wanted(path: $path, paths: $paths) === false) {
				continue;
			}

			$query = '';
			if ($ref !== null && $ref !== '') {
				$query = '?ref=' . rawurlencode($ref);
			}

			$contents = self::decoded(body: $this->get(url: $base . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path))) . $query));
			if ($contents !== null) {
				$files[$path] = $contents;
			}
		}

		return ['files' => $files, 'truncated' => false];
	}//end fetchPackage()

	/**
	 * The blobs a read looks at: exact paths are read as they are, with no tree;
	 * a prefix, or every file, needs the repository's recursive tree.
	 *
	 * @param string             $base    The repository's API base.
	 * @param string             $treeRef The ref, HEAD for the default branch.
	 * @param array<int, string> $paths   The wanted paths and prefixes.
	 *
	 * @return array<int, mixed> The tree entries.
	 */
	private function entries(string $base, string $treeRef, array $paths): array {
		$prefixed = array_filter($paths, static fn (string $path): bool => str_ends_with($path, '/'));
		if ($paths !== [] && $prefixed === []) {
			return array_map(static fn (string $path): array => ['type' => 'blob', 'path' => $path], $paths);
		}

		$tree = json_decode((string)$this->get(url: $base . '/git/trees/' . rawurlencode($treeRef) . '?recursive=1'), true);
		if (is_array($tree) === false || is_array($tree['tree'] ?? null) === false) {
			return [];
		}

		return $tree['tree'];
	}//end entries()

	/**
	 * The body of a 2xx GET on the fake GitHub, or null.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null The body.
	 */
	private function get(string $url): ?string {
		if ($this->clientService === null) {
			return null;
		}

		$response = $this->clientService->newClient()->get($url, ['headers' => ['Accept' => 'application/vnd.github+json']]);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			return null;
		}

		return (string)$response->getBody();
	}//end get()

	/**
	 * Whether a path is one of the wanted paths or under a wanted prefix ([] wants all).
	 *
	 * @param string             $path  The path.
	 * @param array<int, string> $paths The wanted paths and prefixes.
	 *
	 * @return bool Whether it is wanted.
	 */
	private static function wanted(string $path, array $paths): bool {
		if ($paths === []) {
			return true;
		}

		foreach ($paths as $wanted) {
			if ($path === $wanted || (str_ends_with($wanted, '/') === true && str_starts_with($path, $wanted) === true)) {
				return true;
			}
		}

		return false;
	}//end wanted()

	/**
	 * A contents-API answer's text, or null.
	 *
	 * @param string|null $body The answer.
	 *
	 * @return string|null The text.
	 */
	private static function decoded(?string $body): ?string {
		$decoded = json_decode((string)$body, true);
		if (is_array($decoded) === false || is_string($decoded['content'] ?? null) === false) {
			return null;
		}

		if (($decoded['encoding'] ?? '') === 'base64') {
			$text = base64_decode($decoded['content'], true);
			if ($text === false) {
				return null;
			}

			return $text;
		}

		return $decoded['content'];
	}//end decoded()

	/**
	 * A container that holds this engine and otherwise asks an inner container.
	 *
	 * @param ContainerInterface|null $inner The container every other id is asked of; none when null.
	 *
	 * @return ContainerInterface The container.
	 */
	public function container(?ContainerInterface $inner = null): ContainerInterface {
		return new class($this, $inner) implements ContainerInterface {
			/**
			 * Constructor.
			 *
			 * @param FederatedConfigService  $engine The engine.
			 * @param ContainerInterface|null $inner  The inner container.
			 */
			public function __construct(
				private readonly FederatedConfigService $engine,
				private readonly ?ContainerInterface $inner,
			) {
			}//end __construct()

			/**
			 * The entry of an id.
			 *
			 * @param string $id The id.
			 *
			 * @return mixed The entry.
			 */
			public function get(string $id): mixed {
				if ($id === FederatedConfigService::class) {
					return $this->engine;
				}

				if ($this->inner === null) {
					throw new RuntimeException('not in this container: ' . $id);
				}

				return $this->inner->get($id);
			}//end get()

			/**
			 * Whether an id has an entry.
			 *
			 * @param string $id The id.
			 *
			 * @return bool Whether it has one.
			 */
			public function has(string $id): bool {
				return ($id === FederatedConfigService::class || ($this->inner !== null && $this->inner->has($id) === true));
			}//end has()
		};
	}//end container()

	/**
	 * A GitHub search hit as an engine card.
	 *
	 * @param array<string, mixed> $item The hit.
	 *
	 * @return array<string, mixed> The card.
	 */
	private static function cardOf(array $item): array {
		$repo = (string)($item['full_name'] ?? '');
		if ($repo === '' && is_array($item['owner'] ?? null) === true) {
			$repo = (string)($item['owner']['login'] ?? '') . '/' . (string)($item['name'] ?? '');
		}

		return [
			'repo' => $repo,
			'name' => (string)($item['name'] ?? ''),
			'description' => (string)($item['description'] ?? ''),
			'url' => (string)($item['html_url'] ?? ''),
			'stars' => (int)($item['stargazers_count'] ?? 0),
			'updated' => (string)($item['updated_at'] ?? ''),
			'topics' => array_values((array)($item['topics'] ?? [])),
		];
	}//end cardOf()
}//end class
