<?php

/**
 * Hermiq: the agent list in the order a new chat picks from
 * (companion-starts-on-a-plain-assistant).
 *
 * Every app's AI companion starts on the first agent the list returns. This
 * catalog puts the person's own default chat agent first, then the plain
 * Assistant, then the other agents in store order, the Agent builder last.
 * Which agents a page holds, and the total, come unchanged from AgentCatalog.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Agent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use OCA\Hermiq\Kernel\Contracts\AgentCatalogInterface;
use OCA\Hermiq\Repair\SeedAgentBuilder;
use OCA\Hermiq\Repair\SeedPlainAssistant;
use OCA\Hermiq\Service\PersonalPreferences;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Order AgentCatalog's pages for a new chat.
 *
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */
class PreferredAgentsFirst implements AgentCatalogInterface {

	/**
	 * Constructor.
	 *
	 * @param AgentCatalog        $catalog     Which agents the user may see.
	 * @param PersonalPreferences $preferences The user's default chat agent.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function __construct(
		private readonly AgentCatalog $catalog,
		private readonly PersonalPreferences $preferences,
	) {
	}//end __construct()

	/**
	 * One page of AgentCatalog, ordered for a new chat.
	 *
	 * @param string  $uid    The user.
	 * @param integer $limit  Page size.
	 * @param integer $offset Rows to skip.
	 *
	 * @return array{results: array<int, array<string, mixed>>, total: int, limit: int, offset: int}
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function page(string $uid, int $limit, int $offset): array {
		$page = $this->catalog->page(uid: $uid, limit: $limit, offset: $offset);
		$page['results'] = $this->ordered(
			rows: $page['results'],
			preferred: $this->preferences->value(userId: $uid, key: PersonalPreferences::DEFAULT_AGENT)
		);

		return $page;

	}//end page()

	/**
	 * One agent as the user may see it, from AgentCatalog unchanged.
	 *
	 * @param ObjectEntity $agent The agent.
	 * @param string       $uid   The user.
	 *
	 * @return array<string, mixed>|null The row.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function row(ObjectEntity $agent, string $uid): ?array {
		return $this->catalog->row(agent: $agent, uid: $uid);

	}//end row()

	/**
	 * The rows in the order a new chat picks from: the default agent, then the
	 * plain Assistant, then the rest in store order, the Agent builder last.
	 * Only the order changes, never which rows there are.
	 *
	 * @param array<int, array<string, mixed>> $rows      The page's rows, in store order.
	 * @param string                           $preferred The user's default agent id, or ''.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function ordered(array $rows, string $preferred): array {
		$ranked = [];
		foreach (array_values($rows) as $index => $row) {
			$ranked[] = ['rank' => $this->rank(row: $row, preferred: $preferred), 'index' => $index, 'row' => $row];
		}

		usort($ranked, static fn (array $left, array $right): int => [$left['rank'], $left['index']] <=> [$right['rank'], $right['index']]);

		return array_column($ranked, 'row');

	}//end ordered()

	/**
	 * Where a row goes: 0 the default agent, 1 the plain Assistant, 2 any other, 3 the Agent builder.
	 *
	 * @param array<string, mixed> $row       The row.
	 * @param string               $preferred The user's default agent id, or ''.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function rank(array $row, string $preferred): int {
		$ids = [(string)($row['uuid'] ?? ''), (string)($row['id'] ?? '')];
		if ($preferred !== '' && in_array($preferred, $ids, true) === true) {
			return 0;
		}

		return match ((string)($row['name'] ?? '')) {
			SeedPlainAssistant::AGENT_NAME => 1,
			SeedAgentBuilder::AGENT_NAME => 3,
			default => 2,
		};

	}//end rank()
}//end class
