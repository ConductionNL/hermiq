<?php

/**
 * Hermiq EdgeEnds.
 *
 * Reads the two ends of a graph edge view.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Graph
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
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-available-to-context-assembly
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Graph;

/**
 * The ends of an edge view.
 *
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-available-to-context-assembly
 */
class EdgeEnds {

	/**
	 * The endpoint of an edge that is not the given node.
	 *
	 * @param array<string, mixed> $edge The edge view.
	 * @param string $uuid The near node.
	 *
	 * @return string The far node.
	 *
	 * @spec openspec/specs/knowledge-graph/spec.md#requirement-graph-traversal-is-available-to-context-assembly
	 */
	public function far(array $edge, string $uuid): string {
		if ($edge['from'] === $uuid) {
			return (string)$edge['to'];
		}

		return (string)$edge['from'];

	}//end far()
}//end class
