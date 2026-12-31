<?php

/**
 * ToolSearchService: malformed descriptors are not granted, keyword matches are capped,
 * and a query that cannot be embedded falls back to keyword search.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-a-resolved-catalog-exceeds-the-disclosure-threshold
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\Engine\VectorSearch;
use OCA\Hermiq\Service\ToolSearchService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Edges of tool search.
 */
#[CoversClass(\OCA\Hermiq\Service\ToolSearchService::class)]
final class ToolSearchServiceCoverageTest extends TestCase {

	/**
	 * Descriptors that are not arrays or carry no id are never granted.
	 *
	 * @return void
	 */
	public function testMalformedDescriptorsAreNotGranted(): void {
		$service = new ToolSearchService();
		$service->registerResolved(descriptors: ['junk', ['description' => 'no id'], ['mcpId' => ''], ['name' => 'by_name']]);

		$this->assertTrue($service->isGranted(id: 'by_name'));
		$this->assertFalse($service->isGranted(id: ''));
		$this->assertSame([['name' => 'by_name']], $service->search(query: 'by_name'));
	}//end testMalformedDescriptorsAreNotGranted()

	/**
	 * A keyword search returns at most ten matches.
	 *
	 * @return void
	 */
	public function testKeywordMatchesAreCapped(): void {
		$service = new ToolSearchService();
		$descriptors = [];
		for ($i = 0; $i < 15; $i++) {
			$descriptors[] = ['mcpId' => 'files.tool' . $i, 'description' => 'files'];
		}

		$service->registerResolved(descriptors: $descriptors);

		$this->assertCount(10, $service->search(query: 'files'));
	}//end testKeywordMatchesAreCapped()

	/**
	 * When the query cannot be embedded, the keyword search answers.
	 *
	 * @return void
	 */
	public function testAnUnembeddableQueryFallsBackToKeywords(): void {
		$vectors = $this->createMock(VectorSearch::class);
		$vectors->method('modelId')->willReturn('m');
		$vectors->method('embedTexts')->willReturnCallback(
			static fn (array $texts): ?array => (count($texts) === 2 ? [[1.0, 0.0], [0.0, 1.0]] : null)
		);
		$service = new ToolSearchService(vectors: $vectors);
		$service->registerResolved(descriptors: [['mcpId' => 'talk.send'], ['mcpId' => 'leads.list']]);

		$this->assertSame([['mcpId' => 'leads.list']], $service->search(query: 'leads'));
	}//end testAnUnembeddableQueryFallsBackToKeywords()
}//end class
