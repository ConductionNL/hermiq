<?php

/**
 * Hermiq McpRunToolCatalogue.
 *
 * The grant-filtered tool catalogue an agent's run may call.
 * Split out of `McpRunController` along its responsibilities.
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller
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
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Service\Workspace\RepoEffectingGrants;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;

/**
 * The grant-filtered tool catalogue an agent's run may call.
 *
 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
 */
class McpRunToolCatalogue {

	/**
	 * Constructor.
	 *
	 * @param ToolRegistryFacade $toolRegistryFacade OR tool catalogue (descriptors).
	 * @param ToolGrantResolver $grantResolver Resolves an agent's grants against the catalogue (default deny).
	 */
	public function __construct(
		private readonly ToolRegistryFacade $toolRegistryFacade,
		private readonly ToolGrantResolver $grantResolver,
	) {
	}//end __construct()

	/**
	 * The resolved (grant-filtered, default-denied) descriptor set for an agent
	 * object: `ToolGrantResolver::resolve($agent->tools, $catalog)` filtered back
	 * onto the catalog descriptors, preserving order.
	 *
	 * @param ObjectEntity|null $agent The agent object, or null when unresolved.
	 *
	 * @return array<int, array<string, mixed>> The resolved descriptors.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function descriptorsFor(?ObjectEntity $agent): array {
		if ($agent === null) {
			return [];
		}

		$grants = (new McpRunShapes())->grantsOf(agent: $agent);
		$catalog = $this->toolRegistryFacade->listTools(toolWhitelist: []);
		$allowed = array_flip($this->resolvedToolIds(grants: $grants, catalog: $catalog));

		return array_values(
			array_filter(
				$catalog,
				static fn (mixed $descriptor): bool => self::isAllowedDescriptor(descriptor: $descriptor, allowed: $allowed)
			)
		);
	}//end descriptorsFor()

	/**
	 * The catalogue tool ids the grants resolve to. Hermiq-runner-git-capability: a
	 * repo-effecting tool resolves only from a grant that pins the repository and
	 * constrains the branch.
	 *
	 * @param array<mixed> $grants The agent's grants.
	 * @param array<int, array<string, mixed>> $catalog The tool catalogue.
	 *
	 * @return array<int, string> The resolved tool ids.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RepoEffectingGrants is a pure rule over the grant grammar, like ToolGrantResolver's static classifiers.
	 */
	private function resolvedToolIds(array $grants, array $catalog): array {
		return RepoEffectingGrants::filterIds(
			resolvedIds: $this->grantResolver->resolve(grants: $grants, catalog: $catalog),
			constraints: $this->grantResolver->argumentConstraints(grants: $grants)
		);

	}//end resolvedToolIds()

	/**
	 * Whether a catalogue descriptor, by its mcpId or else its name, is among the
	 * allowed tool ids.
	 *
	 * @param mixed $descriptor One catalogue descriptor.
	 * @param array<string, int> $allowed The allowed tool ids as keys.
	 *
	 * @return bool True when the descriptor is allowed.
	 */
	private static function isAllowedDescriptor(mixed $descriptor, array $allowed): bool {
		$descriptorId = ($descriptor['mcpId'] ?? ($descriptor['name'] ?? null));
		return is_string($descriptorId) === true && isset($allowed[$descriptorId]) === true;

	}//end isAllowedDescriptor()
}//end class
