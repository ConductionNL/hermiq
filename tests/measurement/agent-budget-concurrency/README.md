# Measurement: agent budget under concurrency, tool grants under delegation

Not wired into any test suite. Question A measured on 14 Dec 2026 (results-a-2026-12-14.jsonl); question B measured the same day (results-b-2026-12-14.md, measure-b.php, stub-ollama-tool.php); the fail-open probe (measure-failopen.php) could not reach the fail-open path without a code hook.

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

Where the stub plugs in: `ProviderFactory::createChatDriver()` resolves `chatProvider`; the `ollama` driver
(`createOllamaDriver()`, lib/Service/Llm/ProviderFactory.php ~2412) needs only `ollamaConfig.url` and no key, and calls
`<url>/api/`. A `php -S 127.0.0.1:11434 stub.php` that answers `/api/chat` with a fixed message and fixed
`prompt_eval_count` / `eval_count` gives every model call a fixed token cost through the real driver.

To do (next run):
1. That stub (`stub-ollama.php`), with the token cost per call read from an environment variable.
2. Fixtures: an organisation budget with hard cap C, a parent agent with `hermiq.delegateAgent`, N target agents.
3. Drive `delegateMany()` with N = 1, 2, 4, 8 parts, five repetitions; run the queued `DelegatedRunJob`s in
   separate `php cron.php` processes started together; read the recorded spend from the AuditTrail.
4. Once with `matchingBudgetsSystemWide()` forced to throw (fail-open path).
5. Question B: parent grants P, target grants S = P + T; let the target call T, inline and via the job.

## Run it (question A)

1. Nextcloud 34 on PostgreSQL 16 (SQLite cannot take the concurrent cron processes: the driver's own bootstrap
   exits silently while they run), OpenRegister and hermiq enabled, `occ background:cron`.
2. `STUB_LOG=/tmp/stub.log php -S 127.0.0.1:11434 stub-ollama.php`
3. `occ config:app:set hermiq llm --value='{"chatProvider":"ollama","ollamaConfig":{"url":"http://127.0.0.1:11434","chatModel":"stub"}}'`
   and `occ config:system:set allow_local_remote_servers --value=true --type=boolean`
4. `STUB_LOG=/tmp/stub.log ./run-a.sh <nextcloud root> 150 5`; `php measure-a.php <root> 1 150 control` for the positive control.

`measure-a.php` creates fresh agents per repetition, a parent Schedule as the anchor, moves the organisation budget's
`tokenLimit` to current usage + C, pushes a delegation frame and calls `DelegationService::delegateMany()`.
Actual spend = stub calls x cost; recorded spend = `BudgetService::status()` before and after.
