<?php

/**
 * Hermiq DraftEvalRunner
 *
 * Runs the paired draft-vs-active eval of a consolidation draft and shapes the
 * draft's `evalEvidence`. Split out of SkillConsolidationService along its
 * responsibilities: the eval runner and the agent lookup it needs live here.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\SkillConsolidation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\SkillConsolidation;

use OCA\Hermiq\Service\EvalRunService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Db\Agent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the paired draft-vs-active eval of a consolidation draft.
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
 */
class DraftEvalRunner {

	/**
	 * Constructor.
	 *
	 * @param EvalRunService $evalRunService Paired draft-vs-active comparison (skill-evals seam).
	 * @param AgentMapper $agentMapper Resolves the eval agent for the paired comparison.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly EvalRunService $evalRunService,
		private readonly AgentMapper $agentMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Run the paired draft-vs-active comparison and shape the draft's `evalEvidence`.
	 * Returns null when the comparison could not produce evidence (no resolvable
	 * agent, gates blocked, infra failure) — fail closed, the draft stays `proposed`.
	 *
	 * @param ObjectEntity $dataset The linked EvalDataset.
	 * @param DraftEvalSubject $subject The skill and draft content an eval runs against.
	 *
	 * @return array<string, mixed>|null The `evalEvidence` map, or null.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 */
	public function run(ObjectEntity $dataset, DraftEvalSubject $subject): ?array {
		$skill = $subject->skill;
		$agent = $this->resolveEvalAgent(skill: $skill);
		if ($agent === null) {
			$this->logger->info(
				sprintf(
					'Hermiq consolidation: no resolvable agent for skill %s — eval evidence unavailable, draft stays proposed.',
					(string)$skill->getUuid()
				)
			);
			return null;
		}

		$outcome = $this->comparison(dataset: $dataset, agent: $agent, subject: $subject);
		if ($outcome === null || (string)$outcome['status'] !== 'draft-comparison') {
			// Blocked (kill-switch/budget) or failed — gates are evidence, never
			// bypassed: no advancement without a real measurement.
			return null;
		}

		return $this->evidenceOf(dataset: $dataset, outcome: $outcome);
	}//end run()

	/**
	 * Run the paired comparison, or null (logged) when it throws.
	 *
	 * @param ObjectEntity     $dataset The linked EvalDataset.
	 * @param Agent            $agent   The agent the comparison executes as.
	 * @param DraftEvalSubject $subject The skill and draft content an eval runs against.
	 *
	 * @return array<string, mixed>|null The comparison outcome, or null.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 */
	private function comparison(ObjectEntity $dataset, Agent $agent, DraftEvalSubject $subject): ?array {
		try {
			$outcome = $this->evalRunService->runDraftComparison(
				dataset: $dataset,
				agent: $agent,
				skillId: (string)$subject->skill->getUuid(),
				draftContent: [
					'name' => (string)($subject->skill->getObject()['name'] ?? ''),
					'description' => (string)($subject->skill->getObject()['description'] ?? ''),
					'body' => (string)($subject->data['proposedBody'] ?? ''),
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq consolidation: paired draft eval failed for skill %s: %s',
					(string)$subject->skill->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
			return null;
		}//end try

		return $outcome;
	}//end comparison()

	/**
	 * Shape a draft-comparison outcome as the draft's `evalEvidence`.
	 *
	 * @param ObjectEntity         $dataset The linked EvalDataset.
	 * @param array<string, mixed> $outcome The `draft-comparison` outcome.
	 *
	 * @return array<string, mixed> The `evalEvidence` map.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 */
	private function evidenceOf(ObjectEntity $dataset, array $outcome): array {
		return [
			'datasetId' => (string)$dataset->getUuid(),
			'draftPassRate' => (float)$outcome['draftPassRate'],
			'activePassRate' => (float)$outcome['activePassRate'],
			'delta' => ((float)$outcome['draftPassRate'] - (float)$outcome['activePassRate']),
			'draftEvalRunId' => (string)$outcome['evalRunId'],
			'activeEvalRunId' => (string)$outcome['evalRunId'],
		];
	}//end evidenceOf()

	/**
	 * Resolve the agent the paired comparison executes as: the first of the skill's
	 * `installedOn` agents that resolves. Null when none does (eval unavailable).
	 *
	 * @param ObjectEntity $skill The skill.
	 *
	 * @return Agent|null The agent, or null.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 */
	private function resolveEvalAgent(ObjectEntity $skill): ?Agent {
		$installed = ($skill->getObject()['installedOn'] ?? []);
		if (is_array($installed) === false) {
			return null;
		}

		foreach ($installed as $agentId) {
			$agent = $this->findAgent(agentId: $agentId);
			if ($agent !== null) {
				return $agent;
			}
		}

		return null;
	}//end resolveEvalAgent()

	/**
	 * The agent for an `installedOn` entry, or null when the entry is not a uuid or does not resolve.
	 *
	 * @param mixed $agentId The raw `installedOn` entry.
	 *
	 * @return Agent|null The agent, or null.
	 */
	private function findAgent(mixed $agentId): ?Agent {
		if (is_string($agentId) === false || $agentId === '') {
			return null;
		}

		try {
			return $this->agentMapper->findByUuid($agentId);
		} catch (Throwable $e) {
			return null;
		}
	}//end findAgent()
}//end class
