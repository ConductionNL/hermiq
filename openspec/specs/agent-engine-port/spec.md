# agent-engine-port Specification

## Purpose
How hermiq's agent engine runs a chat turn: it holds no model API key of its own (keys come from the credential broker), generates a conversation title without holding up the reply and without bypassing the model policy, and hands the model the person's turn once. Created by the change `llm-keys-via-broker`; the turn-once requirement came from `user-turn-sent-once` (archived 2026-10-30).

## Requirements

### Requirement: Hermiq holds no LLM API key

Hermiq SHALL NOT accept, store, or transmit an OpenAI or Fireworks API key. Every call to
those providers SHALL go through OpenRegister's `CredentialBrokerService`, carrying
`{method, path, body}` plus a credential UUID and the credential owner's UID.

The transport SHALL reduce the request URI to a **path**: the host is the broker's
host-lock, and a client that can name the host can name a different one. It SHALL **strip**
every broker-owned header (`Authorization`, `X-API-Key`, `apikey`) the LLM library set.

When the broker is unavailable, or a provider has no `credentialId`, the driver SHALL fail
closed with `ProviderUnavailableException` (503). There SHALL be no direct,
app-authenticated fallback path.

The stored config SHALL carry `credentialId`, never `apiKey`. A submitted `apiKey` SHALL be
refused rather than persisted, and SHALL NOT be echoed back by the read endpoint even when a
legacy blob still contains one.

@e2e exclude A live LLM call needs a real, billed provider key, so the happy path cannot run
in CI or against the dev instance. The security-relevant halves ARE mechanically verified:
`BrokerHttpClientTest` pins the header-strip and the fail-closed guards;
`LlmSettingsHandlerTest` pins that a submitted key is never persisted;
`LlmSettingsControllerTest` pins that a legacy cleartext key is never echoed. The
credential-picker UI is covered by the settings Playwright run.

#### Scenario: A provider without a credential cannot serve a request

- **WHEN** the chat provider is `openai` and no `credentialId` is configured
- **THEN** the driver throws `ProviderUnavailableException` with status 503
- **AND** no outbound call to the provider is made

@e2e exclude a server-side rule with no screen of its own. `ProviderFactoryTest::testOpenAiWithoutKeyThrowsUnavailable` (phpunit) sees the OpenAI driver refused with `ProviderUnavailableException` and code 503 when no credential is configured. The refusal comes before any client is built, so no outbound call exists to assert separately.

#### Scenario: The library's auth header never reaches the provider

- **WHEN** openai-php sets a Bearer header and the request passes through the broker client
- **THEN** that header is stripped before the broker call
- **AND** the broker injects the real secret server-side

@e2e exclude a server-side rule with no screen of its own. `BrokerHttpClientTest::testAuthHeadersAreStripped` (phpunit) sends a request with a Bearer and an API-key header and sees both removed while the other headers stay. That the broker injects the real secret is the broker's, not asserted here.

#### Scenario: A submitted API key is not persisted

- **WHEN** a client PATCHes an `apiKey` into `openaiConfig`
- **THEN** the key is not written into the `hermiq.llm` blob
- **AND** the submission is logged as ignored

@e2e exclude a server-side rule with no screen of its own. `LlmSettingsHandlerTest::testASubmittedApiKeyIsNeverPersisted` (phpunit) patches an `apiKey` into `openaiConfig` and sees it absent from the written blob while the credential id is kept. The log line that the submission was ignored is not asserted.

#### Scenario: A legacy cleartext key is never echoed back

- **WHEN** the stored blob still contains a cleartext `apiKey` (written before this release)
- **THEN** the read endpoint strips it from the response
- **AND** the raw value appears nowhere in the serialised payload

@e2e exclude a server-side rule with no screen of its own. `LlmSettingsControllerTest::testGetStripsALegacyCleartextApiKey` (phpunit) reads a blob with cleartext keys for two providers and sees neither key nor its value anywhere in the serialised response.

### Requirement: The legacy cleartext keys are deleted

A repair step SHALL rewrite the `hermiq.llm` blob without `openaiConfig.apiKey` and
`fireworksConfig.apiKey`, preserving every other field (models, provider selection, the
Ollama URL, vector config).

These keys were stored **unencrypted**. Leaving them after the migration would be dead
config that is still live secret material, waiting for the next database dump — so deleting
them is part of the migration, not a tidy-up afterwards.

@e2e exclude A repair-step / storage concern with no user-visible surface. Verified live by
planting a cleartext key, running the step, and confirming its removal.

#### Scenario: A stored cleartext key is removed and the rest survives

- **WHEN** the repair step runs against a blob containing a cleartext `apiKey`
- **THEN** the key is removed from the stored blob
- **AND** the provider selection, models and Ollama URL are unchanged

@e2e exclude a repair step with no screen of its own. `RemoveLegacyLlmKeysGoldenTest::testEveryBranch` (phpunit) runs the step on a blob with cleartext keys and sees only those keys removed, with the provider, model and URL entries and another provider's key kept.

### Requirement: Conversation-title generation does not block the reply

The system MUST deliver an agent's reply without waiting for conversation-title generation.
Title generation MUST NOT run synchronously on the reply path. A conversation without a
generated title MUST NOT be a failure state — `ChatStreamController::resolveConversation()`
writes a `New conversation` placeholder at creation, so a readable title always exists and the
placeholder is the invariant that means "not yet named".

Naming a conversation is a second LLM round trip, which on the `cli` transport is a second
`claude` process — roughly 20s of a 65–106s wall, paid on the FIRST message of every
conversation, for a string nothing downstream of the reply depends on.

@e2e exclude Both halves need a real LLM round trip: the reply itself, and the title's own
generation. That needs a billed provider key, so neither can run in CI nor against the dev
instance — the same constraint recorded on "Hermiq holds no LLM API key" above. The
deferral is mechanically pinned instead: `ConversationTitleJob` is a `QueuedJob` whose `run()`
only forwards to `ConversationTitleWriter`, and `ConversationTitleWriterTest` exercises every
decision in it directly (placeholder recognition, failure swallowing, missing conversation).

#### Scenario: A user sends the first message in a conversation

- **GIVEN** a new conversation whose title is the placeholder `New conversation`
- **WHEN** the user sends their first message
- **THEN** the system MUST deliver the reply without waiting for the title to be generated
- **AND** the reply's wall time MUST NOT include the title's LLM round-trip
- **AND** the generated title MUST arrive afterwards

@e2e exclude a server-side rule with no screen of its own. `EngineTest::testProcessMessageQueuesTheTitleInsteadOfBlockingOnIt` (phpunit) sends the first message on an untitled conversation and sees the reply returned with no call to `generateConversationTitle` or `ensureUniqueTitle` on the reply's path, and a `ConversationTitleJob` queued with the conversation id and the user message. `ConversationTitleWriterTest::testTitleWriteCarriesTheWholeObjectForward` (phpunit) sees the queued job's writer store the generated title afterwards, and `QueuedJobsTest::testATitleIsWrittenOnlyForACompleteRequest` sees the job call the writer for a complete request only. The wall time itself is not measured: it follows from the title round trip not being on the path

#### Scenario: Only one CLI process is spawned on the reply path

@e2e exclude covered in part by `EngineTest::testProcessMessageQueuesTheTitleInsteadOfBlockingOnIt` (phpunit): the first message of an untitled conversation gets its reply with no call to `generateConversationTitle` or `ensureUniqueTitle` on the reply's path and the naming is queued as a `ConversationTitleJob`, so the title's process is not spawned there. Not asserted: that exactly one `claude` process is spawned for the reply, because the response handler is doubled in that test

- **GIVEN** one user message
- **WHEN** the turn runs
- **THEN** exactly one `claude` process MUST be spawned on the reply's critical path
- **AND** the title's process MUST NOT be spawned on that path

#### Scenario: Title generation fails

- **GIVEN** title generation fails or its provider is unconfigured
- **WHEN** the deferred job completes
- **THEN** the reply MUST still have been delivered
- **AND** the conversation MUST retain its placeholder title rather than being left unreadable

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testAFailedGenerationIsSwallowedAndWritesNothing` (phpunit) makes generation throw and sees the error swallowed and nothing written, so the placeholder title stays. That the reply was delivered first is the reply path's, not asserted here.

#### Scenario: A user-set title is never overwritten

- **GIVEN** a conversation the user has titled themselves
- **WHEN** a deferred, duplicated or replayed title job runs against it
- **THEN** the conversation's title MUST be left alone
- **AND** the placeholder test MUST be re-read at write time rather than trusted from the
  job payload

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testAUserTitledConversationIsLeftAlone` (phpunit) runs the job on a conversation the user titled and sees no write; the placeholder check is made on a fresh read, as `testTheLowercasePlaceholderIsRecognisedAsUntitled` and `testTheSessionPlaceholderIsRecognisedAsUntitled` show for the placeholder spellings.

### Requirement: The deferred title write preserves the whole conversation object

The system MUST carry every `Conversation` field forward when writing a generated title,
because `ObjectService::saveObject()` is PUT-semantic and silently nulls omitted schema
properties. A title-only patch MUST NOT null `userId`, `agentId`, or `metadata`.

The deferred write MUST also run as the conversation's OWNER. A background job carries no
session, and both things the write needs are identity-bound — OpenRegister RBAC refuses an
`update` from `Anonymous`, and the credential broker refuses to resolve a provider credential
for an unauthenticated principal. The owner is impersonated rather than RBAC being elevated,
because naming a conversation from a user's own message is that user's write. The impersonated
session MUST be released unconditionally, including when the write throws, because the job runs
in a shared worker process.

The job payload MUST NOT be the only thing that decides whose identity is assumed: the
conversation object's own `userId` MUST confirm it, so a stale or malformed payload cannot name
someone else's conversation under their credential.

@e2e exclude A PUT-semantics and session-lifetime concern with no user-visible surface — the
only rendered difference is the sidebar label, which cannot distinguish a whole-object write
from a patch. `ConversationTitleWriterTest` pins every clause of this requirement directly:
`testTitleWriteCarriesTheWholeObjectForward`, `testTheOwnerIsImpersonated…`,
`testTheSessionIsReleasedEvenWhenTheWriteThrows`, `testAConversationOwnedBySomeoneElseIsNotTitled`.

#### Scenario: A generated title is written back

- **GIVEN** a conversation with a `userId`, an `agentId` and `metadata`
- **WHEN** the generated title is written
- **THEN** the conversation's `userId`, `agentId` and `metadata` MUST be unchanged
- **AND** only the `title` MUST differ

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testTitleWriteCarriesTheWholeObjectForward` (phpunit) sees the written object keep its owner, agent and metadata with only the title changed.

#### Scenario: The impersonated session is released when the write throws

- **GIVEN** a deferred title write that raises
- **WHEN** the job returns
- **THEN** the prior session user MUST be restored
- **AND** the next job in the same worker MUST NOT inherit the conversation owner's identity

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testTheSessionIsReleasedEvenWhenTheWriteThrows` (phpunit) makes the write throw and sees the session user reset to none. The next job's identity is not run; the reset is what keeps it clean.

#### Scenario: A payload naming the wrong owner is refused

- **GIVEN** a job payload whose `userId` differs from the conversation's own `userId`
- **WHEN** the writer runs
- **THEN** no title MUST be written
- **AND** the mismatch MUST be logged

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testAConversationOwnedBySomeoneElseIsNotTitled` (phpunit) sees no generation and no write for a conversation owned by someone else, and the session released. The mismatch log line is not asserted.

### Requirement: Deferring title generation preserves tenant-model-policy enforcement

The system MUST pass the conversation's organisation to title generation when it is deferred.
`generateConversationTitle(string $firstMessage, ?string $organisation = null)` treats a null
organisation as "skip tenant-model-policy enforcement" — its documented backward-compatible
default — so a deferred call that drops the organisation would turn a latency fix into a
governance hole.

@e2e exclude Enforcing a model policy requires the LLM call the policy governs, which needs a
billed provider key and cannot run in CI. `ConversationTitleWriterTest`'s
`testTheConversationsOrganisationIsPassedToGeneration` pins the argument that carries the
policy, which is the part deferral could have broken.

#### Scenario: A title is generated for a conversation in an organisation

- **GIVEN** a conversation belonging to an organisation with a model policy
- **WHEN** title generation runs off the reply path
- **THEN** the system MUST pass that organisation to title generation
- **AND** the organisation's model policy MUST be enforced for the title's LLM call

@e2e exclude a background job with no screen of its own. `ConversationTitleWriterTest::testTheConversationsOrganisationIsPassedToGeneration` (phpunit) sees the conversation's organisation handed to title generation. That the policy then rejects a model is the policy's own tests, not asserted here.

#### Scenario: A model policy would reject the title's model

- **GIVEN** an organisation whose model policy rejects the configured background model
- **WHEN** deferred title generation runs
- **THEN** the policy MUST be enforced exactly as it is on the synchronous path it replaced
- **AND** the system MUST NOT bypass the policy by passing a null organisation

@e2e exclude a background job with no screen of its own. `ConversationManagementHandlerTest::testAPolicyRefusedModelMakesNoCallAndTheTitleFallsBack` (phpunit) has the policy refuse the model for an organisation and sees the organisation passed to the driver, no model call made, and the title falling back to the message. Seen failing with the organisation not passed. The policy's own decision is `ProviderFactoryTest::testOutOfPolicyPairIsRefusedAtTheChokepoint`.

### Requirement: The model receives the user's turn once

A chat turn SHALL send the user's latest message to the model exactly once, as the
last turn of the request, on every provider. The conversation history handed to
the response handler SHALL hold the turns before the current one only; the
response handler SHALL be the single place that appends the current turn.

#### Scenario: The latest question is sent once

@e2e exclude covered by UserTurnSentOnceTest::testOpenAiReceivesTheLatestQuestionOnce and UserTurnSentOnceTest::testOllamaReceivesTheLatestQuestionOnce and UserTurnSentOnceTest::testFireworksReceivesTheLatestQuestionOnce and UserTurnSentOnceTest::testAnthropicReceivesTheLatestQuestionOnce (phpunit)

- **GIVEN** a conversation on the openai, ollama, fireworks or anthropic provider
- **WHEN** a person asks a question
- **THEN** the provider request carries that question once
- **AND** it is the last message of the request

#### Scenario: A multi-turn conversation keeps its earlier turns

@e2e exclude covered by UserTurnSentOnceTest::testOpenAiReceivesTheLatestQuestionOnce (phpunit)

- **GIVEN** a conversation where the person asked a question and the agent answered
- **WHEN** the person asks a second question
- **THEN** the provider request carries the first question, then the answer, then the second question
- **AND** each of them appears once

#### Scenario: Storing the turn does not change what is sent
- **GIVEN** the engine stores the person's turn before it builds the history
- **WHEN** the history is built for the model
- **THEN** the stored copy of the current turn is left out of the history
- **AND** the stored turn itself is unchanged
- @e2e exclude covered by MessageHistoryHandlerTest::testTurnHistoryLeavesTheCurrentTurnOutAndKeepsItsSpeaker (phpunit)

#### Scenario: A shared session still names who is asking
- **GIVEN** a session where two people have taken turns
- **WHEN** one of them asks a question
- **THEN** the provider request carries that question once, prefixed with the asker's name
- **AND** the earlier turns keep their speakers' names as before
- @e2e exclude covered by MessageHistoryHandlerTest::testTurnHistoryLeavesTheCurrentTurnOutAndKeepsItsSpeaker (phpunit)

### Requirement: The chat page streams the answer as the agent writes it (REQ-CHSTRM-001)

The chat page SHALL send a turn to `POST /api/chat/stream` and SHALL show the answer in the
open message bubble as `token` events arrive, before the turn ends. The endpoint SHALL answer
with `text/event-stream` and the events `token`, `tool_call`, `tool_result`, `heartbeat`,
`final` and `error`, and SHALL require the Nextcloud session and the CSRF token like any other
write. When the stream fails in transport, the page SHALL send the same turn once to the
non-streaming send endpoint; a terminal `error` event SHALL NOT be retried, so the person's
message is never stored twice.

Rows: `ch-stream`. Board: `hermiq/HmChat`.

#### Scenario: The answer grows while it is written
@e2e tests/e2e/chat-stream-and-feedback.spec.ts
- **GIVEN** a person on the chat page with an agent whose model streams
- **WHEN** they send a message
- **THEN** the answer bubble shows the first words before the `final` event arrives
- **AND** after `final` the bubble holds the whole answer as stored
- @e2e exclude covered by ChatStreamGoldenTest::testStreamedTokensArriveInOrderBeforeFinal (phpunit; every token reaches the wire in order before the final frame, and the final frame carries the whole answer) and tests/vitest/chat-page.spec.js 'streams a turn, showing tokens and tool calls as they come' (vitest; the page shows the streamed text as it arrives and reloads the stored session when the turn ends)

#### Scenario: A broken stream falls back once
@e2e exclude partly covered by tests/vitest/chat-page.spec.js 'falls back to a post when the stream cannot open, but not on a server-side failure' (vitest): a stream that cannot open sends the turn once to the non-streaming path with the same message and session, and a server-side failure does not. That the conversation holds the person's message once is not asserted there.

- **GIVEN** a proxy that closes the event stream before any event
- **WHEN** a person sends a message
- **THEN** the page sends the turn once to the non-streaming endpoint and shows its answer
- **AND** the conversation holds the person's message once

### Requirement: A person rates an answer up or down, with an optional comment (REQ-CHFB-001)

Under every saved answer on the chat page a person who may take part in the conversation SHALL
see a thumbs up and a thumbs down. Choosing one SHALL store a `Feedback` object with the
message, conversation, agent, person, type (`positive` or `negative`) and an optional comment,
through `POST /api/conversations/{uuid}/messages/{id}/feedback`. A person SHALL have at most one
rating per answer: rating again SHALL update that rating. The endpoint SHALL refuse a type other
than `positive` or `negative` (400), a person who may not take part in the conversation (403)
and a message that does not belong to the conversation (404). The ratings SHALL feed what
`run-analytics` shows the agent owner (REQ-FBSTAT-001/002).

Rows: `ch-feedback`. Board: `hermiq/HmChat`.

#### Scenario: A thumbs down with a comment is kept
@e2e exclude partly covered by tests/Unit/Controller/ChatControllerTest.php::testSendFeedbackCreatesFeedbackObject (phpunit: a negative rating with a comment is stored as one new Feedback object and answered with the type). The thumbs down staying marked after a reload is not asserted.

- **GIVEN** an answer in a person's conversation
- **WHEN** they choose thumbs down, type "Mist de bron" and send the feedback
- **THEN** one `Feedback` object holds type `negative` and that comment
- **AND** after a reload the thumbs down is still marked on that answer

#### Scenario: Rating again changes the one rating
- **GIVEN** a person rated an answer thumbs down
- **WHEN** they choose thumbs up on the same answer
- **THEN** the same `Feedback` object now holds type `positive` and no second object exists
- @e2e exclude covered by ChatControllerTest::testSendFeedbackUpdatesExistingFeedback (phpunit)

#### Scenario: Someone outside the conversation cannot rate
- **GIVEN** a conversation a user does not take part in
- **WHEN** that user posts feedback for one of its answers
- **THEN** the request is refused with 403 and no `Feedback` object is stored
- @e2e exclude covered by ChatControllerUncoveredPathsTest::testSendFeedbackOnAForeignConversationIsForbidden (phpunit)

### Requirement: A long conversation is summarised so it can continue (REQ-SPCOV-009)

When a conversation's history passes the token threshold, the system SHALL replace its
older turns with a stored running summary before the next turn, and SHALL keep the most
recent turns in full. The person SHALL be able to keep chatting without starting a new
session.

Rows: `me-compression`. Board: `hermiq/HmChat`.

#### Scenario: A conversation passes the threshold
- **GIVEN** a session whose history has passed the token threshold
- **WHEN** the person sends the next message
- **THEN** the model receives a summary of the older turns and the most recent turns in full
- **AND** the answer arrives in the same session
@e2e exclude Needs a real model to write the summary and a long conversation; the summary trigger is covered by ConversationSummaryDueGoldenTest.

### Requirement: Hermiq owns a feature-flagged agent execution engine

Synced 2026-12-13 from the archived change `agent-engine-port` (2026-09-06).

Hermiq SHALL provide an in-app agent execution engine (`lib/Service/Engine/*`) that runs a chat and
tool-loop turn against the `Agent`, `Conversation`, `Message` and `Feedback` objects of the `hermiq`
register, behind the `hermiq`.`engine.enabled` app-config flag. When the flag is unset or `false`,
`ScheduleService::runAgentAsOwner()` SHALL call OpenRegister's `ChatService` as before. When it is
`true`, it SHALL call the in-app engine and SHALL NOT call `ChatService`, and the result SHALL carry
a `usage` shape so per-run cost recording keeps its data. A new install turns the flag on when it is
unset (`EnableEngineOnInstall`); an existing install keeps its stored value.

#### Scenario: The flag routes a scheduled run
- **GIVEN** `engine.enabled` is `true`
- **WHEN** a schedule fires
- **THEN** the run goes through the in-app `Engine` against a `hermiq` register `Conversation`
- **AND** OpenRegister's `ChatService` is not called
@e2e exclude Backend dispatch with no UI difference; the install default is pinned by EnableEngineOnInstallTest.

### Requirement: The tool loop consumes the OR tool-registry facade only

The in-app `ToolLoop` SHALL discover and invoke tools only through OpenRegister's public
`ToolRegistryFacade` (`listTools()` / `invokeTool()`). It SHALL NOT construct or depend on
OpenRegister's internal `ToolRegistry` or `McpProviderBridge`.

#### Scenario: Tool discovery goes through the facade
- **GIVEN** an agent with a `tools` whitelist
- **WHEN** the engine runs a turn for it
- **THEN** `ToolLoop` asks the facade's `listTools()` and offers only the whitelisted tools
@e2e exclude Internal dependency boundary; asserted by the ToolLoop constructor taking only the facade.

### Requirement: The SSE streaming contract is unchanged

`/apps/hermiq/api/chat/stream` SHALL emit the six-event envelope `token`, `tool_call`,
`tool_result`, `heartbeat` (every 15 s without another event) and exactly one terminal `final` or
`error` per request. A non-streaming provider SHALL degrade to zero `token` events and one `final`
carrying the full text.

#### Scenario: A successful streamed turn ends once
- **WHEN** a chat turn streams successfully
- **THEN** the response contains exactly one `final` event and no `error` event
- **AND** every `tool_call` is followed by its `tool_result` before `final`
- @e2e exclude covered by ChatStreamControllerTest::testSuccessfulTurnEmitsExactlyOneFinal and ChatStreamControllerTest::testToolCallThenToolResultPrecedeFinal (phpunit)

#### Scenario: A failed turn ends once
- **WHEN** a chat turn fails
- **THEN** the response contains exactly one `error` event and no `final` event
@e2e exclude Wire format; asserted by ChatStreamControllerTest (testSuccessfulTurnEmitsExactlyOneFinal, testUnauthenticatedEmitsSingleTerminalError, testMissingMessageEmitsSingleTerminalError) and ChatStreamControllerHeartbeatTest.

### Requirement: A `nextcloud` TaskProcessing driver is available for non-interactive work

`ProviderFactory` SHALL support the `nextcloud` chat provider, backed by
`OCP\TaskProcessing\IManager`, and SHALL check `hasProviders()` before using it, failing with a
clear "no provider installed" response instead of a fatal error. The driver SHALL serve only
blocking, non-embedding work such as titles and summaries; TaskProcessing has no streaming surface,
so it SHALL never back SSE chat or embeddings.

#### Scenario: No TaskProcessing provider is installed
- **GIVEN** `hasProviders()` returns false
- **WHEN** the `nextcloud` driver is requested
- **THEN** the call fails with a clear unavailable response
@e2e exclude Driver selection; asserted by the ProviderFactory unit tests.

### Requirement: Agent CRUD moves onto the generic objects path

The frontend SHALL read and write `Agent` objects through the generic `createObjectStore` store
(`useAgentStore`) on OpenRegister's objects path (`/apps/openregister/api/objects/hermiq/agent`, the
default every hermiq schema object uses; the archived change named a hermiq-side
`/apps/hermiq/api/objects` proxy, which was not added), not a bespoke `/apps/openregister/api/agents`
resource. `src/api/agents.js` keeps only stateless helpers such as the tool catalogue.

#### Scenario: Listing agents uses the objects path
- **WHEN** the agent catalogue lists agents
- **THEN** the request goes through the generic objects endpoint
- **AND** no bespoke `/api/agents` route is called for the list
@e2e exclude Request routing; the catalogue e2e specs (tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts) read agents through `/apps/openregister/api/objects/hermiq/agent`.

### Requirement: Kill-switch and approval-gate enforcement is unaffected by the engine swap

The kill-switch (`TenantControl.engaged`) and the approval gate (`Schedule.requiresApproval`) checks
in `ScheduleService` SHALL run, with the same decision, before either engine path is called.

#### Scenario: The kill-switch halts runs with the engine on
- **GIVEN** an organisation's kill-switch is engaged and `engine.enabled` is `true`
- **WHEN** its schedules are due
- **THEN** neither engine is called for them
- @e2e exclude covered by ScheduleServiceTest::testKillSwitchHaltsRunWithTheEngineOn (phpunit)

#### Scenario: The approval gate holds a run with the engine on
- **GIVEN** a schedule with `requiresApproval` `true` and `engine.enabled` `true`
- **WHEN** it fires
- **THEN** a pending `Approval` is created and no engine is called
@e2e exclude Backend gate order; asserted by the ScheduleService and FlowAgentRunService unit tests.
