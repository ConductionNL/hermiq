<?php

/**
 * Hermiq AgentStore.
 *
 * Reads, writes, deletes and counts agent objects through OpenRegister.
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
 * @spec openspec/specs/agent-management-ui/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Agent;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * The agent register's storage seam.
 *
 * @spec openspec/specs/agent-management-ui/spec.md
 */
class AgentStore {

	/**
	 * The register slug.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The agent schema slug.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write (single write-path).
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Find one agent by id.
	 *
	 * @param string $id The agent uuid.
	 *
	 * @return ObjectEntity|null The agent, or null when it does not exist.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	public function find(string $id): ?ObjectEntity {
		return $this->objectService->find(
			id: $id,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
		);
	}//end find()

	/**
	 * Create an agent, or update the one named by `$uuid`.
	 *
	 * @param array<string, mixed> $object The sanitised agent data.
	 * @param string|null          $uuid   The agent to update; null creates one.
	 *
	 * @return ObjectEntity The saved agent.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	public function save(array $object, ?string $uuid=null): ObjectEntity {
		$target = new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA);
		if ($uuid === null) {
			return $this->objectService->saveObject(object: $object, options: new ObjectSaveOptions(target: $target));
		}

		return $this->objectService->saveObject(object: $object, options: new ObjectSaveOptions(target: $target, uuid: $uuid));
	}//end save()

	/**
	 * Delete an agent.
	 *
	 * @param string $uuid The agent uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	public function delete(string $uuid): void {
		$this->objectService->deleteObject(
			new ObjectDeletion(
				uuid: $uuid,
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
			)
		);
	}//end delete()

	/**
	 * Count agents matching the filters; booleans are sent as 'true'/'false'.
	 *
	 * @param array<string, mixed> $filters The search filters.
	 *
	 * @return int The total.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	public function count(array $filters): int {
		$normalised = array_map(self::filterValue(...), $filters);

		$paginated = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::AGENT_SCHEMA)
			->searchObjectsPaginated(query: array_merge($normalised, ['_limit' => 1]));

		return (int)($paginated['total'] ?? 0);
	}//end count()

	/**
	 * A filter value as the search expects it: a boolean as the string `true` or `false`,
	 * anything else unchanged.
	 *
	 * @param mixed $value The filter value.
	 *
	 * @return mixed The normalised value.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	private static function filterValue(mixed $value): mixed {
		if (is_bool($value) === false) {
			return $value;
		}

		if ($value === true) {
			return 'true';
		}

		return 'false';
	}//end filterValue()
	/**
	 * Serialize an agent object to the OR-compatible response shape
	 * (payload merged with entity identity/ownership metadata).
	 *
	 * @param ObjectEntity $agent The agent object.
	 *
	 * @return array<string, mixed> Serialized agent.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#4-mirror-the-routes
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md
	 */
	public function serialize(ObjectEntity $agent): array {
		return (new AgentShape())->serialize(agent: $agent);
	}//end serialize()
}//end class
