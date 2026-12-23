<?php

/**
 * Hermiq GovernedResearchTools.
 *
 * Opens a research run's toolbox on the SAME governed chain a chat turn uses
 * (design D2): the agent's granted functions from `ToolLoop::listAgentFunctions()`,
 * bound to one `FacadeToolInvoker` by `ToolLoop::buildFunctionInfos()`. Every
 * search and fetch therefore passes the grants, the guardrail policy, the
 * egress guard, tracing and redaction exactly as in chat. A tool the agent was
 * not granted is simply not listed, so the toolbox is not opened.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Research
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/deep-research/spec.md#requirement-the-research-goes-through-the-agents-governed-tools-and-records-every-source-req-research-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Research;

use LLPhant\Chat\FunctionInfo\FunctionInfo;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;

/**
 * Opens a research toolbox over the agent's governed tool chain.
 *
 * @spec openspec/specs/deep-research/spec.md#requirement-the-research-goes-through-the-agents-governed-tools-and-records-every-source-req-research-002
 */
class GovernedResearchTools implements ResearchTools {

	/**
	 * The search tool's registry id.
	 */
	public const SEARCH = 'hermiq.webSearch';

	/**
	 * The fetch tool's registry id.
	 */
	public const FETCH = 'hermiq.webFetch';

	/**
	 * Constructor.
	 *
	 * @param ToolLoop        $toolLoop Lists the agent's granted functions and binds them to the governed invoker.
	 * @param ResearchObjects $objects  Reads the agent.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ToolLoop $toolLoop,
		private readonly ResearchObjects $objects,
	) {
	}//end __construct()

	/**
	 * The toolbox for this agent, or null when it may not both search and read the web.
	 *
	 * @param string $agentId        The agent running the research.
	 * @param string $organisation   The run's organisation, whose tool policy applies.
	 * @param string $conversationId The conversation the run belongs to.
	 *
	 * @return ResearchToolbox|null The toolbox.
	 *
	 * @spec openspec/specs/deep-research/spec.md#requirement-the-research-goes-through-the-agents-governed-tools-and-records-every-source-req-research-002
	 */
	public function open(string $agentId, string $organisation, string $conversationId): ResearchToolbox|null {
		$agent = $this->objects->readable(uuid: $agentId, schema: ResearchObjects::AGENT);
		if ($agent === null) {
			return null;
		}

		$functions = $this->researchFunctions(
			functions: $this->toolLoop->listAgentFunctions(agent: $agent, selectedTools: [self::SEARCH, self::FETCH])
		);
		if (count($functions) !== 2) {
			return null;
		}

		$surface                 = new ToolSurfaceRun();
		$surface->functions      = array_values($functions);
		$surface->agent          = $agent;
		$surface->organisation   = $organisation;
		$surface->conversationId = $conversationId;
		$infos = $this->toolLoop->buildFunctionInfos(run: $surface);
		$run = new ToolSurfaceRun();
		$run->functions      = array_values($functions);
		$run->agent          = $agent;
		$run->organisation   = $organisation;
		$run->conversationId = $conversationId;

		$infos = $this->toolLoop->buildFunctionInfos(run: $run);

		$search = $this->infoNamed(infos: $infos, name: (string)$functions[self::SEARCH]['name']);
		$fetch  = $this->infoNamed(infos: $infos, name: (string)$functions[self::FETCH]['name']);
		if ($search === null || $fetch === null) {
			return null;
		}

		return new InvokerToolbox(search: $search, fetch: $fetch);
	}//end open()

	/**
	 * The search and fetch descriptors among the agent's functions, by registry id.
	 *
	 * @param array<int, mixed> $functions The agent's flattened function descriptors.
	 *
	 * @return array<string, array<string, mixed>> The two descriptors that were listed.
	 */
	private function researchFunctions(array $functions): array {
		$named = array_filter($functions, static fn (mixed $function): bool => is_array($function) && isset($function['name']));
		$byId  = [];
		foreach ($named as $function) {
			// The same id resolution ToolLoop applies: the registry id, else the name.
			$byId[(string)($function['mcpId'] ?? $function['name'])] = $function;
		}

		return array_intersect_key($byId, array_flip([self::SEARCH, self::FETCH]));
	}//end researchFunctions()

	/**
	 * The bound function of this name, or null.
	 *
	 * @param array<int, mixed> $infos The bound functions.
	 * @param string            $name  The function name.
	 *
	 * @return FunctionInfo|null
	 */
	private function infoNamed(array $infos, string $name): ?FunctionInfo {
		foreach ($infos as $info) {
			if ($info instanceof FunctionInfo && $info->name === $name) {
				return $info;
			}
		}

		return null;
	}//end infoNamed()
}//end class
