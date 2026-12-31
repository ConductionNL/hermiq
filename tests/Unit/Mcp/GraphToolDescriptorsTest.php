<?php

/**
 * The knowledge-graph tools are declared as read-only, user-reach tools whose
 * schemas name the arguments a traversal needs.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-exposed-as-governed-agent-tools
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\GraphToolDescriptors;
use OCA\Hermiq\Mcp\ReadOnlyToolHints;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Mcp\GraphToolDescriptors::class)]
final class GraphToolDescriptorsTest extends TestCase {

	public function testTheIdsListExactlyTheDeclaredTools(): void {
		$declared = array_column(GraphToolDescriptors::ALL, 'id');

		self::assertSame(GraphToolDescriptors::IDS, $declared);
		self::assertSame(['hermiq.graphNeighbors', 'hermiq.graphPath'], $declared);
	}

	public function testEveryToolIsReadOnlyAndReachesTheUser(): void {
		foreach (GraphToolDescriptors::ALL as $tool) {
			self::assertSame('user', $tool['reach'], $tool['id']);
			self::assertSame('graphEntity', $tool['subject'], $tool['id']);
			foreach (ReadOnlyToolHints::HINTS as $hint => $value) {
				self::assertSame($value, $tool[$hint], $tool['id'] . ' ' . $hint);
			}
		}
	}

	public function testTheNeighboursToolRequiresAnEntityAndTakesDepthAndPredicates(): void {
		$tool = array_column(GraphToolDescriptors::ALL, null, 'id')[GraphToolDescriptors::NEIGHBORS];

		self::assertSame('list', $tool['action']);
		self::assertSame(['entity'], $tool['inputSchema']['required']);
		self::assertSame(['entity', 'depth', 'predicates'], array_keys($tool['inputSchema']['properties']));
		self::assertSame('array', $tool['inputSchema']['properties']['predicates']['type']);
	}

	public function testThePathToolRequiresBothEndsAndAllowsAHopLimit(): void {
		$tool = array_column(GraphToolDescriptors::ALL, null, 'id')[GraphToolDescriptors::PATH];

		self::assertSame('get', $tool['action']);
		self::assertSame(['from', 'to'], $tool['inputSchema']['required']);
		self::assertSame(['from', 'to', 'maxHops'], array_keys($tool['inputSchema']['properties']));
	}

	public function testNoDescriptionPromisesRecordContent(): void {
		foreach (GraphToolDescriptors::ALL as $tool) {
			self::assertStringContainsString('never record content', $tool['description'], $tool['id']);
		}
	}
}
