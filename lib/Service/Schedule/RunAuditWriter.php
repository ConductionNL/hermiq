<?php

/**
 * Hermiq RunAuditWriter
 *
 * Writes the explicit per-run AuditTrail entry of a scheduled run: pins the
 * agent and skill versions and the agent's build onto the run context, stamps
 * the retention the run was promised, appends the entry to OpenRegister's
 * hash-chained audit trail and hands the finished run to trace export.
 *
 * Split out of ScheduleService along its responsibilities (the run-audit write
 * is one of them): the six collaborators only this write needs now live here
 * instead of on the dispatcher's constructor.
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
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use Closure;
use DateTimeImmutable;
use OCA\Hermiq\Service\AgentBuildService;
use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\AiFeature\RunRetentionPolicy;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Service\TraceExport\TraceExportQueue;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Writes the explicit per-run AuditTrail entry of a scheduled run.
 *
 * The caller (ScheduleService) assembles the run context and owns the
 * non-fatal contract: every method here may throw, and the caller logs and
 * swallows, so auditing never fails a run.
 *
 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
 */
class RunAuditWriter {

	/**
	 * Constructor.
	 *
	 * @param AuditTrailMapper $auditTrailMapper OR audit write-path for the explicit per-run entry (run-audit-log).
	 * @param AgentVersionService $agentVersionService Resolves the executing agent's version
	 *                                                 identifier, pinned onto the run-audit
	 *                                                 context (agent-versioning).
	 * @param SkillVersionService $skillVersionService Resolves the exposed skills' version
	 *                                                 identifiers, pinned onto the run-audit
	 *                                                 context (skill-self-improvement).
	 * @param AgentBuildService|null $agentBuilds The agent's pinned build, recorded on
	 *                          the run next to the version. Nullable and trailing.
	 * @param RunRetentionPolicy|null $retentionPolicy Stamps each run entry with the
	 *                          retention that applied when it was written
	 *                          (what-the-model-reads-and-what-is-kept). Nullable and
	 *                          trailing: a writer built by hand in a test writes the
	 *                          entry it always wrote.
	 * @param TraceExportQueue|null $traceExportQueue Hands the finished run to trace export (observability-export-traces).
	 */
	public function __construct(
		private readonly AuditTrailMapper $auditTrailMapper,
		private readonly AgentVersionService $agentVersionService,
		private readonly SkillVersionService $skillVersionService,
		private readonly ?AgentBuildService $agentBuilds = null,
		private readonly ?RunRetentionPolicy $retentionPolicy = null,
		private readonly ?TraceExportQueue $traceExportQueue = null,
	) {
	}//end __construct()

	/**
	 * The version pins of one run, as they stood when it STARTED.
	 *
	 * - `skillVersions`: each exposed skill's version (AuditTrail entry UUID) as of
	 *   run start, so any run traces to the exact skill content that shaped it.
	 * - `agentVersion`: the version of the agent config current when the run
	 *   started, so an edit accepted mid-run is not recorded as what ran (null when
	 *   unresolvable).
	 * - `buildId`: the build the agent pinned when this run was recorded; null when none.
	 *
	 * @param string $agentId The agent that ran.
	 * @param array<int, string> $skillUuids The skills the run-loop seam exposed to the run.
	 * @param DateTimeImmutable $startedAt When the run started.
	 *
	 * @return array{skillVersions: mixed, agentVersion: mixed, buildId: mixed}
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function versionPins(string $agentId, array $skillUuids, DateTimeImmutable $startedAt): array {
		return [
			'skillVersions' => $this->skillVersionService->pinsFor(skillUuids: $skillUuids, at: $startedAt),
			'agentVersion' => $this->agentVersionService->versionIdAt(agentUuid: $agentId, at: $startedAt),
			'buildId' => $this->agentBuilds?->pinnedBuildIdOf(agentUuid: $agentId),
		];
	}//end versionPins()

	/**
	 * Stamp the retention this run was promised, write the audit entry, and hand
	 * the run to trace export.
	 *
	 * What is kept, and for how long, is written ONTO the entry rather than
	 * referenced, so changing the instance default later cannot shorten or
	 * extend what this run was promised. The feature lookup is only made when a
	 * retention policy is wired.
	 *
	 * @param ObjectEntity $schedule The schedule this run belongs to.
	 * @param array<string, mixed> $context The assembled run context.
	 * @param Closure(): ?string $featureSlug Resolves the run's AI feature slug, on demand.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function persist(ObjectEntity $schedule, array $context, Closure $featureSlug): void {
		if ($this->retentionPolicy !== null) {
			$context = $this->retentionPolicy->stamp(
				context: $context,
				featureSlug: $featureSlug()
			);
		}

		$this->record(schedule: $schedule, context: $context);
		$this->traceExportQueue?->enqueueRun(context: $context, trigger: 'schedule', organisation: (string)($context['organisation'] ?? ''));
	}//end persist()

	/**
	 * Append one `action='run'` entry for the schedule, exactly as given.
	 *
	 * @param ObjectEntity $schedule The schedule the entry is written on.
	 * @param array<string, mixed> $context The entry's context.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function record(ObjectEntity $schedule, array $context): void {
		$this->auditTrailMapper->recordObjectEvent(
			event: new ObjectAuditEvent(
				object: $schedule,
				action: 'run',
				context: $context
			)
		);
	}//end record()
}//end class
