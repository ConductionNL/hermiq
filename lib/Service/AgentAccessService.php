<?php

/**
 * Hermiq AgentAccessService.
 *
 * The ONE home for hermiq's per-agent authorization predicate (ADR-005 Rule 3 /
 * OWASP A01:2021). Every `#[NoAdminRequired]` route that takes a caller-supplied
 * agent id off the URL resolves the agent through this service and treats a
 * refusal as a 404 — never a 403 — so a non-owner cannot even confirm that a
 * private agent exists.
 *
 * The predicate itself is NOT new: it is lifted verbatim from
 * `AgentsController::canUserAccessAgent()` / `::canUserModifyAgent()`, which
 * mirror OpenRegister's `AgentMapper::canUserAccessAgent()` /
 * `::canUserModifyAgent()`. It lived as a PRIVATE method duplicated across four
 * controllers (`AgentsController`, `AgentVersionController`,
 * `ChatStreamController`, `ToolOversightController`), which is precisely why the
 * memory, skill-install, agent-template and run-on-object surfaces could ship
 * without it: there was nothing shared to call. Extracting it means the next
 * endpoint has a collaborator to inject rather than a body to re-type.
 *
 * The four private copies (`AgentsController`, `AgentVersionController`,
 * `ChatStreamController`, `ToolOversightController`) now call this service, so
 * the predicate has one body and a change to it (such as the `groups` check,
 * hermiq#951) reaches every route at once
 * (agents-sharing-and-catalog-columns, design D2).
 *
 * The same predicate is declared on the `Agent` schema's `read` rule in
 * `hermiq_register.json` (hermiq#976), so OpenRegister's object API answers an
 * agent read the way this service does: non-private, owner, invited user, or a
 * member of one of the agent's groups. This service stays the check on
 * hermiq's own routes; the register rule is the check on OpenRegister's.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/agent-versioning/spec.md#requirement-list-an-agents-version-history
 * @spec openspec/specs/agent-memory/spec.md#requirement-per-tenant-memory-scoping
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Per-agent read/modify authorization, shared by every agent-scoped route.
 *
 * @spec openspec/specs/agent-versioning/spec.md#requirement-list-an-agents-version-history
 * @spec openspec/specs/agent-memory/spec.md#requirement-per-tenant-memory-scoping
 */
class AgentAccessService implements AgentAccessServiceInterface {

	/**
	 * OpenRegister register slug hermiq's objects live in.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for agent objects.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read path.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param IGroupManager $groupManager Group membership, for an agent shared with groups.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
		private readonly IGroupManager $groupManager,
	) {
	}//end __construct()

	/**
	 * Whether the user may READ an agent: non-private agents are open to the
	 * organisation (multitenancy already scoped the read), private agents only
	 * to their owner, an explicitly invited user, or a member of one of the
	 * groups in the agent's `groups` (hermiq#951).
	 *
	 * @param ObjectEntity $agent Agent object.
	 * @param string $userId Nextcloud user id.
	 *
	 * @return bool True when the user may access the agent.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-list-an-agents-version-history
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-group-sharing-is-enforced-wherever-an-agent-is-read-or-run-req-agshare-002
	 */
	public function canUserAccessAgent(ObjectEntity $agent, string $userId): bool {
		if ($userId === '') {
			return false;
		}

		$data = $agent->getObject();

		// Non-private agents are accessible to all users in the organisation; the owner always has access.
		if (self::isPrivate(data: $data) === false || $agent->getOwner() === $userId) {
			return true;
		}

		if (self::isInvited(data: $data, userId: $userId) === true) {
			return true;
		}

		return $this->isInAnyGroup(userId: $userId, groups: ($data['groups'] ?? []));
	}//end canUserAccessAgent()

	/**
	 * Whether an agent is private: only an explicit, non-false isPrivate makes it so.
	 *
	 * @param array<string, mixed> $data The agent object.
	 *
	 * @return bool True for a private agent.
	 */
	private static function isPrivate(array $data): bool {
		$isPrivate = ($data['isPrivate'] ?? null);
		return ($isPrivate !== false && $isPrivate !== null);
	}//end isPrivate()

	/**
	 * Whether the user is on the agent's invited list.
	 *
	 * @param array<string, mixed> $data   The agent object.
	 * @param string               $userId The user.
	 *
	 * @return bool True when invited.
	 */
	private static function isInvited(array $data, string $userId): bool {
		$invitedUsers = ($data['invitedUsers'] ?? []);
		return (is_array($invitedUsers) === true && in_array($userId, $invitedUsers, true) === true);
	}//end isInvited()

	/**
	 * Whether the user is a member of any group the agent is shared with.
	 *
	 * @param string $userId Nextcloud user id.
	 * @param mixed $groups The agent's `groups` value, a list of group ids.
	 *
	 * @return bool True when the user is in at least one of the groups.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-group-sharing-is-enforced-wherever-an-agent-is-read-or-run-req-agshare-002
	 */
	private function isInAnyGroup(string $userId, mixed $groups): bool {
		if (is_array($groups) === false) {
			return false;
		}

		foreach ($groups as $groupId) {
			if ($this->isMember(userId: $userId, groupId: $groupId) === true) {
				return true;
			}
		}

		return false;
	}//end isInAnyGroup()

	/**
	 * Whether the user is in one usable (non-empty string) group id.
	 *
	 * @param string $userId  The user id.
	 * @param mixed  $groupId A stored group id.
	 *
	 * @return bool
	 */
	private function isMember(string $userId, mixed $groupId): bool {
		return is_string($groupId) === true && $groupId !== '' && $this->groupManager->isInGroup($userId, $groupId) === true;
	}//end isMember()

	/**
	 * Whether the user may MODIFY an agent or the per-agent state hanging off it
	 * (memory, profiles, skill installs): owner-only, mirroring OR's
	 * `AgentMapper::canUserModifyAgent()`.
	 *
	 * Read access is deliberately NOT enough here. An agent's memory entries and
	 * its installed skills are folded into the system-prompt preamble of every
	 * subsequent run (`Engine::assembleSkillsForRun()`), so a write to them is a
	 * durable instruction to somebody else's agent, not a note on a shared board.
	 *
	 * @param ObjectEntity $agent Agent object.
	 * @param string $userId Nextcloud user id.
	 *
	 * @return bool True when the user may modify the agent.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-per-tenant-memory-scoping
	 */
	public function canUserModifyAgent(ObjectEntity $agent, string $userId): bool {
		return $agent->getOwner() === $userId && $userId !== '';
	}//end canUserModifyAgent()

	/**
	 * Load an agent only when it exists AND the requesting user may READ it —
	 * null either way, so a non-owner cannot confirm a private agent exists.
	 *
	 * @param string $agentId The Agent UUID.
	 * @param string $userId The requesting user's UID.
	 *
	 * @return ObjectEntity|null The accessible agent, or null.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-list-an-agents-version-history
	 */
	public function loadAccessibleAgent(string $agentId, string $userId): ?ObjectEntity {
		$agent = $this->findAgent(agentId: $agentId);
		if ($agent === null) {
			return null;
		}

		if ($this->canUserAccessAgent(agent: $agent, userId: $userId) === false) {
			return null;
		}

		return $agent;
	}//end loadAccessibleAgent()

	/**
	 * Load an agent only when it exists AND the requesting user may MODIFY it
	 * (owner-only) — null either way, same non-disclosure rule as
	 * `loadAccessibleAgent()`.
	 *
	 * @param string $agentId The Agent UUID.
	 * @param string $userId The requesting user's UID.
	 *
	 * @return ObjectEntity|null The modifiable agent, or null.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-per-tenant-memory-scoping
	 */
	public function loadModifiableAgent(string $agentId, string $userId): ?ObjectEntity {
		$agent = $this->findAgent(agentId: $agentId);
		if ($agent === null) {
			return null;
		}

		if ($this->canUserModifyAgent(agent: $agent, userId: $userId) === false) {
			return null;
		}

		return $agent;
	}//end loadModifiableAgent()

	/**
	 * Resolve the agent object, translating a lookup failure into null.
	 *
	 * `ObjectService::find()` documents `@throws Exception If the object is not
	 * found`, and callers invoke the guard OUTSIDE their own try block — an
	 * unhandled throw would escape to the dispatcher as a framework 500 with a
	 * stack trace on a `#[NoAdminRequired]` route (gate-49). An agent that
	 * cannot be loaded is, to a caller, not accessible.
	 *
	 * @param string $agentId The Agent UUID.
	 *
	 * @return ObjectEntity|null The agent, or null when absent/unreadable.
	 */
	private function findAgent(string $agentId): ?ObjectEntity {
		if (trim($agentId) === '') {
			return null;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq agent lookup failed for ' . $agentId . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		if (($agent instanceof ObjectEntity) === false) {
			return null;
		}

		return $agent;
	}//end findAgent()
}//end class
