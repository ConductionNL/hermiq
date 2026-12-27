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

use OCA\Hermiq\Kernel\Contracts\AgentObjectMatcherInterface;
use OCA\Hermiq\Service\Agent\ReferenceModelSettings;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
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
	 * @param AgentObjectMatcherInterface $agents     Tells an agent object from any other.
	 * @param EffectiveModelPolicy        $policies   The effective model policy.
	 * @param ReferenceModelSettings      $references Resolves a user's active organisation.
	 * @param IUserSession                $userSession The session, for the writer's organisation.
	 * @param LoggerInterface             $logger     The logger.
	 */
	public function __construct(
		private readonly AgentObjectMatcherInterface $agents,
		private readonly EffectiveModelPolicy $policies,
		private readonly ReferenceModelSettings $references,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Refuse the write when the agent's provider and model are outside the policy.
	 *
	 * @param Event $event The pre-save event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-create-and-configure-an-agent-mvp
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObjectCreatingEvent) === false && ($event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		if ($event->isPropagationStopped() === true) {
			return;
		}

		$agent = $this->written(event: $event);
		if ($this->agents->isAgent(object: $agent) === false) {
			return;
		}

		$data     = array_merge($agent->getObject(), $event->getModifiedData());
		$provider = $this->textOf(value: ($data['provider'] ?? ''));
		$model    = $this->textOf(value: ($data['model'] ?? ''));
		if ($provider === '' || $model === '' || $this->changed(event: $event, provider: $provider, model: $model) === false) {
			return;
		}

		$organisation = $this->organisationOf(agent: $agent);
		if ($this->policies->isAllowed(organisation: $organisation, provider: $provider, model: $model) === true) {
			return;
		}

		$message = sprintf('The model "%s" of provider "%s" is not allowed by your organisation\'s model policy.', $model, $provider);
		$event->setErrors(['model' => $message]);
		$event->stopPropagation();
		$this->logger->info(
			'[AgentModelPolicyGuardListener] Refused an agent model: {message}',
			['message' => $message, 'agent' => (string)$agent->getUuid()]
		);
	}//end handle()

	/**
	 * The object this event writes.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The event.
	 *
	 * @return ObjectEntity
	 */
	private function written(ObjectCreatingEvent|ObjectUpdatingEvent $event): ObjectEntity {
		if ($event instanceof ObjectUpdatingEvent) {
			return $event->getNewObject();
		}

		return $event->getObject();
	}//end written()

	/**
	 * Whether the write sets a provider or model different from the stored ones (always true on create).
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event    The event.
	 * @param string                                  $provider The written provider.
	 * @param string                                  $model    The written model.
	 *
	 * @return bool
	 */
	private function changed(ObjectCreatingEvent|ObjectUpdatingEvent $event, string $provider, string $model): bool {
		if (($event instanceof ObjectUpdatingEvent) === false) {
			return true;
		}

		$stored = ($event->getOldObject()?->getObject() ?? []);

		return $this->textOf(value: ($stored['provider'] ?? '')) !== $provider
			|| $this->textOf(value: ($stored['model'] ?? '')) !== $model;
	}//end changed()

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
