# Measurement: agent budget under concurrency, tool grants under delegation

Not wired into any test suite. Work in progress: no numbers yet. Nothing here is a result.

## Status (14 Dec 2026, first run)

Done:
- Stack that the harness runs against, built in the cloud sandbox:
  `cp -a /opt/nextcloud-34 ~/nextcloud`, `php occ maintenance:install --database sqlite --admin-user admin --admin-pass admin`,
  OpenRegister main (4a9dae9c) and hermiq main (04143e1) with `bash ~/st/bin/composer-cloud.sh <checkout>`,
  symlinked into `~/nextcloud/apps/`, `occ app:enable openregister`, `occ app:enable hermiq`: both enable.
- The code paths the harness must drive, read on hermiq 04143e1:
  - `DelegationService::delegateMany()` gates every part (`gate()`, which calls `checkBudget()` ->
    `BudgetService::isBlocked()`) BEFORE any part runs; with 2+ passing parts and `maxParallel() >= 2` the parts are
    stored as DelegatedRun records and run by `DelegatedRunJob` (queued job, separate cron process) via
    `runStoredPart()` -> `runStored()` -> `ScheduleService::runAgentAsOwner()`.
  - `BudgetService::status()` computes usage from run AuditTrail entries in the period window, scoped by the
    budget's schedules (`loadScheduleUuidsForScope()`); there is no reservation. `isBlocked()` returns false when
    the budget read throws.
  - Whether a model call inside a running sub-task re-checks the budget: `Engine/ReferenceAnswerRound.php:326`
    calls `isBlocked()`; which rounds go through it is still to be traced.
  - Tool grants: the sub-agent runs as its own agent (`runAgentAsOwner(agentId: target)`), with its own grants;
    `effectiveReachFor()` reports the max reach of the target's grants. Whether a parent's grant set P limits
    the target is not visible in `gate()`; question B needs the run, not this reading.

To do (next run):
1. A stub model provider that answers a fixed text at a fixed, configurable token cost (no network, no keys).
2. Fixtures: an organisation budget with hard cap C, a parent agent with `hermiq.delegateAgent`, N target agents.
3. Drive `delegateMany()` with N = 1, 2, 4, 8 parts, five repetitions; run the queued `DelegatedRunJob`s in
   separate `php cron.php` processes started together; read the recorded spend from the AuditTrail.
4. Once with `matchingBudgetsSystemWide()` forced to throw (fail-open path).
5. Question B: parent grants P, target grants S = P + T; let the target call T, inline and via the job.
