<?php

/**
 * Hermiq AgentPoolInvalidationListener.
 *
 * Reaps an agent's pooled CLI processes the moment its granted tools change or
 * the agent is deleted (persistent-llm-process design D2).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
 * @package  OCA\Hermiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Kernel\Contracts\AgentObjectMatcherInterface;
use OCA\Hermiq\Service\Llm\CliPoolInvalidator;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * On an agent update that changes its `tools`, or an agent delete, reap its pooled processes.
 *
 * A pooled process holds the tool set it started with. Waiting for the idle reap
 * would leave a revoked tool callable for as long as the process stays busy, which
 * is exactly when it matters (design D2). Never throws: an agent save must not fail
 * because the runner is unavailable.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */
class AgentPoolInvalidationListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param CliPoolInvalidator          $invalidator Asks the runner to reap.
	 * @param AgentObjectMatcherInterface $agents      Tells a Hermiq agent from other objects.
	 * @param LoggerInterface             $logger      PSR-3 logger.
	 */
	public function __construct(
		private readonly CliPoolInvalidator $invalidator,
		private readonly AgentObjectMatcherInterface $agents,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Reap the agent's pooled processes when its grants changed or it is gone.
	 *
	 * @param Event $event The dispatched OpenRegister object event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
	 */
	public function handle(Event $event): void {
		try {
			$agent = $this->changedAgent(event: $event);
			if ($agent !== null) {
				$this->invalidator->invalidateAgent(agentId: (string)$agent->getUuid());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('[AgentPoolInvalidationListener] pooled processes not reaped: ' . $e->getMessage());
		}
	}//end handle()

	/**
	 * The agent whose pooled processes are stale after this event, if any.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return ObjectEntity|null The agent, or null when nothing a process holds changed.
	 */
	private function changedAgent(Event $event): ?ObjectEntity {
		$agent = $this->writtenAgent(event: $event);
		if ($this->isAgentObject(object: $agent) === false) {
			return null;
		}

		if ($event instanceof ObjectUpdatedEvent && $this->toolsUnchanged(event: $event) === true) {
			return null;
		}

		return $agent;
	}//end changedAgent()

	/**
	 * Whether a written object is an agent.
	 *
	 * @param ObjectEntity|null $object The written object, if any.
	 *
	 * @return bool
	 */
	private function isAgentObject(?ObjectEntity $object): bool {
		return $object !== null && $this->agents->isAgent(object: $object) === true;
	}//end isAgentObject()

	/**
	 * The object an update or delete carries, or null for other events.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return ObjectEntity|null The object.
	 */
	private function writtenAgent(Event $event): ?ObjectEntity {
		if ($event instanceof ObjectDeletedEvent) {
			return $event->getObject();
		}

		if ($event instanceof ObjectUpdatedEvent) {
			return $event->getNewObject();
		}

		return null;
	}//end writtenAgent()

	/**
	 * Whether an update left the agent's granted tools exactly as they were.
	 *
	 * @param ObjectUpdatedEvent $event The update.
	 *
	 * @return bool True when the tools did not change.
	 */
	private function toolsUnchanged(ObjectUpdatedEvent $event): bool {
		$before = ($event->getOldObject()?->getObject()['tools'] ?? []);
		$after = ($event->getNewObject()->getObject()['tools'] ?? []);
		return json_encode($before) === json_encode($after);
	}//end toolsUnchanged()
}//end class
