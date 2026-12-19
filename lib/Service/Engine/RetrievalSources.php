<?php

/**
 * Hermiq: the optional sources a context retrieval can draw on.
 *
 * Every source is optional: a handler built without one keeps the keyword path,
 * so a test or a caller outside the app needs only the sources it uses.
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Service\Chat\ScopedPassageSource;
use OCA\Hermiq\Service\Graph\GraphContextRetriever;
use OCA\Hermiq\Service\KnowledgeBase\KnowledgeBaseRetrieval;
use OCA\Hermiq\Service\RetrievalScope\FileScopeResolver;
use OCA\Hermiq\Service\RetrievalScope\ValidatedFileSet;

/**
 * The optional collaborators of ContextRetrievalHandler.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-1-3
 */
class RetrievalSources {

	/**
	 * Constructor.
	 *
	 * @param GraphContextRetriever|null  $graphRetriever  The graph mode (knowledge-graph); null keeps graph mode on the keyword path.
	 * @param AppRegisterScope|null       $appScope        The registers of an agent's app (agents-bound-to-their-app).
	 * @param FileScopeResolver|null      $fileScope       The agent's file filters as a file set (memory-retrieval-scope).
	 * @param ScopedPassageSource|null    $scopedSource    The passages of a turn scoped to a file or folder; null refuses such a turn.
	 * @param ValidatedFileSet|null       $validatedFiles  The files carrying the validated tag (memory-retrieval-scope); null is no file.
	 * @param KnowledgeBaseRetrieval|null $knowledgeBases  The agent's knowledge bases (memory-knowledge-bases); null searches none.
	 * @param VectorSearch|null           $vectorSearch    OpenRegister's vector facade (vector-rag); null keeps semantic and hybrid on the keyword path.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly GraphContextRetriever|null $graphRetriever = null,
		public readonly AppRegisterScope|null $appScope = null,
		public readonly FileScopeResolver|null $fileScope = null,
		public readonly ScopedPassageSource|null $scopedSource = null,
		public readonly ValidatedFileSet|null $validatedFiles = null,
		public readonly KnowledgeBaseRetrieval|null $knowledgeBases = null,
		public readonly VectorSearch|null $vectorSearch = null,
	) {
	}//end __construct()
}//end class
