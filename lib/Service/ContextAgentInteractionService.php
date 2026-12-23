<?php

/**
 * Hermiq ContextAgent interaction service.
 *
 * The engine behind Hermiq's `core:contextagent:interaction` TaskProcessing provider
 * (SPECTR-NEXTCLOUD-PLAN.md §8 move 3, the flagship): it puts Hermiq's governed
 * agents behind Nextcloud Assistant's agent-chat surface. NC's ContextAgent shape —
 * `input` + `confirmation` (0/1) + `conversation_token` → `output` + new token +
 * `actions` JSON — maps 1:1 onto Hermiq's governance primitives:
 *
 *   - conversation_token ↔ a Hermiq `Conversation` OR object (create on first turn,
 *     reuse thereafter);
 *   - confirmation (0/1) ↔ a Hermiq approval-gate decision (deny / approve) on the
 *     user's pending Approval for this agent;
 *   - actions JSON ↔ the per-agent tool allowlist (`Agent.tools`) — the governance
 *     disclosure of what the agent may do;
 *   - plus the org kill-switch halts the interaction before the agent runs.
 *
 * NC ships a stock `context_agent` ExApp (LangChain/LangGraph) as the OTHER provider
 * for this task type; Hermiq registers as the ALTERNATIVE (admin picks the preferred
 * provider per task type). Hermiq's differentiator is governance — approval gate,
 * kill-switch, per-agent capability profile, redacted audit.
 *
 * DEFERRED (single-turn scope; see openspec/changes/archive/2026-11-20-contextagent-provider/design.md):
 * the stateful multi-turn "propose actions → pause → confirm → resume the exact tool
 * execution" loop. This pass runs one governed turn per interaction (Hermiq's engine
 * executes its own allowlist-gated tool loop inline), surfaces the allowlist in
 * `actions`, and maps a supplied `confirmation` onto approve/deny of the user's
 * pending Approval for the agent — it does NOT yet pause a turn awaiting confirmation.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ApprovalServiceInterface;
use OCA\Hermiq\Kernel\Contracts\ContextAgentInteractionServiceInterface;
use OCA\Hermiq\Service\Approval\ApprovalInbox;
use OCA\Hermiq\Service\ContextAgent\ConfirmationActor;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\EngineTurnRequest;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\TaskProcessing\Exception\ProcessingException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one governed ContextAgent interaction turn.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The interaction seam intentionally
 * ties together conversation storage, the engine, the approval gate, the kill-switch
 * and the audit write — that governance composition IS the feature.
 *
 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-1
 */
class ContextAgentInteractionService implements ContextAgentInteractionServiceInterface {
	/**
	 * OpenRegister register slug holding Hermiq agent-engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for agent objects.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * How many active agents the fallback looks through for one the user may use.
	 *
	 * @var int
	 */
	private const FALLBACK_AGENT_PAGE = 50;

	/**
	 * IAppConfig key naming the agent that serves ContextAgent interactions.
	 *
	 * @var string
	 */
	private const AGENT_CONFIG_KEY = 'contextagent_agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OR object read/write.
	 * @param Engine $engine Hermiq agent engine (runs the turn).
	 * @param ApprovalServiceInterface $approvalService Approval-gate decisions (confirmation mapping).
	 * @param TenantKillSwitch $tenantKillSwitch Kill-switch source (isOrganisationEngaged).
	 * @param AuditTrailMapper $auditTrailMapper Redacted per-interaction audit write-path.
	 * @param RedactionService $redactionService Masks secrets/PII before the audit write.
	 * @param IAppConfig $appConfig Reads the configured ContextAgent agent id.
	 * @param LoggerInterface $logger Logger.
	 * @param AgentVersionService $agentVersionService Resolves the serving agent's current version
	 *                                                 identifier, pinned onto the interaction audit
	 *                                                 context (agent-versioning).
	 * @param AgentAccessService $agentAccess Decides whether the task user may use a fallback agent.
	 * @param ApprovalInbox $approvalInbox The approvals routed to the task user.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI: each parameter is a
	 *   distinct injected collaborator, not a logic-bearing argument list.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly Engine $engine,
		private readonly ApprovalServiceInterface $approvalService,
		private readonly TenantKillSwitch $tenantKillSwitch,
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly RedactionService $redactionService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly AgentVersionService $agentVersionService,
		private readonly AgentAccessService $agentAccess,
		private readonly ApprovalInbox $approvalInbox,
	) {
	}//end __construct()

	/**
	 * Run one ContextAgent interaction turn.
	 *
	 * @param string|null $userId The task creator (owns the conversation; required).
	 * @param string $input The chat message.
	 * @param int|null $confirmation The client's confirmation of previously-requested
	 *                               actions: 1 to confirm, 0 to deny, null when not
	 *                               answering a prior request.
	 * @param string $conversationToken The conversation token (a Hermiq Conversation UUID);
	 *                                  empty to start a new conversation.
	 *
	 * @return array{output: string, conversation_token: string, actions: string} The
	 *                                                                            ContextAgent output shape (reply, the new token, and the agent's action
	 *                                                                            allowlist as JSON).
	 *
	 * @throws ProcessingException When there is no user context, no available agent, the
	 *                             org kill-switch is engaged, or the turn fails.
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function interact(?string $userId, string $input, ?int $confirmation, string $conversationToken): array {
		if ($userId === null || $userId === '') {
			throw new ProcessingException('Hermiq ContextAgent requires a user context.');
		}

		if (trim($input) === '') {
			throw new ProcessingException('Hermiq ContextAgent requires a non-empty message.');
		}

		$agent = $this->runnableAgent(userId: $userId);
		$agentId = (string)$agent->getUuid();
		$conversation = $this->resolveConversation(conversationToken: $conversationToken, userId: $userId, agentId: $agentId);

		// Confirmation (0/1) → approval-gate decision on the user's pending Approval
		// for this agent. A no-op when confirmation is absent or no such approval
		// exists (the common single-turn case).
		$confirmationOutcome = $this->applyConfirmation(
			confirmation: $confirmation,
			actor: new ConfirmationActor(userId: $userId, agentId: $agentId)
		);

		$result = $this->runTurn(conversation: $conversation, turn: ['userId' => $userId, 'agentId' => $agentId, 'input' => $input]);
		$this->audit(object: $conversation, status: 'ok', summary: $confirmationOutcome, agentId: $agentId);

		return [
			'output' => (string)$result['message'],
			'conversation_token' => (string)$conversation->getUuid(),
			'actions' => $this->buildActions(agent: $agent),
		];
	}//end interact()

	/**
	 * The agent to run the turn with, once the organisation's kill-switch is known
	 * to be off.
	 *
	 * @param string $userId The task user.
	 *
	 * @return ObjectEntity The agent.
	 *
	 * @throws ProcessingException When no agent is available or the kill-switch is engaged.
	 */
	private function runnableAgent(string $userId): ObjectEntity {
		$agent = $this->resolveAgent(userId: $userId);
		if ($agent === null) {
			throw new ProcessingException(
				'No Hermiq agent is available to you for ContextAgent. An administrator can name one for every user in the `contextagent_agent` app setting.'
			);
		}

		// GATE — org kill-switch (EU-AI-Act Art. 14 / governance differentiator).
		if ($this->tenantKillSwitch->isOrganisationEngaged(organisation: (string)($agent->getOrganisation() ?? '')) === true) {
			$this->audit(object: $agent, status: 'skipped_killswitch', summary: '', agentId: (string)$agent->getUuid());
			throw new ProcessingException('Hermiq kill-switch is engaged for this organisation; the agent will not run.');
		}

		return $agent;
	}//end runnableAgent()

	/**
	 * Run one governed turn through Hermiq's engine (its own allowlist-gated tool
	 * loop executes inline). A failed turn is audited and logged.
	 *
	 * @param ObjectEntity                                          $conversation The conversation.
	 * @param array{userId: string, agentId: string, input: string} $turn         Who runs which message.
	 *
	 * @return array<string, mixed> The engine's result.
	 *
	 * @throws ProcessingException When the engine turn fails.
	 */
	private function runTurn(ObjectEntity $conversation, array $turn): array {
		$conversationId = (string)$conversation->getUuid();
		try {
			$request = new EngineTurnRequest(conversationId: $conversationId, userId: $turn['userId'], userMessage: $turn['input']);
			return $this->engine->processMessage(request: $request);
		} catch (Throwable $e) {
			$this->audit(object: $conversation, status: 'error', summary: $e->getMessage(), agentId: $turn['agentId']);
			$this->logger->warning(
				message: '[ContextAgentInteractionService] Engine turn failed',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			throw new ProcessingException('Hermiq ContextAgent turn failed: ' . $e->getMessage(), 0, $e);
		}
	}//end runTurn()

	/**
	 * Resolve the agent that serves ContextAgent interactions: the configured
	 * `contextagent_agent` UUID when set and resolvable, otherwise the first active
	 * agent in the hermiq register that the task user may use.
	 *
	 * @param string $userId The task user.
	 *
	 * @return ObjectEntity|null The agent, or null when none is available.
	 */
	private function resolveAgent(string $userId): ?ObjectEntity {
		return $this->configuredAgent() ?? $this->firstAccessibleAgent(userId: $userId);
	}//end resolveAgent()

	/**
	 * The agent named in app configuration, or null when none is named or it cannot be found.
	 *
	 * @return ObjectEntity|null The agent.
	 */
	private function configuredAgent(): ObjectEntity|null {
		$configured = $this->appConfig->getValueString(AppIdentity::APP_ID, self::AGENT_CONFIG_KEY, '');
		if ($configured === '') {
			return null;
		}

		// _rbac false: this agent was named in app configuration for every user,
		// and new agents are private by default, so the Agent read rule
		// (hermiq#976) would hide it from everyone but its owner. The fallback
		// stays under the caller's own read rule.
		$agent = $this->objectService->find(
			id: $configured,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
			_rbac: false
		);

		if ($agent instanceof ObjectEntity) {
			return $agent;
		}

		return null;
	}//end configuredAgent()

	/**
	 * The first active agent the task user may use, or null.
	 *
	 * The fallback is decided by AgentAccessService::canUserAccessAgent(), not by
	 * the read rule alone (REQ-AGSHARE-002): a task usually runs in the background
	 * without a user session, so there is no caller for the read rule to apply
	 * to, and the session saved below binds this agent to the task user.
	 *
	 * @param string $userId The task user.
	 *
	 * @return ObjectEntity|null The agent.
	 */
	private function firstAccessibleAgent(string $userId): ObjectEntity|null {
		$agents = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::AGENT_SCHEMA)
			->findAll(config: ['filters' => ['active' => true], 'limit' => self::FALLBACK_AGENT_PAGE]);

		foreach ($agents as $agent) {
			if ($agent instanceof ObjectEntity
				&& $this->agentAccess->canUserAccessAgent(agent: $agent, userId: $userId) === true
			) {
				return $agent;
			}
		}

		return null;
	}//end firstAccessibleAgent()

	/**
	 * Resolve the conversation for this interaction: reuse the token's conversation
	 * when it exists and belongs to the user, otherwise create a fresh one bound to
	 * the user + agent.
	 *
	 * @param string $conversationToken The incoming token (a Conversation UUID or empty).
	 * @param string $userId The owning user.
	 * @param string $agentId The serving agent UUID.
	 *
	 * @return ObjectEntity The resolved (existing or newly-created) Conversation.
	 */
	private function resolveConversation(string $conversationToken, string $userId, string $agentId): ObjectEntity {
		// Nextcloud Assistant sends `{}` as the token of a first turn (the context_agent
		// convention), and OpenRegister's find() throws for an id it does not know
		// instead of answering null. Both mean "no conversation yet": start one.
		$existing = null;
		if ($conversationToken !== '' && $conversationToken !== '{}') {
			try {
				$existing = $this->objectService->find(
					id: $conversationToken,
					options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
				);
			} catch (DoesNotExistException) {
				$existing = null;
			}

			if ($existing instanceof ObjectEntity
				&& (string)($existing->getObject()['userId'] ?? '') === $userId
			) {
				return $existing;
			}
		}

		// 🔑 WHO MAY START A SESSION IS DECIDED HERE, NOT IN THE REGISTER (hermiq#1088).
		// The Session schema lists no `create`, on purpose (hermiq#319,
		// PrivateSchemaReadRulesTest::testWriteActionsStayOmitted), so the default
		// `_rbac: true` save refuses every non-admin, and everyone when the task runs
		// without a user session. The guard is interact(): the task has a user, and
		// the agent is either the one an administrator named for every user
		// (`contextagent_agent`, design.md) or a fallback the user may use
		// (resolveAgent()). `userId` is always the task user.
		return $this->objectService->saveObject(
			object: [
				'userId' => $userId,
				'agentId' => $agentId,
				'title' => 'Assistant agent chat',
				'metadata' => ['source' => 'contextagent'],
			],
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)),
			_rbac: false
		);

	}//end resolveConversation()

	/**
	 * Map a supplied confirmation (0/1) onto an approval-gate decision on the user's
	 * pending Approval for this agent, when one exists. Returns a short human-readable
	 * summary of what happened (for the audit line).
	 *
	 * @param int|null $confirmation The confirmation value (1 confirm, 0 deny, null absent).
	 * @param ConfirmationActor $actor The person and agent a confirmation is applied for.
	 *
	 * @return string A summary: 'no-confirmation', 'confirmation:no-pending',
	 *                'confirmation:approved' or 'confirmation:denied'.
	 */
	private function applyConfirmation(?int $confirmation, ConfirmationActor $actor): string {
		if ($confirmation === null) {
			return 'no-confirmation';
		}

		$approval = $this->pendingApproval(actor: $actor);
		if ($approval === null) {
			return 'confirmation:no-pending';
		}

		if ($confirmation >= 1) {
			$this->approvalService->approve(approval: $approval, deciderUid: $actor->userId);
			return 'confirmation:approved';
		}

		$this->approvalService->deny(approval: $approval, deciderUid: $actor->userId, reason: 'Denied via ContextAgent confirmation');
		return 'confirmation:denied';
	}//end applyConfirmation()

	/**
	 * The first approval the person may decide that is pending for this agent, or null.
	 *
	 * @param ConfirmationActor $actor The person and agent a confirmation is applied for.
	 *
	 * @return ObjectEntity|null The pending approval.
	 */
	private function pendingApproval(ConfirmationActor $actor): ObjectEntity|null {
		foreach ($this->approvalInbox->listPendingForReviewer(uid: $actor->userId) as $record) {
			if (($record['agentId'] ?? '') === $actor->agentId) {
				return $this->approvalService->loadApproval(uuid: (string)$record['id']);
			}
		}

		return null;
	}//end pendingApproval()

	/**
	 * Build the `actions` output: the agent's tool allowlist plus a note that the
	 * stateful propose-then-confirm loop is deferred (single-turn scope).
	 *
	 * @param ObjectEntity $agent The serving agent.
	 *
	 * @return string A JSON string describing the agent's permitted actions.
	 */
	private function buildActions(ObjectEntity $agent): string {
		$tools = $agent->getObject()['tools'] ?? [];
		if (is_array($tools) === false) {
			$tools = [];
		}

		$note = 'Hermiq executes governed tools inline under this per-agent allowlist. ';
		$note .= 'A stateful propose-then-confirm action loop is deferred; see contextagent-provider/design.md.';

		$payload = [
			'toolAllowlist' => array_values($tools),
			'note' => $note,
		];

		$json = json_encode($payload);
		if ($json === false) {
			return '{}';
		}

		return $json;
	}//end buildActions()

	/**
	 * Write a redacted `contextagent-interaction` AuditTrail entry. Never fatal.
	 *
	 * @param ObjectEntity $object The object to attach the audit entry to (agent or conversation).
	 * @param string $status The interaction status (ok/error/skipped_killswitch).
	 * @param string $summary A short summary (redacted before persist).
	 * @param string $agentId The serving agent UUID.
	 *
	 * @return void
	 */
	private function audit(ObjectEntity $object, string $status, string $summary, string $agentId): void {
		try {
			$this->auditTrailMapper->recordObjectEvent(
				event: new ObjectAuditEvent(
					object: $object,
					action: 'contextagent-interaction',
					context: [
						'status' => $status,
						'agentId' => $agentId,
						'summary' => $this->redactionService->redact($summary),
						// Agent-versioning: the version of the serving agent's config at
						// the time of this interaction (null when unresolvable — never
						// fatal to the interaction).
						'agentVersion' => $this->agentVersionService->currentVersionId(agentUuid: $agentId),
					]
				)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[ContextAgentInteractionService] Could not write interaction audit',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
		}

	}//end audit()
}//end class
