# Tasks

## 0. Sequencing and the blocking decision

- [x] Land `tool-scope-security-default` first
  - 2026-11-27: landed; archived as `openspec/changes/archive/2026-11-17-tool-scope-security-default/`. The token strategy (D0.1) is still open and still blocks the pool.
- [x] Decide the token strategy (design D0.1) before writing any pool code
  - 2026-11-29 (FINISH-ORDER.md DECISIONS): option (a), a fresh run token per turn with the default lifetime, consumed when the turn ends; no token lifetime widened. Pool key amended to (conversation, agent, user, model); a pooled hit is sent only the messages after the process's last turn; any non-extension spawns fresh. Spec REQ amended to 'no state crosses conversations'. PHP half: `CliRunTokens::consumeTurnToken()` consumes every turn's token, the pooled TTL override is gone, `ProviderFactory::poolKeyFor()` keys on the user too (`CliRunTokensTest`, `ProviderFactoryCliTurnTest`).

Acceptance criteria:
- Pooling a process that holds a stale, over-broad tool set is strictly worse than spawning a correct one each time.
- The per-run bearer token is written into the MCP config the CLI reads AT STARTUP, so a process that outlives its turn holds a consumed token. Recommended start is D0.1 option 2 — re-handshake per turn with a fresh token, banking ~4 s of the ~5 s at zero governance cost. Option 1 (token lifetime follows the process) widens the leak window per-run minting exists to narrow and needs the security owner, not this change.
- A wrong choice here fails as "the model has no tools" — silent, and already the shape of two bugs in this codebase.

## 1. Pool the process

- [x] Switch the anthropic provider from `-p` one-shot to `--input-format stream-json` + `--output-format stream-json`
  - 2026-11-29: `PROVIDERS.anthropic.streamArgs()` (same governed lockdown argv, stream-json in and out, `--verbose`); a pooled turn runs on it, the one-shot `-p` argv stays as the cold path (`runner.pool.test.js`, stub CLI in stream-json mode).
- [x] Add a process pool in `exapp/llm-runner` keyed by (agent, user)
  - 2026-11-29: `src/pool.js`, keyed by Hermiq's hashed (conversation, agent, user, model) per the 29 Nov decision; `ProviderFactory::poolKeyFor()` keys on the user too. A pooled process gets only loopback addresses: `src/relay.js` presents the CURRENT turn's run token on its egress CONNECTs and the current turn's MCP bearer on its MCP requests, refuses both between turns and closes the turn's tunnels when it ends (`pool.test.js`, `relay.test.js`).
- [x] Dispatch a turn as a newline-delimited `{"type":"user","message":{…}}` frame to a live process
  - 2026-11-29: a pooled hit writes ONE frame with only the messages after the process's last turn; a history that is not a strict extension (edit, regenerate, delete) reaps the process and spawns a fresh one with the whole history (`pool.test.js`).
- [x] Bound the pool and reap idle processes
  - 2026-11-29: `RUNNER_POOL_MAX` (8), idle reap `RUNNER_POOL_IDLE_MS` (300 s), hard cap `poolLifetimeSeconds` from Hermiq; a full pool evicts the least recently used idle process, a full pool of busy ones sends the turn cold, a busy process is never queued behind (`pool.test.js`).

Acceptance criteria:
- The mechanism is verified, not assumed: a probe against the real binary reached `{"type":"system","subtype":"init"}` at **1676 ms** and the process stayed alive for further stdin frames (design D0).
- A second user is never routed to another user's process. A live process holds resolved credentials, and the personal-scope contract makes that a leak rather than a cache hit.
- An unattributable turn takes the cold path.

## 2. Keep the guarantees a fresh process gave for free

- [ ] Prove no conversation state crosses turns, using a distinctive token
  - 2026-11-29: routing is proven against the stub CLI (another conversation never reaches the first one's process, a hit is not re-sent earlier turns: `pool.test.js`, `runner.pool.test.js`); the canary proof needs the real `claude` binary and a Claude subscription token, so it stays open for a live run.
  - 2026-12-27: the stub-level proof is in: a distinctive token in one conversation never reaches another conversation's process or answer (`pool.test.js`). The task stays open for the live canary run.
- [x] Invalidate an agent's pooled processes when its grants change, immediately — not at idle reap
  - 2026-11-29: `AgentPoolInvalidationListener` (agent update that changes `tools`, or agent delete) → `CliPoolInvalidator` → runner `POST /pool/invalidate` with the agent's hashed tag, which reaps its processes busy or not; every pooled turn sends that tag as `poolAgent` (`AgentPoolInvalidationListenerTest`, `CliPoolInvalidatorTest`, `pool.test.js`).
- [x] Reap a process on repeated `api_retry` with `error_status: 401`
  - 2026-11-29: two `api_retry` 401s reap the process and fail the turn at once; it is not retried cold, which would fail the same way (`pool.test.js`).
- [x] Fall back to spawning on any pool miss, unhealthy process, or dispatch failure
  - 2026-11-29: a failed spawn, a process that exits or cannot be written before it answers, and a reaped process all fall back to the cold one-shot spawn and are counted as `fallbacks`; an error result or a timeout is surfaced instead, so a turn never runs twice (`pool.test.js`).

Acceptance criteria:
- A revoked tool is not callable on the next turn. Scoping tools is worthless if a warm process ignores the scope.
- ⚠️ An auth failure does NOT kill the CLI: measured, a 401 produced `api_retry` with delays 594 → 1089 → 2405 → 4922 → 9826 → 19611 ms toward `max_retries: 10`. A pooled process would hold its slot and its caller for minutes while looking alive and responsive, so a liveness probe cannot detect it (design D0.2).
- Pool failure is never user-visible, and IS recorded — a pool that silently never hits is indistinguishable from one that works.

## 3. Measure

- [ ] Measure request-start → first MCP packet, before and after, same instance, same prompt
  - 2026-12-26: `scripts/measure-mcp-gap.js` reads the gap from the Apache access log (the LogFormat with millisecond start times is in its header), compares a cold and a pooled run, and with the runner's saved `GET /pool` answer refuses to call a difference an improvement when the hit rate is 0 (`tests/measure-mcp-gap.spec.js`). The run itself, on an instance with a real CLI credential, is still open.
- [x] Expose the pool hit rate
  - 2026-11-29: runner `GET /pool` (AppAPI-authenticated) returns hits, spawns, cold, fallbacks, reaps by reason, live processes and the hit rate (0 when nothing hit); every `/run` answer and log line names how it was served (`pool=hit|spawn|cold|fallback`).
- [ ] Report the result even if it disappoints

Acceptance criteria:
- The acceptance measurement is the **request-start-to-first-MCP-packet gap in the Apache access log** — currently ~4 s — because that is the interval this change collapses. It is observable without instrumenting the CLI.
- ⚠️ Do NOT measure `claude --version`. The original version of this proposal claimed a ~340 ms saving on exactly that basis; `--version` short-circuits before config, credential resolution and MCP client construction. The real figure is ~4 s, an order of magnitude larger. Measure the interval the change must collapse, never a sub-command that skips the work.
- A zero hit rate is visible as zero and cannot be reported as a latency improvement.
- Precedent: `mcp-output-schema-payload` cut a payload 76% and moved latency 20-25%, because the cost was not where it looked. Assume the same is possible here.

## 4. Incidental, cheap, separate

- [x] Stop the CLI's `GET /apps/hermiq/api/mcp/run` → 401 round trip (a GET route answers 405 `Allow: POST`, the MCP transport's "no stream here", instead of the SPA catch-all's login 401: `McpRunStreamController`)

Acceptance criteria:
- Every governed turn currently includes a `GET` to a POST-only endpoint whose 401 is discarded. It is small next to the 4 s, but it is pure waste on every turn and does not depend on any decision in task 0.
