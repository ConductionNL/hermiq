# schedule-engine-delegation Specification

**OpenSpec changes:** `schedules-onto-engine-triggers`: DONE. Schedule clocks move onto OpenRegister's flow engine: cron and expressible intervals as mirror flows, once schedules, inexpressible intervals and delegated retries on one-shot timers, the local tick kept as the fallback clock, and the displayed next run read from the engine.

## Purpose
How hermiq hands each schedule's clock to OpenRegister's engine, keeps exactly one clock per occurrence, and falls back to its own tick for schedules the engine cannot take.

## Requirements

### Requirement: Eligible schedules delegate their clock to the engine

Every enabled Schedule whose cadence a 5-field, timezone-safe cron expression
can carry SHALL be mirrored as one OpenRegister flow consisting of a schedule
trigger node, a `hermiq.schedule-dispatch` node and an end node. The mirrored
schedule SHALL carry the flow's uuid in `engineFlowId`, and the app-local
dispatcher SHALL NOT select it as due by `nextRun` while that marker is set.

The bridge SHALL publish the mirror flow's head when OpenRegister carries flow
versioning: the engine's version pin refuses every scheduled dispatch of an
unpublished flow, so an unpublished mirror is a clock that never ticks. The
marker SHALL be written only after a successful publish; a publish failure
SHALL remove the flow again and leave the schedule on its local clock. When a
refresh changes the mirrored definition, the bridge SHALL republish, because
the engine runs the pinned published version, not the flow row. A sync pass
SHALL publish the head of any mirrored, undrifted flow that lacks a published
version, so mirrors created before publishing existed heal without a manual
publish.

#### Scenario: A cron schedule is mirrored and leaves the local clock

- **GIVEN** an enabled `kind=cron` schedule with a 5-field cadence expression
- **WHEN** the bridge syncs
- **THEN** a flow exists with `trigger=schedule`, the schedule's cron and a
  trigger-node `runAs`, and the schedule stores that flow's uuid in
  `engineFlowId`
- **AND** the local dispatcher no longer selects the schedule as due by
  `nextRun`
- @e2e exclude covered by ScheduleFlowBridgeTest::testSyncMirrorsAnEligibleSchedule (phpunit)

#### Scenario: A pending retry still fires locally

- **GIVEN** a mirrored schedule with an open `retryState` whose
  `nextAttemptAt` has passed, and no retry timer (`engineRetryTimerId`) owning it
- **WHEN** the local tick selects due schedules
- **THEN** the schedule is selected, so an open retry sequence is never
  dropped by delegation
- @e2e exclude covered by ScheduleServiceTest::testDelegatedScheduleWithDueRetryStillFires (phpunit)

#### Scenario: An inexpressible shape stays local

- **GIVEN** an enabled `kind=once` schedule, or an interval no 5-field cron
  expresses
- **WHEN** the bridge syncs
- **THEN** no flow is created; the schedule waits on a one-shot timer where
  the timer surface exists, and otherwise stays on the local dispatcher
@e2e exclude covered by ScheduleCadenceMapperTest::testTheGapReasonNamesTheTimerForAnInexpressibleInterval and ScheduleFlowBridgeTest::testTimezoneSensitiveCronStaysLocal (phpunit)

#### Scenario: A mirrored flow is published so the engine will run it

- **GIVEN** an eligible, unmirrored schedule on an OpenRegister with flow
  versioning
- **WHEN** the bridge mirrors it
- **THEN** the mirror flow has a published version before `engineFlowId` is
  written, so the version pin accepts the first trigger tick
- **AND** if publishing fails, the flow is removed, no marker is written, and
  the schedule stays on the local dispatcher
- @e2e exclude covered by ScheduleFlowBridgeTest::testMirrorPublishesBeforeTheMarkerIsWritten (phpunit)

#### Scenario: A changed cadence lands as a new published version

- **GIVEN** a mirrored schedule whose cron, `runAs` or enabled flag drifted
  from its flow
- **WHEN** the bridge refreshes the mirror
- **THEN** the flow's head is republished, so the engine fires the new
  definition instead of the old pinned version

@e2e exclude {backend delegation seam; requires a live OpenRegister flow
engine, which CI does not install. Verified by unit tests against
signature-matched stubs and live on a dual-app instance.}

### Requirement: A mirrored run declares and re-enters its governed identity

The bridge SHALL write the trigger node's `runAs` as the identity the run
already acts as: the bound agent's `actingUser` when it names a live user,
otherwise the schedule owner. A schedule whose resolved identity names no
live user SHALL NOT be mirrored. The dispatch node SHALL execute through
`ScheduleService::runNow()`, so the kill switch, budget cap, approval gate,
retry bookkeeping, delivery and run audit apply unchanged.

#### Scenario: runAs is the resolved acting identity

- **GIVEN** a schedule owned by `alice` bound to an agent whose `actingUser`
  is the live user `svc-runner`
- **WHEN** the bridge mirrors it
- **THEN** the trigger node's `runAs` is `svc-runner`
- @e2e exclude covered by ScheduleFlowBridgeTest::testResolveRunAsPrefersLiveActingUser (phpunit)

#### Scenario: A gated occurrence still gates

@e2e exclude covered by HermiqScheduleDispatchNodeTest::testGateSkipIsAStepSuccessWithTheGateStatus (phpunit)

- **GIVEN** a mirrored schedule with `requiresApproval=true`
- **WHEN** the engine fires the dispatch node
- **THEN** the run does not execute and a single pending Approval is ensured,
  exactly as on a tick

#### Scenario: A stale mirror refuses to fire

@e2e exclude covered by HermiqScheduleDispatchNodeTest::testStaleDelegationRefusesAndDisablesTheFlow (phpunit)

- **GIVEN** a flow whose schedule no longer carries that flow's uuid in
  `engineFlowId`
- **WHEN** the dispatch node executes
- **THEN** the step fails loudly and does not run the agent

@e2e exclude {backend delegation seam; requires a live OpenRegister flow
engine, which CI does not install. Verified by unit tests against
signature-matched stubs and live on a dual-app instance.}

### Requirement: The tenant kill switch reaches every hermiq flow hop

hermiq SHALL register an oversight check with OpenRegister's
`FlowOversightRegistry` discovery event. The check SHALL veto any `hermiq.*`
node hop whose run belongs to an organisation with an engaged TenantControl
kill switch, SHALL veto a `hermiq.*` hop it cannot attribute while any kill
switch is engaged, and SHALL consent to all other hops.

#### Scenario: An engaged organisation's hop is vetoed

@e2e exclude covered by OrganisationKillSwitchCheckTest::testVetoesAnEngagedOrganisationsHop (phpunit)

- **GIVEN** an organisation whose TenantControl kill switch is engaged
- **WHEN** the engine asks the check before a `hermiq.agent-step` hop of that
  organisation's run
- **THEN** the check vetoes with a reason naming the kill switch

#### Scenario: Other apps' hops are not hermiq's to veto

@e2e exclude covered by OrganisationKillSwitchCheckTest::testConsentsToNonHermiqHops (phpunit)

- **GIVEN** any engaged kill switch
- **WHEN** the engine asks the check before a non-hermiq node hop
- **THEN** the check consents

@e2e exclude {oversight veto seam inside OpenRegister's engine walk; CI does
not install the engine. Verified by unit tests against signature-matched
stubs and live on a dual-app instance.}

### Requirement: In-flight schedules migrate and roll back

An idempotent post-migration repair step SHALL mirror every already-eligible
schedule, skipping any schedule that carries `engineFlowId`. The command
`occ hermiq:schedules:rollback-flow-mirror` SHALL clear each schedule's
marker and then delete its mirror flow, returning the clock to the app-local
dispatcher.

#### Scenario: The repair step is idempotent

- **GIVEN** schedules already mirrored by a previous run
- **WHEN** the repair step runs again
- **THEN** no second flow is created for any of them
- @e2e exclude covered by ScheduleFlowBridgeTest::testSyncSkipsAnUndriftedMirror (phpunit)

#### Scenario: Rollback restores the local clock

- **GIVEN** mirrored schedules
- **WHEN** the rollback command runs
- **THEN** every `engineFlowId` is cleared, every mirror flow is deleted, and
  the local dispatcher selects the schedules as due by `nextRun` again

@e2e exclude {upgrade-time repair step and occ command; no browser surface.
Verified by unit tests.}

### Requirement: The local tick is the fallback clock for schedules the engine cannot take

Every schedule shape has an engine home: a timezone-safe cron or expressible
interval rides a mirror flow (`engineFlowId`), a once schedule or an
inexpressible interval rides a one-shot timer (`engineTimerId`), and an open
retry on a mirrored schedule rides a retry timer (`engineRetryTimerId`). The
app-local dispatcher SHALL keep selecting a schedule as due by `nextRun` (and
an open retry by `nextAttemptAt`) ONLY while no engine marker owns that clock.
That is the fallback for a schedule the bridge could not hand over: no
organisation, no resolvable acting identity, a failed mirror publish, an open
retry without a retry timer, or a schedule the rollback command returned. The
local tick SHALL NOT be removed while such a fallback exists, so no enabled
schedule silently stops running; `ScheduleTask` keeps both the sync pass and
the fallback dispatch.

#### Scenario: An ineligible schedule keeps running on the local clock

- **GIVEN** an enabled schedule whose `nextRun` has passed and which carries
  no `engineFlowId`, `engineTimerId` or `engineRetryTimerId` (for example
  because its organisation is missing)
- **WHEN** the local tick selects due schedules
- **THEN** the schedule is selected and dispatched
- @e2e exclude covered by ScheduleServiceTest::testAnUndelegatedScheduleKeepsTheLocalClock (phpunit)

#### Scenario: An engine-owned clock is never selected locally

- **GIVEN** an enabled schedule whose `nextRun` has passed and which carries
  an engine marker for that clock
- **WHEN** the local tick selects due schedules
- **THEN** the schedule is not selected, so one occurrence has one clock

@e2e exclude {backend due-selection inside the background tick; no browser
surface. Verified by unit tests.}
- @e2e exclude covered by ScheduleServiceTest::testDelegatedScheduleIsNotDueByNextRun (phpunit)

### Requirement: A once schedule waits on the engine's one-shot timer

An enabled `kind=once` schedule whose `runAt` lies in the future, that has an
organisation, a live acting identity and no open retry sequence, SHALL wait
on exactly one OpenRegister business timer (subject type `object`, subject
the schedule's uuid, `appId` hermiq, purpose `expiry`, legal effect `none`)
that fires at `runAt`, and SHALL carry that timer's uuid as `engineTimerId`.
While the marker is set the app-local dispatcher SHALL NOT select the
schedule as due by `nextRun`. When the timer fires, hermiq SHALL run the
schedule through the same governed `runNow()` path, and SHALL refuse a firing
whose schedule is gone, disabled or no longer names that timer. Taking the
clock back SHALL clear the marker before cancelling the timer. A timer that
would not fire at `runAt` SHALL be cancelled and the schedule left local.

#### Scenario: A future once schedule is armed on the engine

- **GIVEN** an enabled once schedule with `runAt` tomorrow 09:00 UTC
- **WHEN** the dispatch tick syncs
- **THEN** one timer is armed for it, firing at 09:00 UTC, its uuid is stored
  as `engineTimerId`, and the local dispatcher no longer selects it by `nextRun`
- @e2e exclude covered by ScheduleOnceTimerSyncTest::testAFutureOnceScheduleIsArmedAtItsRunAt (phpunit)

#### Scenario: The firing runs the schedule once, through every gate

@e2e exclude covered by HermiqScheduleDispatchNodeTest::testDispatchRunsOnceAndAnnotatesItems (phpunit)

- **GIVEN** an armed once schedule
- **WHEN** its timer fires
- **THEN** `runNow()` runs the occurrence (kill switch, budget, approval,
  delivery and audit apply) and the schedule is consumed

#### Scenario: A leftover timer never gives a schedule a second clock

- **GIVEN** a timer whose schedule now names another timer, or none
- **WHEN** it fires
- **THEN** nothing runs
- @e2e exclude covered by ScheduleTimerFiredListenerTest::testALeftoverTimerOrDisabledScheduleRunsNothing (phpunit)

#### Scenario: A disabled or moved schedule is taken back or re-armed

- **GIVEN** an armed once schedule
- **WHEN** it is disabled, or its `runAt` moves
- **THEN** the marker is cleared and the timer cancelled; a moved, still
  future `runAt` is armed again on a new timer

@e2e exclude {background timer and dispatch tick; no browser surface.
Verified by unit tests.}

### Requirement: An inexpressible interval rides a re-armed one-shot timer

An enabled `kind=interval` schedule whose interval has no 5-field cron form
(for example 90 minutes), whose `nextRun` lies in the future, that has an
organisation, a live acting identity and no open retry sequence, SHALL wait
on exactly one OpenRegister business timer with the same subject contract as
a once schedule, firing at `nextRun`, and SHALL carry that timer's uuid as
`engineTimerId`. When the timer fires, hermiq SHALL run the schedule through
the governed `runNow()` path, which moves `nextRun` one interval on; the next
sync pass SHALL take the fired timer back (marker first) and arm the next
timer at the new `nextRun`. A fired timer whose `nextRun` did not move into
the future SHALL hand the clock back to the app-local dispatcher. An interval
that a cron can express SHALL never get a timer, and a timer it still carries
SHALL be taken back.

#### Scenario: A 90-minute interval is armed at its nextRun

- **GIVEN** an enabled 90-minute interval schedule with `nextRun` tomorrow 09:00 UTC
- **WHEN** the dispatch tick syncs
- **THEN** one timer is armed for it, firing at 09:00 UTC, and its uuid is
  stored as `engineTimerId`
- @e2e exclude covered by ScheduleOnceTimerSyncTest::testAnInexpressibleIntervalIsArmedAtItsNextRun (phpunit)

#### Scenario: A fired link is followed by the next one

- **GIVEN** an interval schedule whose timer fired and whose run moved
  `nextRun` to 10:30 UTC
- **WHEN** the dispatch tick syncs
- **THEN** the marker is cleared, the fired timer released, and a new timer is
  armed at 10:30 UTC
- @e2e exclude covered by ScheduleOnceTimerSyncTest::testAFiredLinkIsFollowedByTheNextOne (phpunit)

#### Scenario: A link that did not move hands the clock back

- **GIVEN** an interval schedule whose timer fired while its `nextRun` stayed
  in the past, or that has an open retry sequence
- **WHEN** the dispatch tick syncs
- **THEN** the marker is cleared, no timer is armed, and the local dispatcher
  fires the occurrence by `nextRun`
- @e2e exclude covered by ScheduleOnceTimerSyncTest::testAFiredLinkThatDidNotMoveHandsTheClockBack (phpunit)

#### Scenario: An expressible interval is the mirror flow's

- **GIVEN** an interval schedule edited from 90 to 60 minutes while it waits on a timer
- **WHEN** the dispatch tick syncs
- **THEN** the timer is taken back and the schedule mirrors as a flow

@e2e exclude {background timer and dispatch tick; no browser surface.
Verified by unit tests.}

### Requirement: A delegated schedule's retry waits on the engine's one-shot timer

An enabled schedule whose occurrences an engine flow fires (`engineFlowId`),
that holds no occurrence timer (`engineTimerId`), has an organisation and a
live acting identity, and carries an open retry sequence whose
`retryState.nextAttemptAt` lies in the future, SHALL wait for that attempt on
exactly one OpenRegister business timer (the same subject contract, with
`metadata.hermiq.clock` `retry`) that fires at `nextAttemptAt`, and SHALL
carry the timer's uuid as `engineRetryTimerId`. While the marker is set the
app-local dispatcher SHALL NOT select the schedule as due by
`nextAttemptAt`. When the timer fires, hermiq SHALL run the attempt through
the governed `runNow()` path, and SHALL refuse a firing whose schedule no
longer names that timer as `engineRetryTimerId`. The retry bookkeeping
(attempt count, backoff, success, dead-letter) SHALL stay hermiq's. A fired
timer SHALL be followed by a timer at the next attempt while the sequence is
open with a future attempt; otherwise, and when the sequence closes or the
schedule stops being delegated, the marker SHALL be cleared before the timer
is cancelled, and the local dispatcher SHALL own the retry again.

#### Scenario: A delegated schedule's next attempt is armed on the engine

- **GIVEN** a mirrored schedule whose run failed, with `retryState.nextAttemptAt`
  ten minutes from now
- **WHEN** the dispatch tick syncs
- **THEN** one retry timer is armed for it at that moment, its uuid is stored
  as `engineRetryTimerId`, and the local dispatcher no longer selects it by
  `nextAttemptAt`
- @e2e exclude covered by ScheduleRetryTimerSyncTest::testAFutureRetryAttemptIsArmed (phpunit)

#### Scenario: A failed attempt is followed by the next timer

- **GIVEN** a schedule whose retry timer fired and whose attempt failed again,
  moving `nextAttemptAt` on
- **WHEN** the dispatch tick syncs
- **THEN** the marker is cleared, the fired timer released, and a new retry
  timer is armed at the new `nextAttemptAt`
- @e2e exclude covered by ScheduleRetryTimerSyncTest::testAFiredRetryTimerIsFollowedByTheNextAttempt (phpunit)

#### Scenario: A closed or undelegated retry returns to the local tick

- **GIVEN** a schedule carrying a retry timer
- **WHEN** its retry sequence closes, its mirror flow is rolled back, or the
  engine has not fired the timer within an hour of the attempt
- **THEN** the marker is cleared before the timer is cancelled, and an open
  sequence is due locally by `nextAttemptAt` again
- @e2e exclude covered by ScheduleRetryTimerSyncTest::testAMovedAttemptReArmsAndAClosedOrUndelegatedOneRetires (phpunit)

#### Scenario: A retry timer only answers to its own marker

- **GIVEN** a fired retry timer
- **WHEN** its schedule names it only as `engineTimerId`, or not at all
- **THEN** nothing runs

@e2e exclude {background timer and dispatch tick; no browser surface.
Verified by unit tests.}

### Requirement: A delegated schedule shows the engine's next run

While a mirror flow owns a schedule's occurrences (`engineFlowId`), the
schedule's `nextRun` SHALL be the next run OpenRegister's scheduler reports for
that flow, so every reader (the schedule list, the MCP schedule tools, the
occurrence claim) reads the clock that fires the schedule instead of one hermiq
computes from its own cadence. Each sync pass SHALL write the engine's next run
into `nextRun` for every enabled, flow-delegated schedule whose stored instant
differs, and SHALL change nothing else on the schedule. A schedule on the local
fallback clock or on a one-shot timer SHALL keep the `nextRun` hermiq computes.
An OpenRegister that cannot report next runs SHALL leave every `nextRun` as it
is, and a failure writing one schedule SHALL NOT stop the rest.

#### Scenario: A drifted delegated schedule takes the engine's next run

- **GIVEN** an enabled schedule mirrored as a flow whose next run the scheduler
  reports as 07:00 UTC, while the schedule stores 06:00 UTC
- **WHEN** the bridge syncs
- **THEN** the schedule's `nextRun` is 07:00 UTC and its other fields are unchanged
- @e2e exclude covered by ScheduleEngineNextRunSyncTest::testOnlyADriftedDelegatedScheduleTakesTheEnginesNextRun (phpunit)

#### Scenario: Schedules the engine does not time keep their own next run

- **GIVEN** a disabled mirrored schedule, a schedule on the local clock, and a
  schedule whose flow the scheduler does not report
- **WHEN** the bridge syncs
- **THEN** none of their `nextRun` values changes
- @e2e exclude covered by ScheduleEngineNextRunSyncTest::testOnlyADriftedDelegatedScheduleTakesTheEnginesNextRun (phpunit)

#### Scenario: An OpenRegister without the read changes nothing

- **GIVEN** an OpenRegister whose scheduler has no next-run read
- **WHEN** the bridge syncs
- **THEN** no schedule is written

@e2e exclude {background sync pass with no browser surface; the schedule list
only renders the stored `nextRun`. Verified by ScheduleEngineNextRunSyncTest,
ScheduleFlowBridgeTest and ScheduleServiceTest.}
