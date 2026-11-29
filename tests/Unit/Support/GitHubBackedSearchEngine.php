<?php

/**
 * A federated config engine double that searches a fake GitHub.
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
use OCP\Http\Client\IClientService;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Answers `discoverOutcome()` the way OpenRegister's engine does, from the
 * repository search a test's fake GitHub serves, so a store test keeps its
 * GitHub fixtures while the store searches only through the engine.
 *
 * A thrown client error throws here too: the engine failed.
 *
 * @spec openspec/changes/store-through-federated-config/tasks.md#task-3-4
 */
class GitHubBackedSearchEngine extends FederatedConfigService {
	/**
	 * Every search's topic, term, credential and identity, in order.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string|null, 3: BrokerIdentity|null}>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param IClientService $clientService The fake GitHub the search is read from.
	 */
	public function __construct(private readonly IClientService $clientService) {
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
