<?php

/**
 * Hermiq: the inputs of one ScheduleService::runAgentAsOwner() run.
 *
 * Every caller of an owner run (a schedule, a webhook, a flow node, a delegation,
 * a handoff, a goal, an eval case, a manual run) names the owner, the agent and
 * the prompt, plus the few optional modes it needs. They travel together as one
 * request instead of a ten-argument call.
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
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * One owner run request. The owner, agent and prompt are set on construction,
 * the optional modes by property; an unset one keeps its default, which is the
 * behavior of a caller that never passed it.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
 */
final class OwnerRunRequest {

	/**
	 * The organisation whose GuardrailPolicy applies (agent-guardrails); empty
	 * for the instance default.
	 *
	 * @var string
	 */
	public string $organisation = '';

	/**
	 * Whether the run is a dry-run preview (run-replay-and-dry-run).
	 *
	 * @var boolean
	 */
	public bool $dryRun = false;

	/**
	 * True when a parent run forces the owner identity (sub-agent-delegation)
	 * instead of resolving the agent's own run-as user.
	 *
	 * @var boolean
	 */
	public bool $forceOwner = false;

	/**
	 * The object the run is about, bound to the run's session; null for none.
	 *
	 * @var ObjectEntity|null
	 */
	public ?ObjectEntity $anchor = null;

	/**
	 * Per-run effective skill set (skill uuids) for an eval half, in memory
	 * only; null exposes the agent's stored installs.
	 *
	 * @var array<int, string>|null
	 */
	public ?array $skillSetOverride = null;

	/**
	 * The schedule's start field values (agents-instruction-variables).
	 *
	 * @var array<string, mixed>
	 */
	public array $startValues = [];

	/**
	 * A standing goal's session the run continues instead of opening a new one
	 * (agents-standing-goal).
	 *
	 * @var string|null
	 */
	public ?string $continueSessionUuid = null;

	/**
	 * Constructor.
	 *
	 * @param string $owner   The owner the run belongs to.
	 * @param string $agentId The agent's id or uuid.
	 * @param string $prompt  The prompt.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $owner,
		public readonly string $agentId,
		public readonly string $prompt,
	) {
	}//end __construct()
}//end class
