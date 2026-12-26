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
	 * Hermiq-runner-git-capability: a repo-effecting tool resolves only from a grant
	 * that pins the repository and constrains the branch. A descriptor matches by
	 * its mcpId, or else its name.
	 *
	 * @return array<int, array<string, mixed>> The resolved descriptors.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RepoEffectingGrants is a pure rule over the grant grammar, like ToolGrantResolver's static classifiers.
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#scenario-a-request-without-a-valid-token-is-rejected-before-any-tool-work
	 */
	public function descriptorsFor(?ObjectEntity $agent): array {
		if ($agent === null) {
			return [];
		}

		$grants = (new McpRunShapes())->grantsOf(agent: $agent);
		$catalog = $this->toolRegistryFacade->listTools(toolWhitelist: []);
		$allowed = array_flip(
			RepoEffectingGrants::filterIds(
				resolvedIds: $this->grantResolver->resolve(grants: $grants, catalog: $catalog),
				constraints: $this->grantResolver->argumentConstraints(grants: $grants)
			)
		);

		return array_values(
			array_filter(
				$catalog,
				static function (mixed $descriptor) use ($allowed): bool {
					$descriptorId = ($descriptor['mcpId'] ?? ($descriptor['name'] ?? null));
					return is_string($descriptorId) === true && isset($allowed[$descriptorId]) === true;
				}
			)
		);
	}//end descriptorsFor()
}//end class
