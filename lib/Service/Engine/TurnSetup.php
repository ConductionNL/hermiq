<?php

/**
 * Hermiq turn setup.
 *
 * What a chat turn does before its model is asked: log its start, resolve the
 * agent's tool functions, and record which provider saw it. Split out of
 * `ResponseGenerationHandler`, which keeps the orchestration of the turn.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Service\AiFeature\FeatureProviderResolver;
use OCA\Hermiq\Service\RetrievalScope\ValidatedMode;
use Psr\Log\LoggerInterface;

/**
 * Per-turn setup and logging for the response handler.
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-hermiq-owns-a-feature-flagged-agent-execution-engine
 */
class TurnSetup {

	/**
	 * Constructor.
	 *
	 * @param ToolLoop                     $toolLoop        The governed tool loop.
	 * @param LoggerInterface              $logger          The logger.
	 * @param FeatureProviderResolver|null $featureResolver The AI-feature provider resolver.
	 */
	public function __construct(
		private readonly ToolLoop $toolLoop,
		private readonly LoggerInterface $logger,
		private readonly ?FeatureProviderResolver $featureResolver = null,
	) {
	}//end __construct()

	/**
	 * Log the start of a turn with the size of its inputs.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-hermiq-owns-a-feature-flagged-agent-execution-engine
	 */
	public function logTurnStart(ResponseTurnRun $run): void {
		$this->logger->info(
			message: '[ResponseGenerationHandler] Generating response',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'messageLength' => strlen($run->userMessage),
				'contextLength' => strlen($run->context['text']),
				'historyCount' => count($run->messageHistory),
				'selectedTools' => count($run->selectedTools),
			]
		);
	}//end logTurnStart()

	/**
	 * Get the agent's enabled tool functions, filtered by the selected tools.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-tool-loop-consumes-the-or-tool-registry-facade-only
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `ValidatedMode` is a stateless helper over the
	 *   validated-mode constants (pure functions, no collaborators).
	 */
	public function loadFunctions(ResponseTurnRun $run): void {
		$toolsStartTime = microtime(true);
		// Validated mode (memory-retrieval-scope D3): the turn resolves no tools,
		// so the model cannot fetch anything beyond the validated passages.
		if (ValidatedMode::isOn(agentData: ($run->agent?->getObject() ?? [])) === true) {
			$run->progress->functions = [];
			$run->progress->toolsTime = microtime(true) - $toolsStartTime;
			return;
		}

		$run->progress->functions = $this->toolLoop->listAgentFunctions(agent: $run->agent, selectedTools: $run->selectedTools);
		$run->progress->toolsTime = microtime(true) - $toolsStartTime;
		if (empty($run->progress->functions) === true) {
			return;
		}

		$this->logger->info(
			message: '[ResponseGenerationHandler] Agent has tools enabled',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'toolCount' => count($run->progress->functions),
				'tools' => array_map(static fn (array $function): string => (string)($function['name'] ?? ''), $run->progress->functions),
			]
		);
	}//end loadFunctions()

	/**
	 * Which model saw this case, where, and what it declared about training.
	 * Copied onto the run rather than referenced, so relabelling the provider
	 * later cannot rewrite it. Recorded for every run, with `feature` empty when
	 * the run names none (models-no-training-guarantee).
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-every-run-must-record-the-feature-the-provider-and-the-residency-in-force
	 */
	public function recordProviderDisclosure(ResponseTurnRun $run): void {
		if ($run->trace === null || $this->featureResolver === null) {
			return;
		}

		$run->trace->providerRecord()->recordDisclosure(
			disclosure: $this->featureResolver->disclosureFor(
				featureSlug: (string)$run->progress->aiFeature,
				provider: $run->progress->driver->provider,
				model: $run->progress->driver->model
			)
		);
	}//end recordProviderDisclosure()

	/**
	 * Log the provider and model the turn runs on.
	 *
	 * @param ResponseTurnRun $run The turn.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-hermiq-owns-a-feature-flagged-agent-execution-engine
	 */
	public function logProvider(ResponseTurnRun $run): void {
		$this->logger->info(
			message: '[ResponseGenerationHandler] Using chat provider',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'provider' => $run->progress->driver->provider,
				'model' => $run->progress->driver->model,
				'hasTools' => empty($run->progress->functions) === false,
			]
		);
	}//end logProvider()
}//end class
