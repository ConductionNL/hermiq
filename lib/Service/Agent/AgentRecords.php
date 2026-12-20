<?php

/**
 * Hermiq AgentRecords
 *
 * The OpenRegister reads and writes behind switching an agent off and on:
 * the agent itself and the number of its schedules, read without RBAC or
 * multitenancy because the caller's right is judged by the availability
 * service before anything is written.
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
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finds and stores an agent, and counts its schedules.
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 */
class AgentRecords {

	/**
	 * Register slug.
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Agent schema slug.
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Schedule schema slug.
	 */
	private const SCHEDULE_SCHEMA = 'schedule';

	/**
	 * Constructor.
	 *
	 * @param ObjectService   $objectService OpenRegister objects.
	 * @param LoggerInterface $logger        Logger.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The agent, or null when it does not exist or cannot be read.
	 *
	 * @param string $agentId The agent uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function agent(string $agentId): ?ObjectEntity {
		if ($agentId === '') {
			return null;
		}

		try {
			return $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}
	}//end agent()

	/**
	 * Store new data on an existing agent.
	 *
	 * @param ObjectEntity         $agent The agent as loaded.
	 * @param array<string, mixed> $data  Its new data.
	 *
	 * @return ObjectEntity The stored agent.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function store(ObjectEntity $agent, array $data): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				uuid: (string)$agent->getUuid()
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end store()

	/**
	 * How many schedules run the agent; 0 when they cannot be counted.
	 *
	 * @param string $agentId The agent uuid.
	 *
	 * @return int
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
	 */
	public function scheduleCount(string $agentId): int {
		try {
			$result = $this->objectService->setRegister(self::REGISTER_SLUG)->setSchema(self::SCHEDULE_SCHEMA)
				->searchObjectsPaginated(
					query: ['agentId' => $agentId, '_limit' => 1],
					_rbac: false,
					_multitenancy: false
				);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq could not count the schedules of an agent: ' . $e->getMessage(), ['exception' => $e]);
			return 0;
		}

		return (int)($result['total'] ?? 0);
	}//end scheduleCount()
}//end class
