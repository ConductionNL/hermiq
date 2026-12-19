<?php

/**
 * Hermiq: the stored agent records (API side).
 *
 * Finds, saves and deletes agent objects in OpenRegister, normalises an agent's
 * ensemble of reference models and shapes an agent for the API. Split out of
 * AgentsController, which keeps the routes and their access checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Agent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use InvalidArgumentException;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * The agent objects of the hermiq register.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class AgentCrudRecords {

	use SanitizesForSaveTrait;

	/**
	 * The register the agents live in.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The schema of an agent.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService          $objectService   Reads and writes the agent objects.
	 * @param ReferenceModelSettings $referenceModels Normalises an ensemble to the allowed models.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ReferenceModelSettings $referenceModels,
	) {
	}//end __construct()

	/**
	 * Find an agent by its id.
	 *
	 * @param string $id The agent's uuid.
	 *
	 * @return ObjectEntity|null The agent, or null when there is none.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function find(string $id): ?ObjectEntity {
		return $this->objectService->find(
			id: $id,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
		);
	}//end find()

	/**
	 * Create an agent; uuid, timestamps, owner and organisation are assigned by ObjectService.
	 *
	 * @param array<string, mixed> $data The agent's fields.
	 *
	 * @return ObjectEntity The created agent.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function insert(array $data): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA))
		);
	}//end insert()

	/**
	 * Save the new state of an existing agent.
	 *
	 * @param string               $id      The agent's uuid.
	 * @param array<string, mixed> $payload The agent's whole object.
	 *
	 * @return ObjectEntity The saved agent.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function replace(string $id, array $payload): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $payload),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				uuid: $id
			)
		);
	}//end replace()

	/**
	 * Delete an agent.
	 *
	 * @param string $id The agent's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function remove(string $id): void {
		$this->objectService->deleteObject(
			new ObjectDeletion(
				uuid: $id,
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
			)
		);
	}//end remove()

	/**
	 * Normalise an agent's ensemble to the models the organisation's policy allows.
	 *
	 * @param mixed  $raw          The ensemble as sent.
	 * @param string $organisation The organisation whose policy applies.
	 *
	 * @return array{ensemble: mixed, error: string|null} The ensemble, or the reason it was refused.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
	 */
	public function ensemble(mixed $raw, string $organisation): array {
		try {
			return ['ensemble' => $this->referenceModels->normalise(raw: $raw, organisation: $organisation), 'error' => null];
		} catch (InvalidArgumentException $e) {
			return ['ensemble' => null, 'error' => $e->getMessage()];
		}
	}//end ensemble()

	/**
	 * Serialize an agent object to the OR-compatible response shape
	 * (payload merged with entity identity/ownership metadata).
	 *
	 * @param ObjectEntity $agent The agent object.
	 *
	 * @return array<string, mixed> Serialized agent.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#4-mirror-the-routes
	 */
	public function serialize(ObjectEntity $agent): array {
		return array_merge(
			$agent->getObject(),
			[
				'id' => $agent->getUuid(),
				'uuid' => $agent->getUuid(),
				'owner' => $agent->getOwner(),
				'organisation' => $agent->getOrganisation(),
				'created' => $agent->getCreated()?->format('c'),
				'updated' => $agent->getUpdated()?->format('c'),
			]
		);
	}//end serialize()
}//end class
