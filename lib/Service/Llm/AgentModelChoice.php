<?php

/**
 * Hermiq: the model settings an agent brings to a chat driver.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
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
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-2-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

/**
 * An agent's own model, temperature, token limit and pinned credentials.
 *
 * Every value is optional: null leaves the configured provider setting in force.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-2-1
 */
final class AgentModelChoice {

	/**
	 * Build the choice.
	 *
	 * @param string|null                $model         Agent-level model override, when set and non-empty.
	 * @param float|null                 $temperature   Agent-level temperature override.
	 * @param int|null                   $maxTokens     Agent-level max-tokens override, applied to the resolved driver.
	 * @param array<string, string>|null $credentialIds The agent's own credential per provider; a pin for the
	 *                                                  resolved provider is used first and never bypassed.
	 */
	public function __construct(
		public readonly ?string $model=null,
		public readonly ?float $temperature=null,
		public readonly ?int $maxTokens=null,
		public readonly ?array $credentialIds=null,
	) {
	}//end __construct()
}//end class
