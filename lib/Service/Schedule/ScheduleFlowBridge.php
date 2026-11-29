<?php

/**
 * Mirrors hermiq schedules onto OpenRegister's schedule trigger.
 *
 * The seam of schedules-onto-engine-triggers: for every schedule whose
 * cadence a 5-field, timezone-safe cron can carry, this bridge keeps exactly
 * one OpenRegister flow (`openregister.trigger-schedule` ->
 * `hermiq.schedule-dispatch` -> `openregister.end`) in step with the
 * schedule, and writes the flow's uuid back onto the schedule as
 * `engineFlowId`. From that moment the ENGINE owns the schedule's clock and
 * the app-local dispatcher stops selecting it as due by nextRun; the
 * schedule's governance (kill switch, budget, approval, retry, delivery,
 * audit) is untouched because the dispatch node re-enters
 * `ScheduleService::runNow()`.
 *
 * A timezone-sensitive cron mirrors with its owner's zone on the trigger
 * node when the installed OpenRegister reads that key. Shapes the engine
 * cannot time yet (once, inexpressible intervals, and timezone-sensitive
 * crons on an engine without the key) stay on the local dispatcher on purpose;
 * the change's design.md carries the full map and the staged phases.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use DateTime;
use DateTimeImmutable;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ScheduleFlowBridgeInterface;
use OCA\Hermiq\Service\ScheduleService;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\Flow\FlowSelection;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps each eligible schedule's mirror flow in step with the schedule.
 *
 * ELIGIBILITY IS THE WHOLE DECISION SURFACE of this class, so it is one
 * method (`ineligibilityReason()`) that answers with a reason instead of a
 * boolean: the sync log then says WHY a schedule stayed local, which is the
 * difference between a staged phase and a silent no-op.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The bridge coordinates the
 *   schedule store, the flow store, identity resolution and the delegation
 *   marker; each collaborator is a distinct seam.
 *
 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
 */
class ScheduleFlowBridge implements ScheduleFlowBridgeInterface {

	/**
	 * OpenRegister register slug that holds hermiq schedule objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for schedule objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'schedule';

	/**
	 * OpenRegister schema slug for agent objects (actingUser resolution).
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * The applicationSlug every mirror flow carries, so mirrors are
	 * selectable as one family and never mistaken for authored flows.
	 *
	 * @var string
	 */
	private const APPLICATION_SLUG = 'hermiq-schedules';

	/**
	 * How many schedules, and mirror flows, one sync pass reads. A pass that
	 * reads a full page of schedules sweeps no orphans: a partial list cannot
	 * prove that a schedule is gone.
	 */
	private const LOAD_LIMIT = 1000;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads schedules and agents.
	 * @param ScheduleService $scheduleService Writes/clears the delegation marker
	 *                                         through the sanitised persist.
	 * @param ScheduleCadenceMapper $cadenceMapper The shape map: which timing
	 *                                             shapes the engine can carry,
	 *                                             and as which cron.
	 * @param ContainerInterface $container Lazy FlowMapper resolution: an instance
	 *                                      whose OpenRegister predates the flow
	 *                                      store must keep booting, so the flow
	 *                                      classes are never hard constructor
	 *                                      dependencies.
	 * @param ScheduleFlowPublisher $publisher Publishes mirror heads so the
	 *                                         engine's version pin accepts them.
	 * @param ScheduleMirrorDefinition $definition The mirror flow's shape:
	 *                                             nodes, edges, uuid, runAs.
	 * @param IUserManager $userManager Proves a resolved runAs names a live user.
	 * @param LoggerInterface $logger Sync diagnostics.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ScheduleService $scheduleService,
		private readonly ScheduleCadenceMapper $cadenceMapper,
		private readonly ContainerInterface $container,
		private readonly ScheduleFlowPublisher $publisher,
		private readonly ScheduleMirrorDefinition $definition,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Bring every schedule's delegation in step with the engine, once.
	 *
	 * Called from the dispatch tick (arming: a schedule created since the
	 * last tick is mirrored within one poll interval) and from the
	 * migration repair step (in-flight schedules on upgrade). Idempotent by
	 * construction: a mirrored, undrifted schedule is a no-op.
	 *
	 * Per-schedule isolation mirrors the tick loop: one bad schedule must
	 * not block the sync for the rest.
	 *
	 * @return array{mirrored:int,refreshed:int,retired:int,skipped:int,failed:int} Counts of what the pass did.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-in-flight-schedules-migrate-and-roll-back
	 */
	public function syncAll(): array {
		$stats = ['mirrored' => 0, 'refreshed' => 0, 'retired' => 0, 'skipped' => 0, 'failed' => 0];

		if (class_exists(FlowMapper::class) === false) {
			// An OpenRegister without the flow store: every schedule stays on
			// the local dispatcher, which still works exactly as before.
			return $stats;
		}

		$schedules = $this->loadSchedules();
		if ($schedules === null) {
			$stats['failed']++;
			return $stats;
		}

		$stats = $this->syncSchedules(schedules: $schedules, stats: $stats);
		$stats['retired'] += $this->sweepOrphans(schedules: $schedules);
		$this->syncOnceTimers(schedules: $schedules);
		$this->syncRetryTimers(schedules: $schedules);
		$this->syncEngineNextRuns(schedules: $schedules);

		return $stats;
	}//end syncAll()

	/**
	 * Hand the schedules this pass read to the next-run sync (task 3.3), so a
	 * flow-delegated schedule shows the engine's next run instead of one
	 * hermiq computes. A failure is logged and leaves every `nextRun` as it is.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass loaded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	private function syncEngineNextRuns(array $schedules): void {
		try {
			$this->container->get(ScheduleEngineNextRunSync::class)->syncSchedules(schedules: $schedules, now: new DateTimeImmutable('now'));
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] Engine next-run sync failed; schedules keep their own next run: ' . $e->getMessage(), ['exception' => $e]);
		}
	}//end syncEngineNextRuns()

	/**
	 * Hand the schedules this pass read to the once-schedule timer sync
	 * (task 2.1), so a tick reads the schedules once. Resolved lazily like the
	 * flow store; a failure is logged and leaves every once schedule on the
	 * local dispatcher.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass loaded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	private function syncOnceTimers(array $schedules): void {
		try {
			$this->container->get(ScheduleOnceTimerSync::class)->syncSchedules(schedules: $schedules, identities: $this, now: new DateTimeImmutable('now'));
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] Once schedule timer sync failed; once schedules stay local: ' . $e->getMessage(), ['exception' => $e]);
		}
	}//end syncOnceTimers()

	/**
	 * Hand the schedules this pass read to the retry timer sync (task 2.4),
	 * after the mirrors are in step, so a schedule mirrored this pass can wait
	 * on the engine for its retry too. A failure is logged and leaves every
	 * retry on the local dispatcher.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass loaded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	private function syncRetryTimers(array $schedules): void {
		try {
			$this->container->get(ScheduleRetryTimerSync::class)->syncSchedules(schedules: $schedules, identities: $this, now: new DateTimeImmutable('now'));
		} catch (Throwable $e) {
			$this->logger->warning('[hermiq] Retry timer sync failed; retries stay local: ' . $e->getMessage(), ['exception' => $e]);
		}
	}//end syncRetryTimers()

	/**
	 * Delete the mirror flows whose schedule no longer exists (deleted in the
	 * UI), from the flow side, instead of waiting for the dispatch node's loud
	 * refusal when the engine next fires them. Only when the pass read every
	 * schedule; a listing failure sweeps nothing.
	 *
	 * @param array<int, mixed> $schedules Every schedule the pass loaded.
	 *
	 * @return int How many orphaned mirrors were deleted.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-3-1
	 */
	private function sweepOrphans(array $schedules): int {
		if (count($schedules) >= self::LOAD_LIMIT) {
			return 0;
		}

		$live = [];
		foreach ($schedules as $schedule) {
			if (($schedule instanceof ObjectEntity) === true) {
				$live[(string)$schedule->getUuid()] = true;
			}
		}

		$swept = 0;
		foreach ($this->mirrorFlows() as $flow) {
			$scheduleId = $this->definition->dispatchedScheduleId(nodes: $flow->getNodes());
			if ($scheduleId === '' || isset($live[$scheduleId]) === true) {
				continue;
			}

			$this->deleteFlow(flowId: (string)$flow->getUuid());
			$swept++;
		}

		return $swept;
	}//end sweepOrphans()

	/**
	 * Every mirror flow hermiq made, or none (logged) when they cannot be listed.
	 *
	 * @return array<int, Flow>
	 */
	private function mirrorFlows(): array {
		try {
			return $this->container->get(FlowMapper::class)->findAllFlows(
				selection: new FlowSelection(app: AppIdentity::APP_ID, applicationSlug: self::APPLICATION_SLUG),
				query: new ListQuery(limit: self::LOAD_LIMIT, offset: 0)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[hermiq] Schedule flow sync could not list mirror flows; no orphans swept: ' . $e->getMessage(),
				['exception' => $e]
			);
			return [];
		}
	}//end mirrorFlows()

	/**
	 * Every schedule, system-wide; a read failure is logged.
	 *
	 * @return array<int, mixed>|null The schedules, or null when they could not be read.
	 */
	private function loadSchedules(): ?array {
		try {
			return $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::SCHEMA_SLUG)
				->findAll(config: ['limit' => self::LOAD_LIMIT], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error(
				'[hermiq] Schedule flow sync could not load schedules: ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

	}//end loadSchedules()

	/**
	 * Sync each schedule and count its outcome; anything that is not a schedule is
	 * skipped uncounted.
	 *
	 * @param array<int, mixed> $schedules The schedules read.
	 * @param array<string, int> $stats The counts so far.
	 *
	 * @return array<string, int> The counts.
	 */
	private function syncSchedules(array $schedules, array $stats): array {
		foreach ($schedules as $schedule) {
			if (($schedule instanceof ObjectEntity) === true) {
				$stats[$this->syncOutcome(schedule: $schedule)]++;
			}
		}

		return $stats;

	}//end syncSchedules()

	/**
	 * Sync one schedule; a failure is logged and counted as `failed`, never thrown.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string The outcome.
	 */
	private function syncOutcome(ObjectEntity $schedule): string {
		try {
			return $this->syncOne(schedule: $schedule);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'[hermiq] Schedule flow sync failed for %s: %s',
					(string)$schedule->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
			return 'failed';
		}

	}//end syncOutcome()

	/**
	 * Sync one schedule: mirror, refresh, retire, or leave alone.
	 *
	 * @param ObjectEntity $schedule The schedule to sync.
	 *
	 * @return string One of mirrored|refreshed|retired|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function syncOne(ObjectEntity $schedule): string {
		$data = $schedule->getObject();
		$delegatedTo = trim((string)($data['engineFlowId'] ?? ''));
		$reason = $this->ineligibilityReason(schedule: $schedule);

		if ($reason !== null) {
			if ($delegatedTo !== '') {
				// The schedule was edited into a shape the engine cannot time:
				// take the clock back. Marker first, flow second, so a crash
				// in between leaves a refusing mirror, never a double clock.
				$this->retire(schedule: $schedule, flowId: $delegatedTo);
				return 'retired';
			}

			return 'skipped';
		}

		if ($delegatedTo === '') {
			$this->mirror(schedule: $schedule);
			return 'mirrored';
		}

		return $this->refresh(schedule: $schedule, flowId: $delegatedTo);
	}//end syncOne()

	/**
	 * Why this schedule cannot delegate its clock, or null when it can.
	 *
	 * @param ObjectEntity $schedule The schedule to judge.
	 *
	 * @return string|null The reason it stays local, or null when eligible.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function ineligibilityReason(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();

		if (trim((string)($schedule->getOrganisation() ?? '')) === '') {
			// A flow row without an organisation is invisible to every tenant
			// forever (hermiq#140). Refuse to create one.
			return 'the schedule has no organisation, and an organisation-less flow row is unreachable';
		}

		if ($this->resolveRunAs(schedule: $schedule) === null) {
			return 'no live acting identity resolves (agent actingUser and owner both name nobody)';
		}

		if ($this->mappedCron(schedule: $schedule) === null) {
			return $this->cadenceMapper->gapReason(data: $data);
		}

		return null;
	}//end ineligibilityReason()

	/**
	 * The cron expression the engine should fire this schedule on, or null.
	 *
	 * Delegates to the ScheduleCadenceMapper, which owns the shape map; kept
	 * on the bridge so its callers (the sync pass, the tests) keep one seam.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null The 5-field cron, or null when no safe form exists.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function mappedCron(ObjectEntity $schedule): ?string {
		return $this->cadenceMapper->mappedCron(schedule: $schedule);
	}//end mappedCron()

	/**
	 * The identity a mirrored run acts as, or null when nobody live resolves.
	 *
	 * The bound agent's `actingUser` when it names a live, enabled user,
	 * otherwise the schedule's owner: exactly the resolution the dispatch
	 * path applies at run time, computed here at mirror time so the trigger
	 * node can declare it. This mirrors EXISTING consent (the owner authored
	 * the schedule as a standing unattended instruction); it never widens
	 * (ADR-099). OpenRegister re-resolves at every firing and fails closed
	 * on a gone or disabled user, and `runNow()` re-resolves the acting user
	 * again, so a drifted declaration can delay a run but never widen one.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null The uid to declare as runAs, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	public function resolveRunAs(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();

		$actingUser = $this->liveUserOrNull(uid: $this->agentActingUser(agentId: (string)($data['agentId'] ?? '')));
		if ($actingUser !== null) {
			return $actingUser;
		}

		$owner = trim((string)($schedule->getOwner() ?? ''));
		if ($owner === '') {
			return null;
		}

		return $this->liveUserOrNull(uid: $owner);
	}//end resolveRunAs()

	/**
	 * A uid when it names a live user, null otherwise.
	 *
	 * @param string|null $uid The uid.
	 *
	 * @return string|null The live uid, or null.
	 */
	private function liveUserOrNull(?string $uid): ?string {
		if ($uid !== null && $this->isLiveUser(uid: $uid) === true) {
			return $uid;
		}

		return null;

	}//end liveUserOrNull()

	/**
	 * The bound agent's raw actingUser, or null when unset or unreadable.
	 *
	 * @param string $agentId The agent uuid.
	 *
	 * @return string|null The actingUser, or null.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	private function agentActingUser(string $agentId): ?string {
		if ($agentId === '') {
			return null;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		if ($agent === null) {
			return null;
		}

		$actingUser = trim((string)($agent->getObject()['actingUser'] ?? ''));
		if ($actingUser === '') {
			return null;
		}

		return $actingUser;
	}//end agentActingUser()

	/**
	 * Whether the uid names an existing, enabled user.
	 *
	 * @param string $uid The uid to check.
	 *
	 * @return boolean Whether the user is live.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	private function isLiveUser(string $uid): bool {
		$user = $this->userManager->get($uid);

		return ($user !== null && $user->isEnabled() === true);
	}//end isLiveUser()

	/**
	 * Create the mirror flow, publish it, and hand the clock to the engine.
	 *
	 * Insert FIRST, publish SECOND, mark LAST. The engine's
	 * `FlowRunVersionPin` refuses every dispatch of a flow with no published
	 * version, so a mirror that is only inserted is a clock that never ticks:
	 * the schedule would leave the local dispatcher and gain nothing in
	 * return. Publishing before the marker means a publish failure leaves the
	 * schedule on its local clock (the flow is deleted again and the failure
	 * is counted), and a crash between publish and mark leaves a published
	 * flow whose dispatch node refuses to fire (the schedule does not name
	 * it). The failure mode stays a loud dead flow, never a dead clock and
	 * never a double one.
	 *
	 * @param ObjectEntity $schedule The eligible, unmirrored schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function mirror(ObjectEntity $schedule): void {
		$mapper = $this->container->get(FlowMapper::class);
		$data = $schedule->getObject();
		$cron = (string)$this->mappedCron(schedule: $schedule);
		$runAs = (string)$this->resolveRunAs(schedule: $schedule);
		$uuid = $this->definition->newUuid();

		$flow = new Flow();
		$flow->setUuid($uuid);
		$flow->setApp(AppIdentity::APP_ID);
		$flow->setName('Schedule mirror: ' . (string)($data['name'] ?? (string)$schedule->getUuid()));
		$flow->setDescription(
			'Mirror of hermiq schedule ' . (string)$schedule->getUuid()
			. ' (schedules-onto-engine-triggers). The engine owns the clock; the dispatch node'
			. ' re-enters the governed run path. Managed by the ScheduleFlowBridge: edits here'
			. ' are overwritten on its next sync pass.'
		);
		$flow->setTrigger('schedule');
		$flow->setTriggerRegister(null);
		$flow->setTriggerSchema(null);
		$flow->setCron($cron);
		$flow->setNodes(
			$this->definition->nodes(
				scheduleUuid: (string)$schedule->getUuid(),
				cron: $cron,
				runAs: $runAs,
				timezone: $this->cadenceMapper->mirrorTimezone(schedule: $schedule)
			)
		);
		$flow->setEdges($this->definition->edges());
		$flow->setLimits(['maxNodes' => 5, 'maxIterations' => 5]);
		$flow->setApplicationSlug(self::APPLICATION_SLUG);
		$flow->setEnabled((($data['enabled'] ?? false) === true));
		$flow->setOwner((string)($schedule->getOwner() ?? ''));
		$flow->setOrganisation((string)$schedule->getOrganisation());
		$flow->setCreated(new DateTime());
		$flow->setUpdated(new DateTime());

		$mapper->insert($flow);

		try {
			$this->publisher->publishHead(flow: $flow);
		} catch (Throwable $e) {
			// An unpublished mirror is a clock the pin refuses forever. Take
			// the flow back out so the schedule stays on the local dispatcher
			// (the marker was never written), and let syncAll count the miss.
			$this->deleteFlow(flowId: $uuid);
			throw $e;
		}

		$this->scheduleService->markEngineDelegation(schedule: $schedule, flowId: $uuid);

		$this->logger->info(
			sprintf('[hermiq] Schedule %s delegated its clock to flow %s.', (string)$schedule->getUuid(), $uuid)
		);

	}//end mirror()

	/**
	 * Refresh a mirrored schedule's flow when its timing or state drifted.
	 *
	 * A mirror whose flow row is GONE (crashed rollback, manual deletion) is
	 * re-mirrored: the marker is cleared through the sanitised persist and
	 * the next sync pass creates a fresh flow, rather than leaving a
	 * delegated schedule with no clock at all.
	 *
	 * @param ObjectEntity $schedule The mirrored schedule.
	 * @param string $flowId The mirror flow's uuid.
	 *
	 * @return string One of refreshed|skipped.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function refresh(ObjectEntity $schedule, string $flowId): string {
		$mapper = $this->container->get(FlowMapper::class);
		try {
			$flow = $mapper->findByUuid($flowId);
		} catch (Throwable $e) {
			return $this->reclaimFromMissingFlow(schedule: $schedule, flowId: $flowId);
		}

		$wanted = $this->wantedMirror(schedule: $schedule);
		if ($this->storedMirror(flow: $flow) === $wanted) {
			return $this->publishIfUnpublished(flow: $flow, flowId: $flowId);
		}

		$this->redefineMirror(flow: $flow, mirror: $wanted + ['scheduleUuid' => (string)$schedule->getUuid()]);
		return 'refreshed';
	}//end refresh()

	/**
	 * The delegated clock does not exist: take the schedule back so the local
	 * dispatcher covers it, and let the next pass re-mirror.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $flowId The missing mirror flow's uuid.
	 *
	 * @return string The outcome (`refreshed`).
	 */
	private function reclaimFromMissingFlow(ObjectEntity $schedule, string $flowId): string {
		$this->scheduleService->clearEngineDelegation(schedule: $schedule);
		$this->logger->warning(
			sprintf(
				'[hermiq] Schedule %s was delegated to missing flow %s; the local clock takes over until the next sync.',
				(string)$schedule->getUuid(),
				$flowId
			)
		);

		return 'refreshed';

	}//end reclaimFromMissingFlow()

	/**
	 * The mirror a schedule wants: its mapped cron, run-as identity, timezone and enabled state.
	 *
	 * The timezone is part of it so an owner who moves zones gets a refreshed
	 * mirror instead of a cron still read in the old zone.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return array{cron: string, runAs: string, timezone: string, enabled: bool} The wanted mirror.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	private function wantedMirror(ObjectEntity $schedule): array {
		return [
			'cron' => (string)$this->mappedCron(schedule: $schedule),
			'runAs' => (string)$this->resolveRunAs(schedule: $schedule),
			'timezone' => $this->cadenceMapper->mirrorTimezone(schedule: $schedule),
			'enabled' => (($schedule->getObject()['enabled'] ?? false) === true),
		];

	}//end wantedMirror()

	/**
	 * The mirror a flow holds: its cron, its trigger's run-as identity and timezone, and enabled state.
	 *
	 * @param Flow $flow The mirror flow.
	 *
	 * @return array{cron: string, runAs: string, timezone: string, enabled: bool} The stored mirror.
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	private function storedMirror(Flow $flow): array {
		return [
			'cron' => trim((string)($flow->getCron() ?? '')),
			'runAs' => $this->definition->triggerRunAs(nodes: $flow->getNodes()),
			'timezone' => $this->definition->triggerTimezone(nodes: $flow->getNodes()),
			'enabled' => ($flow->getEnabled() === true),
		];

	}//end storedMirror()

	/**
	 * Publish an undrifted mirror whose pin still refuses it: a mirror created
	 * before publishing existed, or a crash between an update and its republish.
	 * Publishing the head makes the engine's clock actually tick.
	 *
	 * @param Flow $flow The mirror flow.
	 * @param string $flowId The mirror flow's uuid.
	 *
	 * @return string The outcome: `refreshed` when published, `skipped` otherwise.
	 */
	private function publishIfUnpublished(Flow $flow, string $flowId): string {
		if ($this->publisher->lacksPublishedVersion(flow: $flow) === false) {
			return 'skipped';
		}

		$this->publisher->publishHead(flow: $flow);
		$this->logger->info(
			sprintf('[hermiq] Mirror flow %s had no published version; published its head.', $flowId)
		);

		return 'refreshed';

	}//end publishIfUnpublished()

	/**
	 * Redefine a drifted mirror. Draft FIRST, update SECOND, publish LAST.
	 * `FlowRunVersionPin` runs the PUBLISHED version, not the flow row, so an update
	 * without a republish would keep firing the old cadence forever. Drafting before
	 * the update flips the head off `published`, which is what lets the no-drift
	 * branch heal a crash between the update and the publish; the old published
	 * version keeps serving in between.
	 *
	 * @param Flow $flow The mirror flow.
	 * @param array{cron: string, runAs: string, timezone: string, enabled: bool, scheduleUuid: string} $mirror The wanted mirror.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/tasks.md#task-2-2
	 */
	private function redefineMirror(Flow $flow, array $mirror): void {
		$this->publisher->draftForRedefinition(flow: $flow);

		$flow->setCron($mirror['cron']);
		$flow->setNodes(
			$this->definition->nodes(
				scheduleUuid: $mirror['scheduleUuid'],
				cron: $mirror['cron'],
				runAs: $mirror['runAs'],
				timezone: $mirror['timezone']
			)
		);
		$flow->setEdges($this->definition->edges());
		$flow->setEnabled($mirror['enabled']);
		$flow->setUpdated(new DateTime());
		$this->container->get(FlowMapper::class)->update($flow);

		$this->publisher->publishHead(flow: $flow);

	}//end redefineMirror()

	/**
	 * Take a schedule's clock back and delete its mirror flow.
	 *
	 * Marker first, flow second (see syncOne). A flow that cannot be
	 * deleted is disabled instead, and either way the schedule is already
	 * back on the local clock.
	 *
	 * @param ObjectEntity $schedule The schedule to take back.
	 * @param string $flowId The mirror flow's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-in-flight-schedules-migrate-and-roll-back
	 */
	public function retire(ObjectEntity $schedule, string $flowId): void {
		$this->scheduleService->clearEngineDelegation(schedule: $schedule);
		$this->deleteFlow(flowId: $flowId);

	}//end retire()

	/**
	 * Delete a mirror flow row; fall back to disabling it.
	 *
	 * @param string $flowId The flow uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/schedules-onto-engine-triggers/specs/schedule-engine-delegation/spec.md#requirement-in-flight-schedules-migrate-and-roll-back
	 */
	public function deleteFlow(string $flowId): void {
		try {
			$mapper = $this->container->get(FlowMapper::class);
			$flow = $mapper->findByUuid($flowId);
		} catch (Throwable $e) {
			// Already gone: exactly the end state a delete wants.
			return;
		}

		try {
			$mapper->delete($flow);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('[hermiq] Could not delete mirror flow %s, disabling it instead: %s', $flowId, $e->getMessage()),
				['exception' => $e]
			);
			try {
				$flow->setEnabled(false);
				$mapper->update($flow);
			} catch (Throwable $inner) {
				$this->logger->error(
					sprintf('[hermiq] Could not disable mirror flow %s either: %s', $flowId, $inner->getMessage()),
					['exception' => $inner]
				);
			}
		}//end try

	}//end deleteFlow()

}//end class
