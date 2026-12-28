<?php

/**
 * Hermiq EngineRunRequest
 *
 * One agent turn the scheduler hands to the Engine.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * One agent turn the scheduler hands to the Engine.
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */
final class EngineRunRequest {

	/**
	 * Whether this turn is a dry-run preview (run-replay-and-dry-run): a
	 * side-effecting tool call is neutralised, and the scratch conversation and
	 * messages are deleted once the turn completes, success or failure.
	 *
	 * @var boolean
	 */
	public bool $dryRun = false;

	/**
	 * Sub-agent-delegation: the budget-rollup anchor object passed straight through
	 * from `runAgentAsOwner()`, pushed verbatim onto the `DelegationContext` frame.
	 *
	 * @var ObjectEntity|null
	 */
	public ?ObjectEntity $anchor = null;

	/**
	 * Per-run effective skill set (skill uuids, skill-evals) passed straight through
	 * to the engine; null exposes the agent's stored installs.
	 *
	 * @var array<int, string>|null
	 */
	public ?array $skillSetOverride = null;

	/**
	 * The schedule's start field values, already through the input filter.
	 *
	 * @var array<string, mixed>
	 */
	public array $startValues = [];

	/**
	 * A goal's session to continue (agents-standing-goal).
	 *
	 * @var string|null
	 */
	public ?string $continueSessionUuid = null;

	/**
	 * Constructor.
	 *
	 * @param string $owner   The identity to run as (schedule owner, or the resolved
	 *                        `actingUser`, see resolveActingUser()).
	 * @param string $agentId The bound agent UUID (hermiq register `agent` object).
	 * @param string $prompt  The prompt to run.
	 *
	 * @spec exclude Parameter object, no functional requirement of its own.
	 */
	public function __construct(
		public readonly string $owner,
		public readonly string $agentId,
		public readonly string $prompt,
	) {
	}//end __construct()
}//end class
