<?php

/**
 * Hermiq Chat Context Retrieval Handler.
 *
 * Handler for RAG (Retrieval Augmented Generation) context retrieval. Ported from
 * `OCA\OpenRegister\Mcp\Service\Chat\ContextRetrievalHandler`: query building, source
 * formatting, and ragSearchMode/ragNumSources handling are preserved; the retrieval
 * call itself is re-pointed at OpenRegister's public search surface.
 *
 * The ported original constructed `OCA\OpenRegister\Search\Service\Vectorization\VectorEmbeddings`
 * directly for its `semantic`/`hybrid` modes, an OpenRegister-internal class. Hermiq
 * never reproduced that reach-in (gate-27); those modes ran on the keyword path until
 * OpenRegister published `VectorSearchFacade`. They now go through it (vector-rag):
 * - `keyword` mode calls `ObjectService::searchObjectsPaginated(query: ['_search' =>
 *   ..., '_limit' => ...])`, the public method the original's `searchKeywordOnly()` used.
 * - `semantic`/`hybrid` call the facade's `searchSemantic()`/`searchHybrid()` through
 *   {@see VectorSearch}, with the resolved views passed through, when the facade is
 *   present and reports an embedding backend. Otherwise, or when the call fails, they
 *   fall back to the keyword path, and VectorSearch logs which of the three it was.
 * - The empty-views gate stands in front of every mode: the facade is never asked
 *   without a view set.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-1
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-2-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Service\RetrievalScope\ValidatedMode;
use Exception;
use OCA\Hermiq\Service\Chat\TurnScope;
use OCA\Hermiq\Service\Chat\TurnScopeException;
use OCA\OpenRegister\Contract\SearchOptions;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Handles context retrieval for RAG chat responses against OpenRegister's
 * public search surface.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Complex RAG context retrieval, ported structure
 */
class ContextRetrievalHandler {
	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object search (public surface).
	 * @param LoggerInterface $logger Logger.
	 * @param RetrievalSources $sources The optional collaborators (graph, app registers, file scopes,
	 *                                 scoped passages, validated files, knowledge bases, vector search).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
		private readonly RetrievalSources $sources = new RetrievalSources(),
	) {
	}//end __construct()

	/**
	 * Retrieve context for RAG chat.
	 *
	 * Reads RAG configuration from the Agent object (`ragSearchMode`,
	 * `ragNumSources`, `searchFiles`, `searchObjects`, `views`), applies
	 * `$ragSettings` overrides, retrieves candidate sources, and formats them
	 * into the `{text, sources}` context shape the response handler consumes.
	 * Never throws — retrieval failure returns an empty context.
	 *
	 * @param string $query User query text.
	 * @param ObjectEntity|null $agent Agent object (optional).
	 * @param array $selectedViews View filters for multitenancy (optional).
	 * @param array $ragSettings RAG configuration overrides (optional); a `scope`
	 *                           limits the turn to one file or folder.
	 * @param string $speaker The uid a scoped turn's files are read as.
	 *
	 * @return array Retrieved context: `text` (concatenated excerpt block) and
	 *               `sources` (list of source descriptors); a scoped turn adds
	 *               `scoped` and `noMatch` (the reply when nothing matched).
	 *
	 * @psalm-return array{text: string, sources: list<array>, scoped?: true, noMatch?: string}
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-a-collection-req-dchat-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	public function retrieveContext(
		string $query,
		?ObjectEntity $agent,
		array $selectedViews = [],
		array $ragSettings = [],
		string $speaker = '',
	): array {
		// Validated mode (memory-retrieval-scope D3/D4): the session cannot widen
		// the scope, so its object search, views and file or folder scope are dropped.
		$validated = ValidatedMode::isOn(agentData: ($agent?->getObject() ?? []));
		if ($validated === true) {
			$ragSettings = ValidatedMode::narrowed(ragSettings: $ragSettings);
			$selectedViews = [];
		}

		$scope = (new TurnScope())->fromRagSettings(ragSettings: $ragSettings);
		if ($scope !== null) {
			return $this->scopedContext(
				scope: $scope,
				query: $query,
				speaker: $speaker,
				limit: (int)($ragSettings['numSourcesFiles'] ?? ($agent?->getObject()['ragNumSources'] ?? 5))
			);
		}

		return $this->searchContext(
			turn: [
				'query' => $query,
				'agent' => $agent,
				'selectedViews' => $selectedViews,
				'ragSettings' => $ragSettings,
				'speaker' => $speaker,
			],
			validated: $validated
		);
	}//end retrieveContext()

	/**
	 * Search the agent's sources for an unscoped turn and format them as context.
	 * Never throws: a retrieval failure returns an empty context.
	 *
	 * @param array $turn      The turn: `query` (user query text), `agent` (ObjectEntity or null),
	 *                         `selectedViews` (view filters for multitenancy), `ragSettings`
	 *                         (RAG configuration overrides) and `speaker` (the uid its files are read as).
	 * @param bool  $validated Whether the agent is in validated mode.
	 *
	 * @return array `text`, `sources` and `retrievalScope`.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 */
	private function searchContext(array $turn, bool $validated): array {
		$agentData = [];
		if ($turn['agent'] !== null) {
			$agentData = $turn['agent']->getObject();
		}

		$this->logRetrievalStart(turn: $turn);

		$run = $this->withFileScope(
			run: $this->buildRun(turn: $turn, agentData: $agentData),
			validated: $validated
		);

		try {
			return $this->scopedRetrieval(run: $run, validated: $validated);
		} catch (Exception $e) {
			return $this->failedRetrieval(
				error: $e,
				fileFilters: ($agentData['ragFileFilters'] ?? null),
				validated: $validated
			);
		}
	}//end searchContext()

	/**
	 * Log the start of an unscoped retrieval.
	 *
	 * @param array $turn The turn: `query`, `agent` and `ragSettings`.
	 *
	 * @return void
	 */
	private function logRetrievalStart(array $turn): void {
		$this->logger->info(
			message: '[ContextRetrievalHandler] Retrieving context',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'query' => substr((string)$turn['query'], 0, 100),
				'hasAgent' => $turn['agent'] !== null,
				'ragSettings' => $turn['ragSettings'],
			]
		);
	}//end logRetrievalStart()

	/**
	 * Build the run of a turn: query, speaker, agent data, settings and view filters.
	 *
	 * @param array                $turn      The turn: `query`, `speaker`, `selectedViews` and `ragSettings`.
	 * @param array<string, mixed> $agentData The agent's object data (empty without an agent).
	 *
	 * @return array<string, mixed> The run.
	 */
	private function buildRun(array $turn, array $agentData): array {
		return [
			'query' => (string)$turn['query'],
			'speaker' => (string)$turn['speaker'],
			'agentData' => $agentData,
			'settings' => $this->retrievalSettings(agentData: $agentData, ragSettings: $turn['ragSettings']),
			'viewFilters' => $this->resolveViewFilters(
				agentViews: ($agentData['views'] ?? []),
				selectedViews: $turn['selectedViews']
			),
		];
	}//end buildRun()

	/**
	 * Log a failed retrieval and return the empty context with its retrieval-scope record.
	 *
	 * @param Exception $error       The failure.
	 * @param mixed     $fileFilters The agent's file filters, or null.
	 * @param bool      $validated   Whether validated mode is on.
	 *
	 * @return array{text: string, sources: array<int, mixed>, retrievalScope: mixed} The empty context.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	private function failedRetrieval(Exception $error, mixed $fileFilters, bool $validated): array {
		$this->logger->error(
			message: '[ContextRetrievalHandler] Failed to retrieve context',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'error' => $error->getMessage(),
			]
		);

		return [
			'text' => '',
			'sources' => [],
			'retrievalScope' => ValidatedMode::record(
				fileFilters: $fileFilters,
				validated: $validated,
				floor: null,
				passed: 0,
				best: null
			),
		];
	}//end failedRetrieval()

	/**
	 * Retrieve the in-scope candidates of a run, drop those under the validated-mode floor and collect the sources.
	 *
	 * @param array<string, mixed> $run       The run: query, speaker, agent data, settings and view filters.
	 * @param bool                 $validated Whether validated mode is on.
	 *
	 * @return array{text: string, sources: array<int, mixed>, retrievalScope: mixed} The context.
	 *
	 * @throws Exception When the retrieval fails.
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	private function scopedRetrieval(array $run, bool $validated): array {
		$floor = self::validatedFloor(agentData: $run['agentData'], validated: $validated);
		$found = $this->scopedCandidates(run: $run, validated: $validated);
		$passing = ValidatedMode::aboveFloor(rows: $found['results'], floor: ($floor ?? 0.0));
		$found['results'] = $passing['rows'];
		$collected = (new RetrievalSourceCollector(settings: $run['settings']))->collect(found: $found);
		$this->logRetrieved(run: $run, collected: $collected + ['rawResultsCount' => count($found['results'])]);

		return [
			'text' => $collected['text'],
			'sources' => $collected['sources'],
			'retrievalScope' => ValidatedMode::record(
				fileFilters: $run['agentData']['ragFileFilters'] ?? null,
				validated: $validated,
				floor: $floor,
				passed: count($collected['sources']),
				best: $passing['best']
			),
		];
	}//end scopedRetrieval()

	/**
	 * The relevance floor of a validated turn; null when the agent is not in validated mode.
	 *
	 * @param array $agentData The agent's data.
	 * @param bool  $validated Whether the agent is in validated mode.
	 *
	 * @return float|null
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	private static function validatedFloor(array $agentData, bool $validated): ?float {
		if ($validated === false) {
			return null;
		}

		return ValidatedMode::floor(agentData: $agentData);
	}//end validatedFloor()

	/**
	 * Narrow a turn's run to the agent's file set (memory-retrieval-scope D1), and in
	 * validated mode to the validated files only, with object search and views off.
	 * An empty set switches file search off; it never falls back to an unscoped search.
	 *
	 * A validated turn in hybrid mode searches semantically: the floor is a similarity,
	 * and a hybrid row carries the fused rank score instead (about 0.02 for a top hit),
	 * so no hybrid passage could ever reach it (found live: every question abstained).
	 *
	 * @param array<string, mixed> $run       The turn's run.
	 * @param bool                 $validated Whether the agent is in validated mode.
	 *
	 * @return array<string, mixed> The run with `fileIds` set.
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	private function withFileScope(array $run, bool $validated): array {
		$run['fileIds'] = $this->sources->fileScope?->resolve(filters: ($run['agentData']['ragFileFilters'] ?? null));
		if ($validated === true) {
			if ($run['settings']['searchMode'] === 'hybrid') {
				$run['settings']['searchMode'] = 'semantic';
			}

			$run['settings']['include']['object'] = false;
			$run['viewFilters'] = [];
			$run['fileIds'] = ValidatedMode::fileSet(fileIds: $run['fileIds'], tagged: ($this->sources->validatedFiles?->fileIds() ?? []));
		}

		if ($run['fileIds'] === []) {
			$run['settings']['include']['file'] = false;
		}

		return $run;
	}//end withFileScope()

	/**
	 * The turn's candidate rows within its file scope, the agent's knowledge bases
	 * first; a validated turn keeps file rows only and drops the search text.
	 *
	 * @param array<string, mixed> $run       The turn's run, with `fileIds`.
	 * @param bool                 $validated Whether the agent is in validated mode.
	 *
	 * @return array<string, mixed> The found shape with `results` narrowed.
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 */
	private function scopedCandidates(array $run, bool $validated): array {
		$found = $this->candidateResults(run: $run);
		$found['results'] = self::withinFileScope(results: $found['results'], fileIds: $run['fileIds']);
		// The agent's knowledge bases are their own scope (memory-knowledge-bases); a
		// validated turn still answers from validated files only (memory-retrieval-scope).
		$knowledge = $this->knowledgeBaseRows(run: $run);
		if ($validated === false) {
			$found['results'] = array_merge($knowledge, (array)$found['results']);
			return $found;
		}

		$knowledge = self::withinFileScope(results: $knowledge, fileIds: ($run['fileIds'] ?? []));
		$found['results'] = self::validatedRows(
			results: array_merge($knowledge, (array)$found['results']),
			include: $run['settings']['include']
		);
		$found['text'] = '';

		return $found;
	}//end scopedCandidates()

	/**
	 * The rows a validated turn may use: file rows only, and none when file
	 * search is off (no validated file, or none within the agent's filters).
	 *
	 * @param mixed                $results The candidate rows.
	 * @param array<string, mixed> $include Which kinds the turn searches.
	 *
	 * @return list<mixed>
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 */
	private static function validatedRows(mixed $results, array $include): array {
		if (($include['file'] ?? false) === false || is_array($results) === false) {
			return [];
		}

		return array_values(
			array_filter(
				$results,
				static fn (mixed $row): bool => is_array($row) === true && ($row['entity_type'] ?? null) === 'file'
			)
		);
	}//end validatedRows()

	/**
	 * Drop file rows outside the agent's file set; object rows pass. Without a
	 * file set (null) every row passes.
	 *
	 * @param mixed          $results The candidate rows.
	 * @param list<int>|null $fileIds The file set, or null when unscoped.
	 *
	 * @return mixed The rows within the scope.
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 */
	private static function withinFileScope(mixed $results, array|null $fileIds): mixed {
		if ($fileIds === null || is_array($results) === false) {
			return $results;
		}

		return array_values(
			array_filter(
				$results,
				static fn (mixed $row): bool => is_array($row) === false
					|| ($row['entity_type'] ?? null) !== 'file'
					|| in_array((int)($row['entity_id'] ?? 0), $fileIds, true) === true
			)
		);
	}//end withinFileScope()

	/**
	 * Refuse a scoped turn whose file or folder the speaker cannot open, before
	 * anything of the turn is stored or any model is called. An unscoped turn passes.
	 *
	 * @param array<string, mixed> $ragSettings The turn's RAG settings.
	 * @param string               $speaker     The uid the turn is read as.
	 *
	 * @return void
	 *
	 * @throws TurnScopeException 400 for a malformed scope, 404 for one the speaker cannot open.
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-one-document-req-dchat-001
	 */
	public function assertScopeReadable(array $ragSettings, string $speaker): void {
		$scope = (new TurnScope())->fromRagSettings(ragSettings: $ragSettings);
		if ($scope === null) {
			return;
		}

		if ($this->sources->scopedSource === null) {
			throw new TurnScopeException(status: 404);
		}

		$this->sources->scopedSource->assertReadable(scope: $scope, speaker: $speaker);
	}//end assertScopeReadable()

	/**
	 * The context of a scoped turn: only the passages of its file or folder, each
	 * numbered so the answer can cite it, with the sources in that same order.
	 * Nothing matching leaves the sources empty, and `noMatch` carries the reply.
	 *
	 * @param array{type: string, fileId: int} $scope   The turn's scope.
	 * @param string                           $query   The question.
	 * @param string                           $speaker The uid the files are read as.
	 * @param int                              $limit   The most passages kept.
	 *
	 * @return array{text: string, sources: list<array<string, mixed>>, scoped: true, noMatch: string}
	 *
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-a-turn-can-be-about-a-collection-req-dchat-002
	 * @spec openspec/changes/archive/2026-11-25-chat-about-a-document-cites-its-sources/specs/document-chat/spec.md#requirement-every-scoped-answer-cites-its-sources-req-dchat-003
	 */
	private function scopedContext(array $scope, string $query, string $speaker, int $limit): array {
		$context = ['text' => '', 'sources' => [], 'scoped' => true, 'noMatch' => ''];
		if ($this->sources->scopedSource === null) {
			return $context;
		}

		$context['noMatch'] = $this->sources->scopedSource->noMatchReply(scope: $scope);
		try {
			$passages = $this->sources->scopedSource->matching(scope: $scope, query: $query, speaker: $speaker, limit: max(1, $limit));
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[ContextRetrievalHandler] Failed to read the scope of the turn',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return $context;
		}

		foreach ($passages as $passage) {
			$where = $passage['name'];
			if ($passage['page'] !== null) {
				$where .= ', page ' . $passage['page'];
			}

			$context['text'] .= '[' . $passage['number'] . '] Source: ' . $where . "\n" . $passage['text'] . "\n\n";
			// The turn schema types a source id as a string; an integer id is
			// refused when the answer is stored, and the whole turn fails.
			$context['sources'][] = [
				'id' => (string)$passage['file_id'],
				'type' => 'file',
				'name' => $passage['name'],
				'similarity' => $passage['score'],
				'text' => $passage['text'],
				'file_id' => $passage['file_id'],
				'file_path' => $passage['file_path'],
				'page' => $passage['page'],
				'passage' => $passage['number'],
			];
		}

		return $context;
	}//end scopedContext()

	/**
	 * The turn's search mode and, per source type, its include flag and limit:
	 * the agent's settings with the caller's RAG overrides applied.
	 *
	 * @param array<string, mixed> $agentData   The agent payload.
	 * @param array<string, mixed> $ragSettings The caller's overrides.
	 *
	 * @return array{searchMode: mixed, include: array{file: mixed, object: mixed}, limit: array{file: mixed, object: mixed}}
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 */
	private function retrievalSettings(array $agentData, array $ragSettings): array {
		$numSources = $agentData['ragNumSources'] ?? 5;

		return [
			'searchMode' => $agentData['ragSearchMode'] ?? 'hybrid',
			'include' => [
				'file' => $ragSettings['includeFiles'] ?? ($agentData['searchFiles'] ?? true),
				'object' => $ragSettings['includeObjects'] ?? ($agentData['searchObjects'] ?? true),
			],
			'limit' => [
				'file' => $ragSettings['numSourcesFiles'] ?? $numSources,
				'object' => $ragSettings['numSourcesObjects'] ?? $numSources,
			],
		];
	}//end retrievalSettings()

	/**
	 * The candidate rows and the context text they start from: the graph's
	 * neighbourhood and relations in graph mode, else the scoped keyword search.
	 *
	 * Fetches twice the larger source limit, so the per-type limits can still be
	 * met after rows are filtered by type.
	 *
	 * @param array<string, mixed> $run The query, agent payload, settings and view filters.
	 *
	 * @return array{results: mixed, text: mixed}
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 */
	private function candidateResults(array $run): array {
		$searchMode = $run['settings']['searchMode'];
		$fetchLimit = max($run['settings']['limit']['file'], $run['settings']['limit']['object']) * 2;

		$graph = null;
		if ($searchMode === 'graph') {
			$graph = $this->graphContext(query: $run['query'], agentData: $run['agentData'], limit: $fetchLimit);
		}

		if ($graph === null && ($searchMode === 'semantic' || $searchMode === 'hybrid')) {
			$rows = $this->vectorRows(run: $run, searchMode: $searchMode, limit: $fetchLimit);
			if ($rows !== null) {
				return ['results' => $rows, 'text' => ''];
			}
		}

		if ($graph === null) {
			return [
				'results' => $this->searchScoped(
					query: $run['query'],
					limit: $fetchLimit,
					viewFilters: $run['viewFilters'],
					applicationSlug: (string)($run['agentData']['applicationSlug'] ?? '')
				),
				'text' => '',
			];
		}

		return [
			'results' => ($graph['results'] ?? []),
			'text' => ($graph['relations'] ?? ''),
		];
	}//end candidateResults()

	/**
	 * Semantic or hybrid rows from OpenRegister's vector facade, or null to take the keyword path.
	 *
	 * The empty-views gate holds here too: without a resolved view set the facade is
	 * not asked, and {@see searchScoped()} decides (the app's registers, or nothing).
	 * One exception: a turn that searches files only, within a known non-empty file
	 * set, has nothing to fan out over, so the facade is asked for it. That is every
	 * validated turn, whose views are dropped on purpose (found live: without it a
	 * validated agent never received a passage and abstained on every question).
	 *
	 * The agent's file set goes along, so a facade with a file scope searches only those
	 * files; {@see withinFileScope()} still drops file rows outside it afterwards.
	 *
	 * @param array<string, mixed> $run        The query, the resolved view filters and the file set.
	 * @param string               $searchMode `semantic` or `hybrid`.
	 * @param int                  $limit      At most this many rows.
	 *
	 * @return array<int, array<string, mixed>>|null The rows, or null for the keyword path.
	 *
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-2-1
	 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-2-2
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 */
	private function vectorRows(array $run, string $searchMode, int $limit): ?array {
		if (empty($run['viewFilters']) === true && self::searchesKnownFilesOnly(run: $run) === false) {
			return null;
		}

		if ($this->sources->vectorSearch === null) {
			$this->logger->info(
				message: '[ContextRetrievalHandler] semantic/hybrid RAG mode requested without vector search wired; degrading to keyword search',
				context: ['searchMode' => $searchMode]
			);
			return null;
		}

		return $this->sources->vectorSearch->search(
			mode: $searchMode,
			query: (string)$run['query'],
			limit: $limit,
			scope: ['views' => array_values($run['viewFilters']), 'fileIds' => self::facadeFileScope(run: $run)]
		);
	}//end vectorRows()

	/**
	 * The file set handed to the facade: only for a turn that searches no objects.
	 *
	 * A facade file scope returns file passages only (openregister#11411), so a turn
	 * that also searches objects is asked unscoped and its file rows outside the set
	 * are dropped afterwards by {@see withinFileScope()}.
	 *
	 * @param array<string, mixed> $run The turn's run, with `settings` and `fileIds`.
	 *
	 * @return list<int>|null The file set, or null to ask the facade unscoped.
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
	 */
	private static function facadeFileScope(array $run): ?array {
		if (($run['settings']['include']['object'] ?? true) !== false) {
			return null;
		}

		return ($run['fileIds'] ?? null);
	}//end facadeFileScope()

	/**
	 * Whether the turn searches files only, within a known non-empty file set.
	 *
	 * Such a search cannot fan out across the instance's registers, so the
	 * empty-views gate does not apply to it.
	 *
	 * @param array<string, mixed> $run The turn's run, with `settings` and `fileIds`.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
	 */
	private static function searchesKnownFilesOnly(array $run): bool {
		$include = ($run['settings']['include'] ?? []);
		$fileIds = ($run['fileIds'] ?? null);

		return ($include['object'] ?? true) === false
			&& ($include['file'] ?? false) !== false
			&& is_array($fileIds) === true
			&& $fileIds !== [];
	}//end searchesKnownFilesOnly()

	/**
	 * The file rows of the agent's knowledge bases, first in the source list.
	 *
	 * Searched as the person in the session through the vector facade's file
	 * scope; none without the knowledge base retrieval, the facade or its scope.
	 *
	 * @param array<string, mixed> $run The query, speaker, agent payload and settings.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/knowledge-bases/spec.md#requirement-an-agent-answers-from-its-attached-knowledge-bases-req-kb-002
	 */
	private function knowledgeBaseRows(array $run): array {
		if ($this->sources->knowledgeBases === null) {
			return [];
		}

		return $this->sources->knowledgeBases->rows(
			agentData: $run['agentData'],
			query: $run['query'],
			speaker: (string)$run['speaker'],
			limit: (int)$run['settings']['limit']['file']
		);
	}//end knowledgeBaseRows()

	/**
	 * Log what one retrieval run collected.
	 *
	 * @param array<string, mixed> $run       The run's settings and view filters.
	 * @param array<string, mixed> $collected The collected text, sources and counts, plus `rawResultsCount`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 */
	private function logRetrieved(array $run, array $collected): void {
		$this->logger->info(
			message: '[ContextRetrievalHandler] Context retrieved',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'numSources' => count($collected['sources']),
				'fileSources' => $collected['fileSources'],
				'objectSources' => $collected['objectSources'],
				'contextLength' => strlen($collected['text']),
				'searchMode' => $run['settings']['searchMode'],
				'includeObjects' => $run['settings']['include']['object'],
				'includeFiles' => $run['settings']['include']['file'],
				'numSourcesFiles' => $run['settings']['limit']['file'],
				'numSourcesObjects' => $run['settings']['limit']['object'],
				'rawResultsCount' => $collected['rawResultsCount'],
				'viewFilters' => count($run['viewFilters']),
			]
		);
	}//end logRetrieved()

	/**
	 * The graph mode's context, or null to degrade to the keyword path.
	 *
	 * Null when the agent has not enabled the graph, no retriever is wired, the graph
	 * names no visible seed, or it fails; each is logged at info, never thrown.
	 *
	 * @param string $query The user's query.
	 * @param array<string, mixed> $agentData The agent payload.
	 * @param int $limit The most records to hydrate.
	 *
	 * @return array{results: array<int, array<string, mixed>>, relations: string}|null
	 *
	 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-available-to-context-assembly
	 */
	private function graphContext(string $query, array $agentData, int $limit): ?array {
		$reason = 'the agent has not enabled the knowledge graph';
		$graph = null;
		if (($agentData['graphEnabled'] ?? false) === true && $this->sources->graphRetriever !== null) {
			$reason = 'the graph names no visible entity in the query';
			try {
				$graph = $this->sources->graphRetriever->retrieve(query: $query, limit: $limit);
			} catch (Throwable $e) {
				$reason = 'the graph could not be read: ' . $e->getMessage();
			}
		}

		if ($graph === null) {
			$this->logger->info(
				message: '[ContextRetrievalHandler] graph RAG mode degrades to keyword search: ' . $reason,
				context: ['file' => __FILE__, 'line' => __LINE__]
			);
		}

		return $graph;

	}//end graphContext()

	/**
	 * Resolve the effective view filter set from agent views + user selection.
	 *
	 * Ported from the original's inline branching: agent views intersected with
	 * the user's selection when both are present; agent views when only they
	 * exist; the user selection when the agent has none.
	 *
	 * @param array $agentViews View UUIDs configured on the agent.
	 * @param array $selectedViews View UUIDs the caller selected.
	 *
	 * @return array The effective view filter UUIDs.
	 */
	private function resolveViewFilters(array $agentViews, array $selectedViews): array {
		if (empty($agentViews) === false) {
			if (empty($selectedViews) === false) {
				return array_values(array_intersect($agentViews, $selectedViews));
			}

			return $agentViews;
		}

		return $selectedViews;
	}//end resolveViewFilters()

	/**
	 * Run the keyword search only when the agent has declared a data scope.
	 *
	 * 🔴 GATE. An unscoped keyword search is not a feature — it is the accident
	 * left behind when the resolved view filters were computed and discarded.
	 * Ungated it fans out across every register and schema on the instance:
	 * measured 2026-07-29 at 71s to answer "Say OK", with OpenRegister bailing
	 * to `Cross-schema property superset exceeds the column budget; using
	 * metadata-only` and then failing 24 count queries. The rows it returned
	 * were metadata-only stubs (`{"id":"…"}`, similarity 1) that went on to
	 * pollute the prompt, so the fan-out cost 71s to make answers *worse*.
	 *
	 * No resolved views means the agent has declared no scope, so there is
	 * nothing legitimate to retrieve — retrieval is skipped and said out loud.
	 *
	 * @param string $query Query text.
	 * @param int $limit Result limit.
	 * @param array<string> $viewFilters Resolved view UUIDs; empty disables retrieval.
	 * @param string $applicationSlug The app the agent is tied to; with no views, its registers are the scope.
	 *
	 * @return array Search rows, or an empty list when out of scope.
	 *
	 * @psalm-return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-apps-agent-answers-from-the-apps-data-first-req-appag-003
	 */
	private function searchScoped(string $query, int $limit, array $viewFilters, string $applicationSlug = ''): array {
		if (empty($viewFilters) === true && trim($applicationSlug) !== '' && $this->sources->appScope !== null) {
			return $this->searchAppRegisters(query: $query, limit: $limit, applicationSlug: $applicationSlug);
		}

		if (empty($viewFilters) === true) {
			$this->logger->info(
				message: '[ContextRetrievalHandler] object retrieval skipped: the agent resolved to no views, '
					. 'and an unscoped search would fan out across every register on the instance. Configure '
					. 'the agent\'s views to enable RAG.',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
				]
			);

			return [];
		}

		return $this->searchKeywordOnly(query: $query, limit: $limit, views: $viewFilters);
	}//end searchScoped()

	/**
	 * Keyword search against OpenRegister's public paginated search.
	 *
	 * Ported from the original's `searchKeywordOnly()` — the one retrieval mode
	 * that already ran on a public surface (`ObjectService::searchObjectsPaginated`,
	 * `_search` full-text term). `_register`/`_schema` are explicitly nulled so a
	 * previous caller's ambient register/schema context on the shared ObjectService
	 * instance cannot silently scope RAG retrieval down to one schema. That
	 * explicit nulling is deliberate and MUST stay: it blocks *ambient* leakage.
	 * Scope is instead declared on purpose, via `$views`.
	 *
	 * 🔴 `$views` is load-bearing for latency, not just correctness. Without it
	 * this search fans out across EVERY register and schema on the instance —
	 * measured 2026-07-29 at 71s over 2,728 magic tables to answer "Say OK",
	 * with OpenRegister bailing out to `Cross-schema property superset exceeds
	 * the column budget; using metadata-only` and then failing 24 count queries.
	 * The caller must not reach this method with an empty view set; see the
	 * gate in `retrieveContext()`.
	 *
	 * @param string $query Query text.
	 * @param int $limit Result limit.
	 * @param array<string> $views View UUIDs scoping the search. Non-empty by
	 *                             contract — `ObjectService` applies them via
	 *                             `applyViewsToQuery()`.
	 *
	 * @return array Search results in the standardized entity shape. Kept wide
	 *               (`list<array<string, mixed>>`) deliberately: the consuming
	 *               loop in retrieveContext() is written against the superset
	 *               shape a future vector-search facade would return
	 *               (`similarity`, `chunk_text`, `metadata`, `entity_type:
	 *               file`), so the keyword rows must not narrow it.
	 *
	 * @psalm-return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
	 */
	private function searchKeywordOnly(string $query, int $limit, array $views): array {
		$results = $this->objectService->searchObjectsPaginated(
			query: [
				'_search' => $query,
				'_limit' => $limit,
				'_register' => null,
				'_schema' => null,
			],
			options: new SearchOptions(views: $views)
		);

		return $this->transform(results: ($results['results'] ?? []), registerName: null);
	}//end searchKeywordOnly()

	/**
	 * Search each of the app's registers and merge the hits by score
	 * (agents-bound-to-their-app): an agent tied to an app, with no views of its
	 * own, answers from that app's data, and each hit names its register.
	 *
	 * @param string $query           The query.
	 * @param int    $limit           The maximum number of hits.
	 * @param string $applicationSlug The app.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-apps-agent-answers-from-the-apps-data-first-req-appag-003
	 */
	private function searchAppRegisters(string $query, int $limit, string $applicationSlug): array {
		$hits = [];
		foreach ($this->sources->appScope?->registersFor(app: $applicationSlug) ?? [] as $register) {
			$results = $this->objectService->searchObjectsPaginated(
				query: [
					'_search' => $query,
					'_limit' => $limit,
					'_register' => $register['id'],
					'_schema' => null,
				]
			);
			array_push($hits, ...$this->transform(results: ($results['results'] ?? []), registerName: $register['name']));
		}

		usort($hits, fn (array $left, array $right): int => ((float)$right['score'] <=> (float)$left['score']));

		return array_slice($hits, 0, $limit);
	}//end searchAppRegisters()

	/**
	 * Turn search results into retrieval hits.
	 *
	 * @param array<int, mixed> $results      The search results.
	 * @param string|null       $registerName The register they came from, when known.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-apps-agent-answers-from-the-apps-data-first-req-appag-003
	 */
	private function transform(array $results, ?string $registerName): array {
		$transformed = [];
		foreach ($results as $result) {
			if (($result instanceof ObjectEntity) === true) {
				$result = array_merge(
					['id' => $result->getUuid()],
					$result->getObject()
				);
			}

			if (is_array($result) === false) {
				continue;
			}

			$transformed[] = [
				'entity_id' => $result['id'] ?? $result['uuid'] ?? null,
				'entity_type' => 'object',
				'text' => $result['_source']['data'] ?? json_encode($result),
				'score' => $result['_score'] ?? 1.0,
				'name' => $result['name'] ?? $result['title'] ?? null,
				'register_name' => $registerName,
			];
		}

		return $transformed;
	}//end transform()
}//end class
