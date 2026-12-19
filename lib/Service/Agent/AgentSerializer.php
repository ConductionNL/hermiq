<?php

/**
 * Hermiq: the API shape of a stored agent.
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

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Shapes an agent object for the API: its payload merged with the entity's identity and ownership metadata.
 */
class AgentSerializer {
	/**
	 * Serialize an agent object to the OR-compatible response shape.
	 *
	 * @param ObjectEntity $agent The agent object.
	 *
	 * @return array<string, mixed> Serialized agent.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md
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
