<?php

/**
 * Hermiq: switch one agent off and on (agents-switch-off-and-stop).
 *
 * The agent owner, an instance admin or the owner of the agent's organisation
 * may switch an agent. The switch writes `active` with who, when and why onto
 * the agent and one `agent.availability` entry on OpenRegister's audit trail.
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
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Kernel\Contracts\AgentAvailabilityServiceInterface;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Switch an agent, read its state, count its schedules.
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 *
 * @psalm-api Reached through AgentAvailabilityServiceInterface, so psalm sees no caller of its public methods.
 */
class AgentAvailabilityService implements AgentAvailabilityServiceInterface {

	/**
	 * The audit action of a switch.
	 */
	public const AUDIT_ACTION = 'agent.availability';

	/**
	 * Constructor.
	 *
	 * @param AgentRecords $records The agent and its schedules in OpenRegister.
	 * @param AgentAccessService $agentAccess Who may read and modify an agent.
	 * @param IGroupManager $groupManager Instance admin check.
	 * @param OrganisationMapper $organisationMapper Organisation owner check.
	 * @param AuditTrailMapper $auditTrailMapper The audit trail.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly AgentRecords $records,
		private readonly AgentAccessService $agentAccess,
		private readonly IGroupManager $groupManager,
		private readonly OrganisationMapper $organisationMapper,
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Switch an agent off or on.
	 *
	 * @param string $agentId The agent.
	 * @param bool   $active  On (true) or off (false).
	 * @param string $reason  Why; required when switching off.
	 * @param string $actorUid Who switches.
	 *
	 * @return ObjectEntity The stored agent.
	 *
	 * @throws RuntimeException 404 unknown agent, 403 not allowed, 400 no reason.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The switch IS a boolean.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function switchAgent(string $agentId, bool $active, string $reason, string $actorUid): ObjectEntity {
		$agent = $this->agentToSwitch(agentId: $agentId, actorUid: $actorUid);
		$fields = [
			'active' => $active,
			'availabilityChangedBy' => $actorUid,
			'availabilityChangedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c'),
			'availabilityReason' => $this->switchReason(active: $active, reason: $reason),
		];

		return $this->recordSwitch(agent: $agent, change: ['agentId' => $agentId, 'fields' => $fields]);
	}//end switchAgent()

	/**
	 * The agent to switch, once it exists and the actor may modify it.
	 *
	 * @param string $agentId  The agent UUID.
	 * @param string $actorUid The user switching it.
	 *
	 * @return ObjectEntity The agent.
	 *
	 * @throws RuntimeException With code 404 when the agent is not found and 403 when the actor may not switch it.
	 */
	private function agentToSwitch(string $agentId, string $actorUid): ObjectEntity {
		$agent = $this->findAgent(agentId: $agentId);
		if ($agent === null) {
			throw new RuntimeException('Agent not found', 404);
		}

		if ($this->mayModify(agent: $agent, uid: $actorUid) === false) {
			throw new RuntimeException('Only the agent owner or an admin of its organisation may switch it.', 403);
		}

		return $agent;
	}//end agentToSwitch()

	/**
	 * The trimmed reason for a switch, null when empty; switching off needs one.
	 *
	 * @param bool   $active Whether the agent is being switched on.
	 * @param string $reason The reason as given.
	 *
	 * @return string|null
	 *
	 * @throws RuntimeException With code 400 when an agent is switched off without a reason.
	 */
	private function switchReason(bool $active, string $reason): ?string {
		$reason = trim($reason);
		if ($active === false && $reason === '') {
			throw new RuntimeException('Give a reason to switch the agent off.', 400);
		}

		if ($reason === '') {
			return null;
		}

		return $reason;
	}//end switchReason()

	/**
	 * Store the switched agent and write its audit entry.
	 *
	 * @param ObjectEntity         $agent  The agent.
	 * @param array<string, mixed> $change The requested `agentId` and the `fields` to set: the `active` flag and the availability fields.
	 *
	 * @return ObjectEntity The stored agent.
	 */
	private function recordSwitch(ObjectEntity $agent, array $change): ObjectEntity {
		$fields = $change['fields'];
		$stored = $this->records->store(agent: $agent, data: array_merge($agent->getObject(), $fields));
		$this->audit(
			agent: $stored,
			context: [
				'agentId' => $change['agentId'],
				'active' => $fields['active'],
				'changedBy' => $fields['availabilityChangedBy'],
				'changedAt' => $fields['availabilityChangedAt'],
				'reason' => $fields['availabilityReason'],
			]
		);

		return $stored;
	}//end recordSwitch()

	/**
	 * Whether the stored agent is on right now; an unknown agent reads as on
	 * (the run path already refused a missing agent).
	 *
	 * @param string $agentId The agent.
	 *
	 * @return bool True when on.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-a-run-in-progress-stops-when-its-agent-is-switched-off-req-agoff-003
	 */
	public function isOn(string $agentId): bool {
		return (new AgentAvailability())->isOn(agent: $this->findAgent(agentId: $agentId));

	}//end isOn()

	/**
	 * The agent when the user may read it, else null.
	 *
	 * @param string $agentId The agent.
	 * @param string $uid     The user.
	 *
	 * @return ObjectEntity|null The agent.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function readableAgent(string $agentId, string $uid): ?ObjectEntity {
		$agent = $this->findAgent(agentId: $agentId);
		if ($agent === null) {
			return null;
		}

		if ($this->agentAccess->canUserAccessAgent(agent: $agent, userId: $uid) === false
			&& $this->mayModify(agent: $agent, uid: $uid) === false
		) {
			return null;
		}

		return $agent;

	}//end readableAgent()

	/**
	 * Whether a user may switch the agent: its owner, an instance admin, or the
	 * owner of the agent's organisation.
	 *
	 * @param ObjectEntity $agent The agent.
	 * @param string       $uid   The user.
	 *
	 * @return bool True when allowed.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function mayModify(ObjectEntity $agent, string $uid): bool {
		if ($uid === '') {
			return false;
		}

		if ($this->agentAccess->canUserModifyAgent(agent: $agent, userId: $uid) === true) {
			return true;
		}

		return $this->mayAdministerOrganisation(organisation: (string)($agent->getOrganisation() ?? ''), uid: $uid);

	}//end mayModify()

	/**
	 * Whether a user administers an organisation: an instance admin, or its owner.
	 *
	 * @param string $organisation The organisation uuid.
	 * @param string $uid          The user.
	 *
	 * @return bool True when they administer it.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 */
	public function mayAdministerOrganisation(string $organisation, string $uid): bool {
		if ($uid === '') {
			return false;
		}

		if ($this->groupManager->isAdmin($uid) === true) {
			return true;
		}

		return $this->ownsOrganisation(organisation: $organisation, uid: $uid);

	}//end mayAdministerOrganisation()

	/**
	 * The user's active organisation, or an empty string.
	 *
	 * @param string $uid The user.
	 *
	 * @return string The organisation uuid.
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-organisation-admin-sees-every-agent-of-the-organisation-req-agshare-004
	 */
	public function activeOrganisation(string $uid): string {
		try {
			return (string)($this->organisationMapper->getActiveOrganisationWithFallback($uid) ?? '');
		} catch (Throwable $e) {
			return '';
		}

	}//end activeOrganisation()

	/**
	 * How many schedules the agent has, which the delete confirmation names.
	 *
	 * @param string $agentId The agent.
	 *
	 * @return int The count.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-deleting-an-agent-removes-its-schedules-req-agoff-004
	 */
	public function scheduleCount(string $agentId): int {
		return $this->records->scheduleCount(agentId: $agentId);

	}//end scheduleCount()

	/**
	 * Whether the user owns the organisation.
	 *
	 * @param string $organisation The organisation uuid.
	 * @param string $uid          The user.
	 *
	 * @return bool True when they own it.
	 */
	private function ownsOrganisation(string $organisation, string $uid): bool {
		if ($organisation === '') {
			return false;
		}

		try {
			$org = $this->organisationMapper->findByUuid($organisation);
		} catch (Throwable $e) {
			return false;
		}

		return (string)($org->getOwner() ?? '') === $uid;

	}//end ownsOrganisation()

	/**
	 * Load an agent without RBAC; the caller decides who may see it.
	 *
	 * @param string $agentId The agent.
	 *
	 * @return ObjectEntity|null The agent.
	 */
	private function findAgent(string $agentId): ?ObjectEntity {
		return $this->records->agent(agentId: $agentId);

	}//end findAgent()

	/**
	 * Write the switch to the audit trail; a failure is logged, never fatal.
	 *
	 * @param ObjectEntity         $agent   The stored agent.
	 * @param array<string, mixed> $context What changed.
	 *
	 * @return void
	 */
	private function audit(ObjectEntity $agent, array $context): void {
		try {
			$this->auditTrailMapper->recordObjectEvent(
				event: new ObjectAuditEvent(
					object: $agent,
					action: self::AUDIT_ACTION,
					context: $context
				)
			);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq could not record an agent switch: ' . $e->getMessage(), ['exception' => $e]);
		}

	}//end audit()

}//end class
