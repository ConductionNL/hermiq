<?php

/**
 * Hermiq: which answer cache entries on a page of results belong to one agent.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\AnswerCache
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
 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\AnswerCache;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Picks the uuids of one agent's entries out of a page read from OpenRegister.
 *
 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-6
 */
final class AgentEntryIds {

	/**
	 * The uuids of the entries on one page that belong to the agent.
	 *
	 * @param array<int|string, mixed> $page    The page read.
	 * @param string                   $agentId The agent's UUID.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-similar-questions-match-only-through-openregisters-vector-facade-req-acache-003
	 */
	public function onPage(array $page, string $agentId): array {
		$ids = [];
		foreach ($page as $entry) {
			if ($entry instanceof ObjectEntity === true && (string)(($entry->getObject())['agentId'] ?? '') === $agentId) {
				$ids[] = (string)$entry->getUuid();
			}
		}

		return $ids;
	}//end onPage()
}//end class
