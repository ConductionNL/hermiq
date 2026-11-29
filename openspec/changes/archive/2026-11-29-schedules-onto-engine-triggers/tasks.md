# Tasks: schedules-onto-engine-triggers

## Phase 1: the seam, the clock hand-off, oversight (this change)

- [x] 1.1 Declare `engineFlowId` on the Schedule schema (bump schema version)
      so the write-back survives OpenRegister's undeclared-property drop.
- [x] 1.2 `hermiq.schedule-dispatch` flow node: loads the schedule, refuses a
      stale or disabled delegation, re-enters `ScheduleService::runNow()`.
      Registered in `HermiqFlowNodeListener`.
- [x] 1.3 `ScheduleFlowBridge`: eligibility (5-field timezone-safe cron,
      expressible intervals, resolvable identity, organisation present),
      mirror/refresh/retire, `syncAll()`. Flow rows carry app, organisation,
      owner and `applicationSlug=hermiq-schedules`.
- [x] 1.4 `ScheduleService`: `markEngineDelegation()` / `clearEngineDelegation()`
      reusing the existing sanitised persist; `findDueSchedules()` skips
      `nextRun` due-ness for delegated schedules (retry due-ness kept).
- [x] 1.5 `ScheduleTask` arms on every tick: `syncAll()` before dispatch,
      failure-isolated so a bridge error never blocks the tick.
- [x] 1.6 Oversight: `TenantKillSwitchCheck` + registration listener on
      `RegisterFlowOversightEvent`, guarded on the class existing.
- [x] 1.7 Migration: `MirrorSchedulesToEngineFlows` repair step (idempotent)
      and `occ hermiq:schedules:rollback-flow-mirror` (with `--dry-run`),
      both registered in `appinfo/info.xml`.
- [x] 1.8 Stubs matched to the real OpenRegister signatures (`FlowMapper`
      delete/findByUuid, `RegisterFlowOversightEvent`, `IFlowOversightCheck`,
      `FlowRun`/`FlowRunMapper`) and unit tests for the bridge, the node, the
      check, the repair step and the rollback command.
- [x] 1.9 Publish the mirror flow's head (`FlowVersionService` via the
      container, guarded on the class existing). Found on the rig: the engine's
      `FlowRunVersionPin` refuses every scheduled dispatch of an unpublished
      flow, so a mirror that is only inserted never ticks. Create path: insert,
      publish, mark; a publish failure deletes the flow and the schedule keeps
      its local clock. Refresh path: draft, update, publish, because the engine
      runs the pinned published version, not the flow row; a crash in between
      leaves an unpublished head the next pass heals. The undrifted branch
      publishes any unpublished head, healing pre-publish mirrors. Stubs
      (`FlowVersion`, `FlowVersionService`) model the pin's contract so a
      bridge that skips publishing fails its tests.

## Phase 2: the shapes the engine cannot time yet (staged)

- [x] 2.1 `kind=once` onto `FlowTimerService`: arm a one-shot timer at
      `runAt` whose expiry queues the mirror flow; cancel on schedule
      disable/delete. Needs a subject contract for ownerless timers.
      - 2026-11-28: built on OpenRegister main's timer service. The subject contract:
        subject type `object`, subject uuid the schedule, `appId` hermiq, purpose `expiry`,
        legal effect `none` (advisory, OpenRegister applies no outcome), metadata
        `hermiq.scheduleId`/`runAt` (`ScheduleOnceTimer`). No mirror flow: the firing
        re-enters `ScheduleService::runNow()` directly (`ScheduleTimerFiredListener` on
        `FlowTimerFiredEvent`), which is what the mirror's dispatch step does, so every
        gate still applies. The timer anchors one hour before `runAt` with a one-hour
        wall-clock SLA (OpenRegister budgets in whole units of at least 1); a calendar with
        service hours would bend that, so `arm()` cancels a timer that would not fire at
        `runAt` and the schedule stays local. `ScheduleOnceTimerSync` runs on the tick:
        arms future enabled once schedules (marker `engineTimerId`, register v0.84.0),
        re-arms a moved `runAt`, takes the clock back marker-first when the schedule is
        disabled, edited away from once, its timer is no longer armed, or an armed timer
        was not fired within an hour of `runAt`. A deleted schedule's timer fires into a
        listener that finds no schedule and runs nothing. Tests: `ScheduleOnceTimerTest`,
        `ScheduleOnceTimerSyncTest`, `ScheduleTimerFiredListenerTest`,
        `ScheduleServiceTest::testAOnceScheduleOnItsTimerIsNotDueByNextRun`,
        `testMarkAndClearEngineTimerPersistTheMarker`, `ScheduleTaskTest::testTheTickArmsOnceTimersBeforeDispatching`.
        Live 2026-11-28 (NC 34, PostgreSQL 16, OpenRegister main c5e58018): the tick armed one
        timer (armed, expiry/none, subject object = the schedule, fire_at = runAt 19:21:00Z,
        anchor 18:21:00Z) and a second tick kept it without dispatching; FlowTimerWorker fired
        it at 19:21:07Z, the listener ran runNow() and the schedule was consumed (enabled false;
        the agent turn itself failed only for want of an AI provider in the sandbox); the next
        tick cleared the marker. A moved runAt re-armed on a new timer and cancelled the old
        one; disabling cleared the marker and cancelled the timer.
- [x] 2.2 Timezone-sensitive crons: either a `timezone` config key on
      `openregister.trigger-schedule` (OpenRegister change) or per-firing
      evaluation in the owner's timezone; until then they stay local.
      - 2026-11-25: OpenRegister main reads the key (`TriggerScheduleNode::CONFIG_TIMEZONE`,
        `FlowScheduleService::timezoneOf()`). `ScheduleCadenceMapper` mirrors a sensitive
        5-field cron when that constant is defined and the owner's zone is a known
        identifier (`mirrorTimezone()`); `ScheduleMirrorDefinition::nodes()` writes it on
        the trigger, the bridge compares it so a zone change refreshes the mirror. Tests:
        `ScheduleCadenceMapperTest`, `ScheduleFlowBridgeTest::testASensitiveCronMirrorsWithTheOwnersZone`,
        `testAZoneDriftRedefinesTheMirror`.
- [x] 2.3 Inexpressible intervals via timer re-arm chains.
      - 2026-11-28: `ScheduleOnceTimerSync` also times an interval no 5-field cron expresses
        (`ScheduleCadenceMapper::mappedCron()` null): one timer at `nextRun`, same subject
        contract and `engineTimerId` marker as a once schedule. The firing runs `runNow()`
        through `ScheduleTimerFiredListener` (unchanged), which moves `nextRun` one interval on;
        the next pass takes the fired link back marker-first and arms the next at the new
        `nextRun`. A link whose `nextRun` did not move into the future, or an open retry, hands
        the clock back to the local tick; an interval edited into an expressible one loses its
        timer and mirrors as a flow. Rolling semantics are kept (no alignment shift). Tests:
        `ScheduleOnceTimerSyncTest::testAnInexpressibleIntervalIsArmedAtItsNextRun`,
        `testAFiredLinkIsFollowedByTheNextOne`, `testAFiredLinkThatDidNotMoveHandsTheClockBack`,
        `testAnArmedLinkIsKeptMovedOrRetired`, `testThePassSkipsAnExpressibleInterval`,
        `ScheduleCadenceMapperTest::testTheGapReasonNamesTheTimerForAnInexpressibleInterval`.
- [x] 2.4 Retry re-arming through the engine, so a delegated schedule's
      backoff no longer needs the local tick.
      - 2026-11-28: `ScheduleRetryTimerSync` (on the mirror pass, after the once sync) arms one
        timer at `retryState.nextAttemptAt` for an enabled, flow-delegated schedule (`engineFlowId`)
        with an open retry sequence and no occurrence timer, and records it as `engineRetryTimerId`
        (register v0.85.0, Schedule 0.7.0). `ScheduleOnceTimer::arm()` names the clock in
        `metadata.hermiq.clock` (`occurrence` or `retry`); `ScheduleTimerFiredListener` checks a
        retry firing against `engineRetryTimerId` and runs it through `runNow()`, which keeps
        the attempt count, backoff, success and dead-letter bookkeeping. `findDueSchedules()` skips
        retry due-ness while the marker is set. A fired timer is followed by the next attempt
        while the sequence is open; a closed sequence, a rolled-back mirror or a timer unfired an
        hour past its attempt clears the marker first and cancels second. Only flow-delegated
        schedules qualify: OpenRegister cancels per subject, so one schedule never holds two
        hermiq timers. Tests: `ScheduleRetryTimerSyncTest` (7),
        `ScheduleTimerFiredListenerTest::testARetryTimerIsMatchedAgainstTheRetryMarker`,
        `ScheduleServiceTest::testADueRetryOnItsRetryTimerIsNotDueLocally`,
        `testMarkAndClearEngineRetryTimerPersistTheMarker`,
        `ScheduleOnceTimerTest::testARetryTimerNamesItsClock`,
        `ScheduleFlowBridgeTest::testThePassHandsItsSchedulesToTheRetryTimerSync`.

## Phase 3: retire the local clock (staged)

- [x] 3.1 Sweep orphaned mirror flows from the flow side (schedule deleted in
      the UI) instead of waiting for the node's loud refusal.
- [x] 3.2 Every shape has an engine home; keep `nextRun` due-selection in
      `findDueSchedules()` only as the fallback for schedules the engine cannot
      take, and keep `ScheduleTask` as the sync pass plus that fallback.
      - 2026-11-29: amended per the coordinator's decision of 29 Nov (option a,
        COORDINATOR-QUEUE 00:54Z): dropping the local clock would make an
        ineligible schedule (no organisation, no live acting identity, a failed
        mirror publish, an open retry without a retry timer, a rolled-back
        mirror) silently never run. Requirement "The local tick is the fallback
        clock for schedules the engine cannot take". `isDueAt()` already
        selects only clocks no engine marker owns. Tests:
        `ScheduleServiceTest::testAnUndelegatedScheduleKeepsTheLocalClock`, plus
        the existing `testDelegatedScheduleIsNotDueByNextRun`,
        `testAOnceScheduleOnItsTimerIsNotDueByNextRun`,
        `testADueRetryOnItsRetryTimerIsNotDueLocally`.
- [x] 3.3 Move `nextRun` display derivation to the engine's schedule state so
      the UI reads one clock.
      - 2026-11-29: OpenRegister gains a side-effect-free read,
        `FlowScheduleService::nextRuns()` (openregister#11423, REQ-SCH-005).
        `ScheduleEngineNextRunSync` runs last on the bridge pass: for every
        enabled flow-delegated schedule whose stored `nextRun` differs from the
        engine's, it writes the engine's instant through
        `ScheduleService::markEngineNextRun()` (UTC, nothing else changes), so the
        list, the MCP tools and the occurrence claim read the clock that fires.
        Local-clock and timer schedules keep hermiq's own `nextRun`; an
        OpenRegister without the read changes nothing (guarded on the method).
        Requirement "A delegated schedule shows the engine's next run". Tests:
        `ScheduleEngineNextRunSyncTest` (4),
        `ScheduleFlowBridgeTest::testThePassHandsItsSchedulesToTheEngineNextRunSync`,
        `ScheduleServiceTest::testMarkEngineNextRunWritesTheEnginesClock`.
        Takes effect once OpenRegister ships #11423.
        Live 2026-11-29 (sandbox NC 34, PostgreSQL 16, OpenRegister main + #11423,
        hermiq this branch): a `0 7 * * *` schedule stored with `nextRun` 06:00Z
        mirrored on the first tick (flow `engineFlowId` set); the second tick
        wrote the engine's next run, 07:00Z, equal to `FlowScheduleService::nextRuns()`
        for that flow, and the read recorded no `flow_sched_last_*` value.
