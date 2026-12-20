## ADDED Requirements

### Requirement: A pooled process MUST NOT be shared across users

A long-lived model process MUST be keyed by BOTH the agent and the acting user (and,
per the requirement below, by its conversation and model), and MUST NOT serve a turn
for any other user.

A live process holds resolved credentials. Hermiq's personal-scope contract states
that a subscription credential serves its owner and not an organisation, so a pool
keyed by agent alone would route one user's turn through another user's credential —
a cross-user credential leak wearing the costume of a cache hit.

#### Scenario: A second user does not reach the first user's process

- **GIVEN** a pooled process created for agent `A` and user `alice`
- **WHEN** user `bob` starts a turn on agent `A`
- **THEN** `bob`'s turn MUST NOT be dispatched to `alice`'s process
- **AND** a separate process MUST be created or `bob`'s turn MUST take the cold path
- @e2e exclude covered by ProviderFactoryPoolKeyTest::testASecondUserGetsAnotherProcess (phpunit)

#### Scenario: An unattributable turn takes the cold path

- **GIVEN** a turn whose acting user cannot be resolved
- **WHEN** dispatch is attempted
- **THEN** it MUST NOT be routed to any pooled process
- @e2e exclude covered by ProviderFactoryPoolKeyTest::testAnUnattributableTurnIsNeverPooled (phpunit)

### Requirement: No conversation state MUST cross conversations

A pooled process MUST be keyed by (conversation, agent, user, model) and MUST NOT
serve a turn of any other conversation. Within its own conversation it MAY keep the
turns it has already seen, and a pooled hit MUST then be sent only the messages after
the process's last turn. Whenever the conversation's history is not a strict
extension of what the process has seen (an edited, regenerated or deleted message),
the turn MUST take a fresh process.

A stream-json CLI process remembers its turns (measured 2026-08-17: a second turn
recalled a canary word with no history re-sent), so a key wider than one
conversation would carry one conversation's content into another's turn, and
re-sending the full history to a remembering process would show the model each
earlier turn twice. Decided 29 Nov 2026 (FINISH-ORDER.md DECISIONS, option (a)).

The failure is silent: an answer subtly shaped by an earlier, unrelated prompt looks
exactly like a normal answer, so the isolation MUST be demonstrated, not assumed.

#### Scenario: A second conversation cannot see the first conversation's content

- **GIVEN** a pooled process that has completed a turn of conversation `C1` containing a distinctive token
- **WHEN** a turn of conversation `C2` runs for the same agent, user and model
- **THEN** it MUST NOT be dispatched to `C1`'s process
- **AND** the response MUST NOT contain or reference that token
- **AND** the test MUST use a token that could not plausibly be generated independently

#### Scenario: A pooled hit is sent only the new messages

- **GIVEN** a pooled process that has seen messages `m1..m3` of its conversation
- **WHEN** the next turn's history is `m1..m5`
- **THEN** only `m4..m5` MUST be written to the process
- @e2e exclude covered by pool.test.js 'a pooled hit is sent only the messages after the process's last turn' (exapp/llm-runner, node --test)

#### Scenario: An edited history takes a fresh process

- **GIVEN** a pooled process that has seen messages `m1..m3`
- **WHEN** the next turn's history changes `m2` (edit, regenerate or delete)
- **THEN** the pooled process MUST be discarded and the turn MUST run on a freshly spawned process
- @e2e exclude covered by pool.test.js 'an edited history is not a strict extension: the process is discarded and a fresh one spawned' (exapp/llm-runner, node --test)

### Requirement: A pooled process MUST hold no run token between turns

Every turn, pooled or cold, MUST mint a fresh run token with the default per-run
lifetime and MUST consume it when the turn ends. A pooled process MUST present the
CURRENT turn's token on its MCP and egress connections, and MUST hold no usable
token between turns. No token lifetime is widened for the pool. Decided 29 Nov 2026
(FINISH-ORDER.md DECISIONS, D0.1 option (a)).

#### Scenario: A pooled process between turns has no authority

- **GIVEN** a pooled process whose turn has ended
- **WHEN** it opens an MCP or egress connection before the next turn starts
- **THEN** the connection MUST be refused
- @e2e exclude covered by relay.test.js 'between turns a pooled process has no egress: CONNECT is refused 407' and 'MCP requests carry the current turn's bearer upstream, never the process secret' (401 after endTurn) (exapp/llm-runner, node --test)

#### Scenario: The next turn's token reaches the pooled process

- **GIVEN** a pooled process started by a turn whose token has been consumed
- **WHEN** the next turn of its conversation is dispatched with a fresh token
- **THEN** the process's tool calls in that turn MUST authenticate with the fresh token
- @e2e exclude covered by ProviderFactoryCliTurnTest::testAGovernedPooledTurnConsumesItsFreshToken (phpunit)

### Requirement: A grant change MUST invalidate that agent's pooled processes

When an agent's `tools` change, every pooled process for that agent MUST be
invalidated before it serves another turn.

A pooled process holds the tool set it started with. Without invalidation, revoking a
tool would leave it live in memory for as long as the process survives — governance
that the running system does not observe. This is the specific interaction with
`tool-scope-security-default`: scoping tools is worthless if a cached process ignores
the scope.

#### Scenario: A revoked tool is not reachable after invalidation

- **GIVEN** a pooled process started when the agent granted a tool
- **AND** that grant is subsequently removed
- **WHEN** the next turn runs
- **THEN** the tool MUST NOT be callable
- **AND** the turn MUST use a process built from the current grants
- @e2e exclude covered by AgentPoolInvalidationListenerTest::testARevokedToolReapsTheAgentsProcesses (phpunit)

#### Scenario: Invalidation is not deferred to idle reaping

- **GIVEN** an agent whose grants change while a pooled process is warm and in use
- **WHEN** the next turn arrives before any idle timeout
- **THEN** the stale process MUST already have been invalidated
- @e2e exclude covered by AgentPoolInvalidationListenerTest::testARevokedToolReapsTheAgentsProcesses (phpunit)

### Requirement: Pooling MUST NOT be able to fail a turn that would otherwise succeed

A turn MUST fall back to spawning a process whenever a pooled one is unavailable,
unhealthy, or fails to accept the turn. Pool failure MUST be an internal detail, not
a user-visible error.

This change trades a guarantee (every turn gets a clean process) for latency. It may
not also trade away reliability.

#### Scenario: An unhealthy pooled process falls back

- **GIVEN** a pooled process that has crashed or stopped responding
- **WHEN** a turn is dispatched to it
- **THEN** the turn MUST complete via a freshly spawned process
- **AND** the failure MUST be recorded, because a pool that silently never hits is indistinguishable from one that is working
- @e2e exclude covered by pool.test.js 'a process that dies before answering falls back cold, and the fallback is counted' (exapp/llm-runner, node --test)

#### Scenario: Pool exhaustion does not queue indefinitely

- **GIVEN** the pool is at its bound
- **WHEN** another turn arrives
- **THEN** it MUST take the cold path rather than wait without limit
- @e2e exclude covered by pool.test.js 'the pool is bounded: a full pool of busy processes sends the next turn cold' (exapp/llm-runner, node --test)

### Requirement: The saving MUST be measured, before and after

The change MUST be accompanied by measurements of spawn cost and handshake cost on
the same instance, taken before and after, and reported even where disappointing.

The predicted saving is ~340 ms of spawn per turn plus up to ~2 s of avoided MCP
re-handshake. **Neither is measured.** A previous optimisation in this programme cut
a payload by 76% and moved latency by only 20–25%, because the cost was not where it
appeared to be. That precedent is the reason this requirement exists.

#### Scenario: A cold turn and a pooled turn are compared directly

- **GIVEN** the same prompt, agent and instance
- **WHEN** it is run against a cold path and a pooled path
- **THEN** both timings MUST be recorded
- **AND** the reported saving MUST be the difference, not an estimate of the spawn cost

#### Scenario: A pool that never hits is reported as such

- **GIVEN** a deployment where every turn takes the cold path
- **WHEN** the metrics are read
- **THEN** the hit rate MUST be visible as zero
- **AND** it MUST NOT be reportable as a latency improvement
- @e2e exclude covered by pool.test.js 'a pool that never hits reads a zero hit rate' (exapp/llm-runner, node --test)
