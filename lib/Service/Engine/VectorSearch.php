<?php

/**
 * Hermiq vector search through OpenRegister's public facade (vector-rag).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-1-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Throwable;

/**
 * Reaches OpenRegister's `VectorSearchFacade` lazily, the way `TalkBridge` reaches
 * spreed: a `class_exists()` probe, then the container at call time. Hermiq boots and
 * answers on an OpenRegister that predates the facade; every method here then says so
 * and the caller stays on its keyword path.
 *
 * Three tiers, each with its own log line so a degraded answer is never mistaken for
 * a vector one: the facade is not present, it is present but reports no embedding
 * backend, or a call to it failed.
 *
 * @spec openspec/specs/vector-rag/spec.md
 */
class VectorSearch {

	/**
	 * The published facade class on OpenRegister.
	 *
	 * @var string
	 */
	public const FACADE_CLASS = 'OCA\\OpenRegister\\Service\\Search\\VectorSearchFacade';

	/**
	 * Vector search is live.
	 *
	 * @var string
	 */
	public const TIER_VECTOR = 'vector-live';

	/**
	 * Retrieval runs on the keyword path.
	 *
	 * @var string
	 */
	public const TIER_KEYWORD = 'keyword-degraded';

	/**
	 * Why the keyword tier: OpenRegister has no vector facade.
	 *
	 * @var string
	 */
	public const REASON_NOT_PRESENT = 'facade-not-present';

	/**
	 * Why the keyword tier: the facade reports no embedding backend.
	 *
	 * @var string
	 */
	public const REASON_NO_BACKEND = 'no-embedding-backend';

	/**
	 * Finds the facade once and says whether it has a backend.
	 *
	 * @var VectorFacadeLocator
	 */
	private readonly VectorFacadeLocator $locator;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container   Resolves the facade at call time.
	 * @param LoggerInterface    $logger      Says which tier a request ran on.
	 * @param string             $facadeClass The facade class; tests point it at a stub.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-1-1
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly string $facadeClass=self::FACADE_CLASS,
	) {
		$this->locator = new VectorFacadeLocator(
			container: $this->container,
			logger: $this->logger,
			facadeClass: $this->facadeClass,
			caller: 'VectorSearch'
		);
	}//end __construct()

	/**
	 * The retrieval tier that is live now, and why.
	 *
	 * @return array{tier: string, reason: string}
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-4-1
	 */
	public function tier(): array {
		$facade = $this->facade();
		if ($facade === null) {
			return ['tier' => self::TIER_KEYWORD, 'reason' => self::REASON_NOT_PRESENT];
		}

		if ($this->isAvailable(facade: $facade) === false) {
			return ['tier' => self::TIER_KEYWORD, 'reason' => self::REASON_NO_BACKEND];
		}

		return ['tier' => self::TIER_VECTOR, 'reason' => ''];
	}//end tier()

	/**
	 * Semantic or hybrid rows from the facade, or null to stay on the keyword path.
	 *
	 * The caller gates on views first: this is never asked with an empty view set.
	 *
	 * A file set (memory-retrieval-scope) is handed to the facade as `fileIds` when its
	 * search method takes that argument, so the facade searches only those files. A
	 * facade without the argument is asked as before; the caller still drops file rows
	 * outside the set, so the scope holds either way. An empty set is never passed: a
	 * facade could read `fileIds: []` as "no restriction".
	 *
	 * `$scope` holds `views`, the resolved view filters passed through, and optionally
	 * `fileIds`, the agent's file set (null or absent when unscoped).
	 *
	 * @param string                                                         $mode  `semantic` or `hybrid`.
	 * @param string                                                         $query The question.
	 * @param int                                                            $limit At most this many rows.
	 * @param array{views: array<int, int|string>, fileIds?: list<int>|null} $scope The views and the file set.
	 *
	 * @return array<int, array<string, mixed>>|null The facade's rows, or null on the keyword tier.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-2-1
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-2-3
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 */
	public function search(string $mode, string $query, int $limit, array $scope): ?array {
		$facade = $this->usableFacade(purpose: $mode . ' retrieval');
		if ($facade === null) {
			return null;
		}

		$method = 'searchSemantic';
		if ($mode === 'hybrid') {
			$method = 'searchHybrid';
		}

		$arguments = ['query' => $query, 'limit' => $limit, 'views' => array_values($scope['views'])];
		$fileIds   = ($scope['fileIds'] ?? null);
		if ($fileIds !== null && $fileIds !== [] && self::takesFileIds(facade: $facade, method: $method) === true) {
			$arguments['fileIds'] = array_values($fileIds);
		}

		try {
			$rows = $facade->{$method}(...$arguments);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[VectorSearch] the OpenRegister vector facade failed; degrading to keyword search',
				context: ['mode' => $mode, 'error' => $e->getMessage()]
			);
			return null;
		}

		return array_values(array_filter((array)$rows, 'is_array'));
	}//end search()

	/**
	 * Embeddings of the texts, in order, or null when no embedding can be made now.
	 *
	 * @param array<int, string> $texts The texts.
	 *
	 * @return array<int, array<int, float>>|null The vectors, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-3-1
	 */
	public function embedTexts(array $texts): ?array {
		if ($texts === []) {
			return [];
		}

		$facade = $this->usableFacade(purpose: 'tool search');
		if ($facade === null) {
			return null;
		}

		return $this->embedWith(facade: $facade, texts: array_values($texts));
	}//end embedTexts()

	/**
	 * Ask the facade for one vector per text, null when it throws or answers another count.
	 *
	 * @param object       $facade The usable vectorization facade.
	 * @param list<string> $texts  The texts to embed.
	 *
	 * @return list<mixed>|null
	 */
	private function embedWith(object $facade, array $texts): ?array {
		try {
			$vectors = $facade->embedTexts(texts: $texts);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[VectorSearch] embedding failed; tool search uses substring matching',
				context: ['error' => $e->getMessage()]
			);
			return null;
		}

		if (is_array($vectors) === false || count($vectors) !== count($texts)) {
			return null;
		}

		return array_values($vectors);
	}//end embedWith()

	/**
	 * The id of the model the facade embeds with, so cached vectors are not mixed across models.
	 *
	 * An OpenRegister whose facade does not name its model answers `default`.
	 *
	 * @return string The model id.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-3-2
	 */
	public function modelId(): string {
		$facade = $this->facade();
		if ($facade === null || method_exists($facade, 'embeddingModelId') === false) {
			return 'default';
		}

		try {
			$model = (string)$facade->embeddingModelId();
		} catch (Throwable) {
			return 'default';
		}

		if ($model === '') {
			return 'default';
		}

		return $model;
	}//end modelId()

	/**
	 * Whether the facade's search method takes a `fileIds` argument.
	 *
	 * @param object $facade The facade.
	 * @param string $method `searchSemantic` or `searchHybrid`.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 */
	private static function takesFileIds(object $facade, string $method): bool {
		if (method_exists($facade, $method) === false) {
			return false;
		}

		foreach ((new ReflectionMethod($facade, $method))->getParameters() as $parameter) {
			if ($parameter->getName() === 'fileIds') {
				return true;
			}
		}

		return false;
	}//end takesFileIds()

	/**
	 * The facade when it is present and has a backend, logging which tier stops it otherwise.
	 *
	 * @param string $purpose What it was asked for, for the log line.
	 *
	 * @return object|null The facade, or null.
	 */
	private function usableFacade(string $purpose): ?object {
		$facade = $this->facade();
		if ($facade === null) {
			$this->logger->info(
				message: '[VectorSearch] OpenRegister has no vector facade; ' . $purpose . ' uses the keyword path',
				context: ['facade' => $this->facadeClass]
			);
			return null;
		}

		if ($this->isAvailable(facade: $facade) === false) {
			$this->logger->info(
				message: '[VectorSearch] the OpenRegister vector facade has no embedding backend; ' . $purpose . ' uses the keyword path',
				context: []
			);
			return null;
		}

		return $facade;
	}//end usableFacade()

	/**
	 * The facade, resolved once.
	 *
	 * @return object|null The facade, or null when OpenRegister has none.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-1-1
	 */
	private function facade(): ?object {
		return $this->locator->facade();
	}//end facade()

	/**
	 * Whether the facade reports an embedding backend.
	 *
	 * @param object $facade The facade.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-1-1
	 */
	private function isAvailable(object $facade): bool {
		return $this->locator->hasBackend(facade: $facade);
	}//end isAvailable()
}//end class
