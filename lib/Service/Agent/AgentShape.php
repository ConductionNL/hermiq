<?php

/**
 * Hermiq AgentShape.
 *
 * The OR-compatible response shape of an agent.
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

/**
 * Serializes an agent for the API.
 *
 * @spec openspec/specs/agent-management-ui/spec.md
 */
final class AgentShape {

	/**
	 * The agent's payload merged with its identity and ownership metadata.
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
