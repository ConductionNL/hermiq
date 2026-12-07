<?php

/**
 * Hermiq: the agent list with owner, sharing and status (agents-sharing-and-catalog-columns).
 *
 * A user's page reads through the Agent schema's read rule, so OpenRegister
 * filters inside the query and paging and the total count only the agents the
 * user may use; AgentAccessService's predicate is applied again to every row.
 * An organisation admin (an instance admin, or the owner of their active
 * organisation) reads every agent of the organisation; a row they could not
 * otherwise use says why they see it and carries no prompt and no tools.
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
 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use OCA\Hermiq\Kernel\Contracts\AgentCatalogInterface;
use OCA\Hermiq\Repair\SeedAgentBuilder;
use OCA\Hermiq\Repair\SeedPlainAssistant;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\PersonalPreferences;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserManager;

/**
 * List and show agents by who asks.
 *
 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
 */
class AgentCatalog implements AgentCatalogInterface {

	/**
	 * Why an organisation admin sees an agent they could not otherwise use.
	 */
	public const ADMIN_REASON = 'organisation admin';

	/**
	 * The fields an organisation admin sees of an agent they could not otherwise use.
	 */
	private const REDUCED_FIELDS = ['name', 'description', 'icon', 'active', 'availabilityReason', 'isPrivate'];

	/**
	 * Register slug.
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Agent schema slug.
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService            $objectService OpenRegister objects.
	 * @param AgentAccessService       $agentAccess   The one per-agent read predicate.
	 * @param AgentAvailabilityService $availability  The organisation admin check.
	 * @param IUserManager             $userManager   Owner display names.
	 * @param PersonalPreferences      $preferences   The caller's default chat agent.
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly AgentAccessService $agentAccess,
		private readonly AgentAvailabilityService $availability,
		private readonly IUserManager $userManager,
		private readonly PersonalPreferences $preferences,
	) {
	}//end __construct()

	/**
	 * One page of the agents the user may see.
	 *
	 * @param string  $uid    The user.
	 * @param integer $limit  Page size.
	 * @param integer $offset Rows to skip.
	 *
	 * @return array{results: array<int, array<string, mixed>>, total: int, limit: int, offset: int}
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function page(string $uid, int $limit, int $offset): array {
		$viewer = new CatalogViewer(uid: $uid, asAdmin: $this->administers(uid: $uid));
		$found = $this->objectService->setRegister(self::REGISTER_SLUG)->setSchema(self::AGENT_SCHEMA)
			->searchObjectsPaginated(
				query: ['_limit' => $limit, '_offset' => $offset],
				_rbac: ($viewer->asAdmin === false)
			);

		$rows = $this->ordered(
			rows: $this->rowsOf(results: ($found['results'] ?? []), viewer: $viewer),
			preferred: $this->preferences->value(userId: $uid, key: PersonalPreferences::DEFAULT_AGENT)
		);

		return [
			'results' => $rows,
			'total' => (int)($found['total'] ?? count($rows)),
			'limit' => $limit,
			'offset' => $offset,
		];

	}//end page()

	/**
	 * One agent as the user may see it: the full row, the reduced row for an
	 * organisation admin, or null (a 404 to the caller).
	 *
	 * @param ObjectEntity $agent The agent.
	 * @param string       $uid   The user.
	 *
	 * @return array<string, mixed>|null The row.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 */
	public function row(ObjectEntity $agent, string $uid): ?array {
		if ($this->agentAccess->canUserAccessAgent(agent: $agent, userId: $uid) === true) {
			return $this->shape(agent: $agent, viewer: new CatalogViewer(uid: $uid, asAdmin: false));
		}

		if ($this->availability->mayAdministerOrganisation(organisation: (string)($agent->getOrganisation() ?? ''), uid: $uid) === false) {
			return null;
		}

		return $this->shape(agent: $agent, viewer: new CatalogViewer(uid: $uid, asAdmin: true));

	}//end row()

	/**
	 * Who can use the agent, read from the three stored fields.
	 *
	 * @param array<string, mixed> $data The agent payload.
	 *
	 * @return string `only-me`, `people-and-groups` or `organisation`.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-agent-owner-decides-who-can-use-the-agent-req-agshare-001
	 */
	public function sharing(array $data): string {
		if (($data['isPrivate'] ?? null) !== true) {
			return 'organisation';
		}

		$people = ($data['invitedUsers'] ?? []);
		$groups = ($data['groups'] ?? []);
		if ((is_array($people) === true && $people !== []) || (is_array($groups) === true && $groups !== [])) {
			return 'people-and-groups';
		}

		return 'only-me';

	}//end sharing()

	/**
	 * The rows in the order a new chat picks from: the caller's default agent,
	 * then the plain Assistant, then the rest in store order, the Agent builder
	 * last. Only the order changes, never which rows there are.
	 *
	 * @param array<int, array<string, mixed>> $rows      The page's rows, in store order.
	 * @param string                           $preferred The caller's default agent id, or ''.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	public function ordered(array $rows, string $preferred): array {
		$ranked = [];
		foreach (array_values($rows) as $index => $row) {
			$ranked[] = [$this->rank(row: $row, preferred: $preferred), $index, $row];
		}

		usort($ranked, static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);

		return array_map(static fn (array $entry): array => $entry[2], $ranked);

	}//end ordered()

	/**
	 * Where a row goes: 0 the caller's default, 1 the plain Assistant, 2 any other, 3 the Agent builder.
	 *
	 * @param array<string, mixed> $row       The row.
	 * @param string               $preferred The caller's default agent id, or ''.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/companion-starts-on-a-plain-assistant/specs/agent-management-ui/spec.md#requirement-the-companion-starts-on-the-persons-default-or-a-plain-assistant-req-agdefault-001
	 */
	private function rank(array $row, string $preferred): int {
		if ($preferred !== '' && in_array($preferred, [(string)($row['uuid'] ?? ''), (string)($row['id'] ?? '')], true) === true) {
			return 0;
		}

		$name = (string)($row['name'] ?? '');
		if ($name === SeedPlainAssistant::AGENT_NAME) {
			return 1;
		}

		if ($name === SeedAgentBuilder::AGENT_NAME) {
			return 3;
		}

		return 2;

	}//end rank()

	/**
	 * Whether the user administers their active organisation.
	 *
	 * @param string $uid The user.
	 *
	 * @return bool True when they do.
	 */
	private function administers(string $uid): bool {
		$organisation = $this->availability->activeOrganisation(uid: $uid);
		if ($organisation === '') {
			return false;
		}

		return $this->availability->mayAdministerOrganisation(organisation: $organisation, uid: $uid);

	}//end administers()

	/**
	 * The rows of one result page the viewer may see, in page order; a non-object entry is skipped.
	 *
	 * @param array<int, mixed> $results The search results.
	 * @param CatalogViewer     $viewer  Who reads, and whether as organisation admin.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
	 */
	private function rowsOf(array $results, CatalogViewer $viewer): array {
		$rows = [];
		foreach ($results as $agent) {
			if (($agent instanceof ObjectEntity) === false) {
				continue;
			}

			$row = $this->shape(agent: $agent, viewer: $viewer);
			if ($row !== null) {
				$rows[] = $row;
			}
		}

		return $rows;

	}//end rowsOf()

	/**
	 * The row for one agent, or null when the user may not see it.
	 *
	 * @param ObjectEntity  $agent  The agent.
	 * @param CatalogViewer $viewer Who reads, and whether as organisation admin.
	 *
	 * @return array<string, mixed>|null The row.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
	 */
	private function shape(ObjectEntity $agent, CatalogViewer $viewer): ?array {
		$data = $agent->getObject();
		$usable = $this->agentAccess->canUserAccessAgent(agent: $agent, userId: $viewer->uid);
		if ($usable === false && $viewer->asAdmin === false) {
			return null;
		}

		return array_merge($this->shownFields(data: $data, usable: $usable), $this->catalogFields(agent: $agent, data: $data));

	}//end shape()

	/**
	 * The agent's own fields: all of them when usable, otherwise the reduced set with the reason.
	 *
	 * @param array<string, mixed> $data   The agent payload.
	 * @param bool                 $usable Whether the reader may use the agent.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
	 */
	private function shownFields(array $data, bool $usable): array {
		if ($usable === true) {
			return $data;
		}

		$row = array_intersect_key($data, array_flip(self::REDUCED_FIELDS));
		$row['visibleBecause'] = self::ADMIN_REASON;

		return $row;

	}//end shownFields()

	/**
	 * The catalog columns every row carries: identity, owner, organisation, sharing, status and dates.
	 *
	 * @param ObjectEntity         $agent The agent.
	 * @param array<string, mixed> $data  The agent payload.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-the-agent-catalog-shows-owner-sharing-and-status-req-agshare-003
	 */
	private function catalogFields(ObjectEntity $agent, array $data): array {
		$owner = (string)($agent->getOwner() ?? '');

		return [
			'id' => $agent->getUuid(),
			'uuid' => $agent->getUuid(),
			'owner' => $owner,
			'ownerDisplayName' => ($this->userManager->getDisplayName($owner) ?? $owner),
			'organisation' => $agent->getOrganisation(),
			'sharing' => $this->sharing(data: $data),
			'active' => (($data['active'] ?? true) !== false),
			'created' => $agent->getCreated()?->format('c'),
			'updated' => $agent->getUpdated()?->format('c'),
		];

	}//end catalogFields()

}//end class
