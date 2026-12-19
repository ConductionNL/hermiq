<?php

/**
 * Tests that a turn searching only a known file set reaches the vector facade
 * without views, so a validated agent can answer (memory-retrieval-scope).
 *
 * Found live on 2026-11-28: a validated turn drops its views on purpose, and the
 * empty-views gate then kept the facade from being asked at all, so every
 * question abstained, also one a validated file answers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ContextRetrievalHandler;
use OCA\Hermiq\Service\Engine\RetrievalSources;
use OCA\Hermiq\Service\Engine\VectorSearch;
use OCA\Hermiq\Service\RetrievalScope\FileScopeResolver;
use OCA\Hermiq\Service\RetrievalScope\ValidatedFileSet;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Service\Search\VectorSearchFacadeStub;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * The empty-views gate and a file-only search over a known file set.
 */
final class ContextRetrievalKnownFilesGateTest extends TestCase {

	/**
	 * A retrieval by an agent without views over a facade holding one validated and one other file.
	 *
	 * @param VectorSearchFacadeStub $facade    The facade stub.
	 * @param array<string, mixed>   $agentData The agent's payload, merged over a view-less agent.
	 * @param list<int>              $tagged    The files carrying the validated tag.
	 * @param list<int>|null         $fileSet   What the agent's file filters resolve to.
	 *
	 * @return array<string, mixed> The retrieved context.
	 */
	private function retrieve(VectorSearchFacadeStub $facade, array $agentData, array $tagged, ?array $fileSet=null): array {
		$facade->rows = [
			['entity_type' => 'file', 'entity_id' => 105, 'chunk_text' => 'Open on Sundays at 11:00.', 'similarity' => 0.78, 'metadata' => ['file_id' => 105]],
			['entity_type' => 'file', 'entity_id' => 106, 'chunk_text' => 'A ticket costs 14 euro.', 'similarity' => 0.9, 'metadata' => ['file_id' => 106]],
			['entity_type' => 'object', 'entity_id' => 'obj-1', 'chunk_text' => 'Besluit', 'similarity' => 0.95, 'metadata' => ['uuid' => 'obj-1']],
		];

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($facade);

		$resolver = $this->createMock(originalClassName: FileScopeResolver::class);
		$resolver->method('resolve')->willReturn($fileSet);

		$validated = $this->createMock(originalClassName: ValidatedFileSet::class);
		$validated->method('fileIds')->willReturn($tagged);

		$agent = new ObjectEntity();
		$agent->setUuid('agent-uuid');
		$agent->setObject(
			array_merge(
				['name' => 'Library desk', 'views' => [], 'ragSearchMode' => 'semantic'],
				$agentData
			)
		);

		$handler = new ContextRetrievalHandler(objectService: $this->createMock(originalClassName: ObjectService::class), logger: new NullLogger(), sources: new RetrievalSources(fileScope: $resolver, validatedFiles: $validated, vectorSearch: new VectorSearch(container: $container, logger: new NullLogger(), facadeClass: VectorSearchFacadeStub::class)));

		return $handler->retrieveContext(query: 'When does the library open on Sundays?', agent: $agent);
	}//end retrieve()

	/**
	 * A validated agent without views asks the facade and keeps only its validated file above the floor.
	 *
	 * @return void
	 */
	public function testAValidatedAgentWithoutViewsReceivesItsValidatedPassage(): void {
		$facade  = new VectorSearchFacadeStub();
		$context = $this->retrieve(facade: $facade, agentData: ['answerOnlyFromValidated' => true, 'ragMinSimilarity' => 0.5], tagged: [105]);

		$this->assertSame(expected: 'searchSemantic', actual: $facade->calls[0][0]);
		$this->assertSame(expected: ['105'], actual: array_map('strval', array_column($context['sources'], 'id')));
		$this->assertFalse(condition: $context['retrievalScope']['abstained']);
	}//end testAValidatedAgentWithoutViewsReceivesItsValidatedPassage()

	/**
	 * A validated agent in hybrid mode is searched semantically, so its floor meets a similarity, not a rank score.
	 *
	 * @return void
	 */
	public function testAValidatedHybridAgentIsSearchedSemantically(): void {
		$facade  = new VectorSearchFacadeStub();
		$context = $this->retrieve(
			facade: $facade,
			agentData: ['answerOnlyFromValidated' => true, 'ragMinSimilarity' => 0.5, 'ragSearchMode' => 'hybrid'],
			tagged: [105]
		);

		$this->assertSame(expected: 'searchSemantic', actual: $facade->calls[0][0]);
		$this->assertFalse(condition: $context['retrievalScope']['abstained']);
	}//end testAValidatedHybridAgentIsSearchedSemantically()

	/**
	 * An agent outside validated mode keeps its hybrid search.
	 *
	 * @return void
	 */
	public function testAnUnvalidatedHybridAgentKeepsHybrid(): void {
		$facade = new VectorSearchFacadeStub();
		$this->retrieve(facade: $facade, agentData: ['searchObjects' => false, 'ragSearchMode' => 'hybrid'], tagged: [], fileSet: [105]);

		$this->assertSame(expected: 'searchHybrid', actual: $facade->calls[0][0]);
	}//end testAnUnvalidatedHybridAgentKeepsHybrid()

	/**
	 * Without any validated file the facade is not asked and the turn abstains.
	 *
	 * @return void
	 */
	public function testNoValidatedFileLeavesTheFacadeUnasked(): void {
		$facade  = new VectorSearchFacadeStub();
		$context = $this->retrieve(facade: $facade, agentData: ['answerOnlyFromValidated' => true], tagged: []);

		$this->assertSame(expected: [], actual: $facade->calls);
		$this->assertSame(expected: [], actual: $context['sources']);
		$this->assertTrue(condition: $context['retrievalScope']['abstained']);
	}//end testNoValidatedFileLeavesTheFacadeUnasked()

	/**
	 * An agent without views that also searches objects keeps the gate: the facade is not asked.
	 *
	 * @return void
	 */
	public function testAViewlessObjectSearchStillKeepsTheGate(): void {
		$facade = new VectorSearchFacadeStub();
		$this->retrieve(facade: $facade, agentData: ['searchFiles' => true, 'searchObjects' => true], tagged: [], fileSet: [105]);

		$this->assertSame(expected: [], actual: $facade->calls);
	}//end testAViewlessObjectSearchStillKeepsTheGate()

	/**
	 * An agent without views that searches files only, within its file filters, asks the facade.
	 *
	 * @return void
	 */
	public function testAViewlessFileOnlySearchWithinItsFiltersAsksTheFacade(): void {
		$facade  = new VectorSearchFacadeStub();
		$context = $this->retrieve(facade: $facade, agentData: ['searchFiles' => true, 'searchObjects' => false], tagged: [], fileSet: [106]);

		$this->assertSame(expected: 'searchSemantic', actual: $facade->calls[0][0]);
		$this->assertSame(expected: ['106'], actual: array_map('strval', array_column($context['sources'], 'id')));
	}//end testAViewlessFileOnlySearchWithinItsFiltersAsksTheFacade()

	/**
	 * Without file filters (no known file set) a view-less file-only search keeps the gate.
	 *
	 * @return void
	 */
	public function testAViewlessFileSearchWithoutAFileSetKeepsTheGate(): void {
		$facade = new VectorSearchFacadeStub();
		$this->retrieve(facade: $facade, agentData: ['searchFiles' => true, 'searchObjects' => false], tagged: [], fileSet: null);

		$this->assertSame(expected: [], actual: $facade->calls);
	}//end testAViewlessFileSearchWithoutAFileSetKeepsTheGate()
}//end class
