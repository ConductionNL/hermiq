<?php

/**
 * Hermiq AgentModelPolicyGuardListener.
 *
 * An agent's own provider and model must be allowed by the organisation's
 * effective model policy when they are saved. The agent form writes the agent
 * through OpenRegister's objects API, not through AgentsController, so the
 * check sits on OpenRegister's pre-save events and covers every write path.
 * A pair that does not change is not checked again, so a policy narrowed later
 * does not block unrelated edits of an agent; every run is checked against the
 * policy again at run time.
 *
 * @category Listener
 * @package  OCA\Hermiq\Listener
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
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Service\Agent\ReferenceModelSettings;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Refuses an agent write that names a provider and model the policy does not allow.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
 */
class AgentModelPolicyGuardListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param AgentFieldChanges      $changes     Reads a pending agent write and refuses it.
	 * @param EffectiveModelPolicy   $policies    The effective model policy.
	 * @param ReferenceModelSettings $references  Resolves a user's active organisation.
	 * @param IUserSession           $userSession The session, for the writer's organisation.
	 * @param LoggerInterface        $logger      The logger.
	 */
	public function __construct(
		private readonly AgentFieldChanges $changes,
		private readonly EffectiveModelPolicy $policies,
		private readonly ReferenceModelSettings $references,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Refuse the write when it changes the agent's provider or model to a pair outside the policy.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
	 */
	public function handle(Event $event): void {
		$refused = $this->refusalOf(event: $event);
		if ($refused === null) {
			return;
		}

		$this->changes->refuse(event: $event, field: 'model', message: $refused['message']);
		$this->logger->info(
			'[AgentModelPolicyGuardListener] Refused an agent model: {message}',
			['message' => $refused['message'], 'agent' => $refused['agent']]
		);
	}//end handle()

	/**
	 * The refusal for a write that changes the model or provider to a pair outside the policy, else null.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return array{message: string, agent: string}|null
	 */
	private function refusalOf(Event $event): ?array {
		$changed = $this->changedAgent(event: $event);
		$write   = $this->changes->pendingWrite(event: $event);
		if ($changed === null || $write === null) {
			return null;
		}

		$message = $this->refusal(write: $write);
		if ($message === null) {
			return null;
		}

		return ['message' => $message, 'agent' => $changed['agentUuid']];
	}//end refusalOf()

	/**
	 * The change a write makes to the agent's model, else to its provider; null when it makes neither.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return array{agentUuid: string, value: mixed}|null
	 */
	private function changedAgent(Event $event): ?array {
		return ($this->changes->changedValue(event: $event, field: 'model') ?? $this->changes->changedValue(event: $event, field: 'provider'));
	}//end changedAgent()

	/**
	 * Why the written provider and model are refused, or null when they may be stored.
	 *
	 * A write that does not name both is left alone.
	 *
	 * @param array{agent: ObjectEntity, data: array<string, mixed>} $write The pending agent write.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
	 */
	private function refusal(array $write): ?string {
		$provider = $this->textOf(value: ($write['data']['provider'] ?? ''));
		$model    = $this->textOf(value: ($write['data']['model'] ?? ''));
		if ($provider === '' || $model === '') {
			return null;
		}

		$organisation = $this->organisationOf(agent: $write['agent']);
		if ($this->policies->isAllowed(organisation: $organisation, provider: $provider, model: $model) === true) {
			return null;
		}

		return sprintf('The model "%s" of provider "%s" is not allowed by your organisation\'s model policy.', $model, $provider);
	}//end refusal()

	/**
	 * A trimmed string, or '' for anything else.
	 *
	 * @param mixed $value The raw value.
	 *
	 * @return string
	 */
	private function textOf(mixed $value): string {
		if (is_string($value) === false) {
			return '';
		}

		return trim($value);
	}//end textOf()

	/**
	 * The agent's organisation, else the writer's active one.
	 *
	 * @param ObjectEntity $agent The agent being written.
	 *
	 * @return string
	 */
	private function organisationOf(ObjectEntity $agent): string {
		$organisation = (string)($agent->getOrganisation() ?? '');
		if ($organisation !== '') {
			return $organisation;
		}

		return $this->references->organisationOf(uid: (string)$this->userSession->getUser()?->getUID());
	}//end organisationOf()
}//end class
