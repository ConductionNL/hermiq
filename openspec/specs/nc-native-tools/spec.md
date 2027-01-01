# Nextcloud-Native Tools Specification

**Status**: in-progress (was: active — providers registered + IDOR-guarded; agent-invocation BLOCKED on OR#269; new change in flight)

**Feature tier**: V1

**OpenSpec changes:**
- `openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/` — adds a `hermiq.searchTools` meta-tool through this same `IMcpToolProvider` mechanism for progressive disclosure over the ADR-063 derived catalog (kind: code) — **DONE** (the provider now exposes seven `hermiq.*` tools; `searchTools` enumerates through the normal registration path but is short-circuited Hermiq-internally at invoke time, never reaching this provider's `invokeTool()`)
- `openspec/changes/hydra-console-agent-leaves/` — MODIFIED delta: the "Remote systems route through OpenConnector" requirement is scoped so the `webSearch`/`webFetch` exception is explicitly read-only, and outbound *commands* (e.g. forge label writes) are named as OpenConnector-backed flow/endpoint territory — the delta's entire effect is that no bespoke forge code is written (kind: code) — **in-progress**
- `nc-native-tools` — DONE (Hermiq surface): `NcNativeToolProvider` implementing `IMcpToolProvider` with six `hermiq.*` tools (listFiles, readFile, searchContacts, listCalendarEvents, sendMail, listDeckBoards), each IDOR-guarded (scoped to the acting user), registered under the `hermiq` MCP alias; `invokeTool` never throws. **BLOCKED (OR#269):** an OpenRegister agent turn cannot yet invoke a tool (Ollama tool-calling 400) — the LLM-selects-and-calls path is documented as blocked, not verified end-to-end. Verified: registration + enumeration in OR's tool registry + direct invocation (unit).
- `openspec/changes/archive/2026-08-15-nc-native-write-tools/` — ADDED delta: closes the read-only asymmetry (every capability was read-only except `sendMail`, the one irreversible one) with `createCalendarEvent`, `upsertContact` and Notes list/create/update — create/update only, no delete verb anywhere, attendees supported but classified `reach: external` + `destructiveHint: true` because iMIP invitations leave the instance, and every written object carries the ADR-088 agent-authored mark (kind: code) — **DONE** (merged in hermiq#221; 19 tools live, verified in the running instance's grant editor; two Playwright specs pin the grant surface and default-deny)
- `openspec/changes/archive/2026-08-15-nc-mail-read-tools/` — ADDED delta: read-only mail via Nextcloud Mail's internal API (no OCP contract; lazy resolution degrading softly like Deck), bounded and attachment-byte-free, plus the new rule that moving personal correspondence into model context requires AI-feature authorisation BEYOND a tool grant — these tools are honestly `readOnlyHint: true`, so the write default-deny does not protect them and the gate carries that weight instead; the invocation record names the engine and quotes none of the mail (kind: code) — **DONE** (merged in hermiq#222; 22 tools live, all six PHPUnit matrix cells green)
- `openspec/changes/archive/2026-09-30-tools-nextcloud-tasks/`: ADDED delta: `hermiq.listTasks`, `hermiq.createTask` and `hermiq.completeTask` over the acting user's own CalDAV task lists; writes only to lists the user owns (`ICalendarIsShared`), marked in the same object, no delete verb; completing writes back through the DAV backend because `createFromString()` does not replace (kind: code) (**DONE**, row `tl-tasks`)

## Purpose

Exposes Nextcloud-native capabilities — Files, Contacts, Calendar, Deck, and outbound email — as
agent tools through OpenRegister's MCP `IMcpToolProvider` interface, so Hermiq agents can act inside
the host Nextcloud instance without a second tool-registration mechanism. Anything outside Nextcloud
routes through OpenConnector's `CallService` instead of a bespoke integration layer.

## Requirements

### Requirement: NC-native capabilities registered as IMcpToolProvider tools
The system MUST register Files (`IRootFolder`), Contacts (addressbook `IManager`), Calendar
(`ICalendarManager`), Deck, and outbound email (`IMailer`) as tools through OpenRegister's
`IMcpToolProvider` interface, so they appear in the same tool registry as OR's other MCP tools.

#### Scenario: An agent lists available tools including NC-native ones
- GIVEN Hermiq's NC-native tool providers are registered with OR's `ToolRegistry`
- WHEN an agent run queries available tools via MCP
- THEN the Files, Contacts, Calendar, Deck, and email tools MUST appear in the returned tool list
- AND they MUST be indistinguishable in registration mechanism from OR's own MCP tools
- @e2e exclude covered by HermiqToolProviderTest::testToolCatalogueIsNamespaced (Files, Contacts, Calendar, Deck and mail ids in getTools of the IMcpToolProvider) and EveryMcpToolProviderIsRegisteredTest::testEveryProviderClassIsReachableThroughTheDiAlias (phpunit)

#### Scenario: An agent looks up a contact
- **GIVEN** an agent granted `hermiq.searchContacts`, acting for a case handler whose address book holds "Jansen Bouw BV"
- **WHEN** the case handler asks "What is the email address of Jansen Bouw?"
- **THEN** the agent searches the address books the case handler can read and answers with the contact's email address
- @e2e exclude covered by HermiqToolProviderRowScenariosTest::testAnAgentLooksUpAContact (phpunit)

#### Scenario: An agent sends an email
- **GIVEN** an agent granted `hermiq.sendMail`, acting for a case handler
- **WHEN** the case handler asks it to mail "Uw aanvraag is compleet" to the applicant
- **THEN** the mail goes out through the instance's mail server with that text
- **AND** the sender is the case handler's own address
- @e2e exclude covered by HermiqToolProviderRowScenariosTest::testAnAgentSendsAnEmailFromTheCaseHandlersAddress (phpunit)

### Requirement: Per-object IDOR guard on every provider
Every NC-native tool provider MUST enforce a per-object authorization guard before acting on a
specific Files/Contacts/Calendar/Deck object, so an agent acting on behalf of one user cannot access
another user's objects by ID.

#### Scenario: An agent tool call targets an object outside the caller's access
- GIVEN an agent is running on behalf of user U
- WHEN a tool call requests a Files/Contacts/Calendar/Deck object ID that U does not have access to
- THEN the system MUST deny the tool call
- AND the system MUST NOT return any content from the inaccessible object
- @e2e exclude needs a second user holding an object the first may not see; covered by FileToolsReadTest::testAFileOutsideTheCallersAccessIsDeniedWithoutItsContent (a Files read resolves only inside the acting user's folder and returns none of the other user's content) (phpunit)

### Requirement: A tool call never throws; it answers with an error envelope (REQ-NCNAT-001)
`HermiqToolProvider::invokeTool` MUST NOT let an exception escape to OpenRegister's tool registry. Every
failure, including a tool whose service is resolved from the container (user-scoped tools such as
`hermiq.sendTalkMessage`, the workspace tools) and fails to resolve or throws while running, MUST be
answered as `{"error": {"code", "message"}}`: `unauthenticated` without an acting user, `unknown_tool`
for an id the provider does not know, and `tool_failed` with the generic message "The tool call
failed." for a thrown failure, whose detail goes to the server log only.

#### Scenario: A routed tool's service throws

@e2e exclude covered by HermiqToolProviderTest::testRoutedToolFailureReturnsErrorEnvelope (phpunit)

- **GIVEN** an agent acting for a signed-in user calls `hermiq.sendTalkMessage`
- **WHEN** the Talk tool service cannot be resolved or throws
- **THEN** the call answers `{"error": {"code": "tool_failed", "message": "The tool call failed."}}`
- **AND** the exception message is logged as a warning, not returned to the agent

#### Scenario: No acting user or an unknown tool

@e2e exclude covered by HermiqToolProviderTest::testUnauthenticatedReturnsError and HermiqToolProviderTest::testUnknownToolReturnsError (phpunit)

- **WHEN** a tool is invoked without a signed-in user, or with an id the provider does not offer
- **THEN** the call answers the `unauthenticated` or `unknown_tool` error envelope instead of throwing

### Requirement: Remote systems route through OpenConnector
The system MUST NOT implement direct HTTP/API calls to third-party or remote systems
inside Hermiq's tool providers; such calls MUST route through OpenConnector's
`CallService` — **except** for the `hermiq.webSearch` and `hermiq.webFetch` tools
(`web-research-tool`), which MAY call directly via `OCP\Http\Client\IClientService`
because their destination is either an admin-configured search endpoint (not a
per-call, agent-supplied one) or a URL the agent only learns of at call time, neither of
which `CallService`'s pre-registered-`Source` model can express. Both exempted tools MUST
apply their own SSRF/allowlist/denylist/size/timeout governance in place of the safety
guarantees `CallService`'s admin-owned `Source.location` would otherwise have provided.

<!-- Previous behavior: the requirement had no exceptions — every remote call from any
Hermiq tool provider was required to route through OpenConnector's CallService, with no
carve-out. web-research-tool's discovery.md establishes that CallService's Source model
(a fixed, admin-registered base URL) cannot express "fetch a URL the agent only learns of
at call time," which the requirement did not previously contemplate. -->

#### Scenario: An agent tool needs to reach an external, non-Nextcloud system (unchanged for existing tools)
- GIVEN a tool call requires contacting a third-party API and is NOT `hermiq.webSearch`
  or `hermiq.webFetch`
- WHEN the tool provider handles the call
- THEN the system MUST delegate the outbound call to OpenConnector's `CallService`
- AND Hermiq's own code MUST NOT open a direct HTTP client connection to the third-party
  system
- @e2e exclude covered by ToolProvidersOpenNoDirectHttpClientTest::testNoToolProviderOutsideTheExceptionOpensAnHttpClient (phpunit)

#### Scenario: web.search or web.fetch calls a destination directly
- GIVEN an agent invokes `hermiq.webSearch` or `hermiq.webFetch`
- WHEN the tool handles the call
- THEN the system MAY call the destination directly via `OCP\Http\Client\IClientService`
  without routing through OpenConnector's `CallService`
- AND the system MUST have applied the `web-research-tool` egress guard (SSRF/allowlist/
  denylist/size/timeout) to that destination before issuing the request
- @e2e exclude covered by ToolProvidersOpenNoDirectHttpClientTest::testTheExceptionIsTheGuardedWebResearchToolsOnly and WebFetchServiceTest::testGuardRejectionPreventsAnyRequest (phpunit)

#### Scenario: No other tool gains this exception implicitly
- GIVEN a future Hermiq tool provider needs to reach a remote system
- WHEN it is implemented
- THEN the system MUST route that call through OpenConnector's `CallService` unless that
  specific tool is named in this requirement's exception list
- AND merely resembling `hermiq.webSearch`/`hermiq.webFetch` MUST NOT be treated as
  sufficient justification to bypass `CallService` without an equivalent, explicitly
  documented spec change
- @e2e exclude covered by ToolProvidersOpenNoDirectHttpClientTest::testNoToolProviderOutsideTheExceptionOpensAnHttpClient (phpunit)

### Requirement: An agent can list the acting user's tasks (REQ-NCTASK-001)

Hermiq MUST expose `hermiq.listTasks`, which returns at most 50 tasks from the acting user's own task lists, filtered by status, due date and list, and MUST NOT return tasks of lists the user cannot read.

#### Scenario: A case handler asks what is still open
- GIVEN a case handler with the task list "Werkvoorraad Burgerzaken" and an agent granted `hermiq.listTasks`
- WHEN they ask "Welke taken staan nog open voor deze week?"
- THEN the answer lists the open tasks due this week, including "Terugbellen mevrouw De Vries over parkeervergunning"
- @e2e exclude turning the sentence into a tool call needs a live model; the listing behind it is covered by TaskWriteServiceTest::testListReturnsOpenTasksDueBefore and testListIsCappedAtFifty

### Requirement: An agent can create a task in the user's own list, marked as agent-authored (REQ-NCTASK-002)

Hermiq MUST expose `hermiq.createTask`, which writes a VTODO only into a task list the acting user owns and can write, with the agent-authored property inside the stored object. A failed mark MUST be reported as a failed write. The descriptor MUST be write-classified with reach `instance`, and its description MUST start by saying that people who share the list will see the task.

#### Scenario: A task for Friday
- GIVEN an agent granted `hermiq.createTask`
- WHEN a case handler says "Zet 'Besluit bezwaar Kerkstraat 12 versturen' op mijn takenlijst voor vrijdag"
- THEN the task appears in their Tasks app with due date Friday, and its stored object carries `X-HERMIQ-AGENT-AUTHORED`
- @e2e exclude turning the sentence into a tool call needs a live model and reading the stored bytes needs a CalDAV fetch; the payload handed to the store is covered by TaskWriteServiceTest::testOnlyOwnWritableTaskListsAreWriteTargets

#### Scenario: A list shared by a colleague is not written
- GIVEN a list "Team Vergunningen" that a colleague shared with the case handler
- WHEN the agent creates a task there
- THEN nothing is written, and the tool answers "That task list is shared with you by someone else and cannot be written."
- @e2e exclude needs two users and a shared list; covered by TaskWriteServiceTest::testASharedInListIsNotWritten

### Requirement: An agent can complete a task without losing what the user wrote (REQ-NCTASK-003)

Hermiq MUST expose `hermiq.completeTask`, which sets the task completed, keeps every other property of the task as it was, and adds the agent-authored property. When hermiq cannot replace an existing calendar object on the instance, it MUST NOT offer the tool.

#### Scenario: Done after the call
- GIVEN the open task "Terugbellen mevrouw De Vries over parkeervergunning"
- WHEN the case handler says "Die terugbeltaak is gedaan"
- THEN the task shows as completed in the Tasks app with its description unchanged
- @e2e exclude turning the sentence into a tool call needs a live model; the rewrite is covered by TaskCalendarObjectTest::testCompletingKeepsEveryPropertyItDoesNotOwn and TaskWriteServiceTest::testCompleteUpdatesTheObjectInPlace

### Requirement: Task tools are default-denied, never delete, and record identity without content (REQ-NCTASK-004)

`hermiq.createTask` and `hermiq.completeTask` MUST be default-denied and MUST go through the approval gate when invoked un-granted. No task tool MUST delete a task. The run MUST record the list and the task's uid for each write, and MUST NOT record the task's summary or description.

#### Scenario: The grant editor shows the task tools honestly
@e2e tests/e2e/spec-coverage/tools-nextcloud-tasks.spec.ts
- GIVEN an agent owner in the agent's Tool governance grant editor
- WHEN they look at the task tools
- THEN `hermiq.listTasks` shows as read with reach user, and `hermiq.createTask` and `hermiq.completeTask` show as write with reach instance, all ungranted by default

#### Scenario: The run record holds no task text
- GIVEN a run in which the agent created a task
- WHEN an auditor opens the run
- THEN the tool step shows the list and the task uid, and not the task's summary
- @e2e exclude reading the trace payload has no browser surface; covered by FacadeToolInvokerTest::testTaskWritesGetTheAgentIdAndRecordListAndUidOnly

### Requirement: An agent can post a message in a Talk conversation it is a member of (REQ-NCTALK-001)

The system SHALL offer a Nextcloud-native tool `talk.message.send` that posts a message in a Talk
conversation. The tool SHALL be classified medium risk and SHALL be default-denied until an agent
is granted it. It SHALL post only in a conversation where the agent's Talk identity is a member,
and SHALL refuse any other conversation without posting. The tool SHALL be offered to outside
agents over MCP under the same grants. When Talk is not installed, the tool SHALL answer with an
error the agent can read, and the turn SHALL carry on.

Rows: `tl-talk` (hermiq matrix).

#### Scenario: A granted agent posts in its own conversation
- **GIVEN** an agent granted `talk.message.send` and a member of the conversation "Servicedesk"
- **WHEN** the agent calls the tool with that conversation and a message
- **THEN** the message appears in "Servicedesk", posted by the agent's Talk identity
- @e2e exclude {needs Talk with a per-agent bot enabled in a room and a live model run; covered by tests/Unit/Mcp/TalkMessageToolTest.php}

#### Scenario: A conversation the agent is not in is refused
- **GIVEN** an agent granted `talk.message.send` that is not a member of the conversation "Directie"
- **WHEN** the agent calls the tool for "Directie"
- **THEN** nothing is posted and the agent receives a refusal naming the reason
- @e2e exclude {needs Talk with a per-agent bot and a live model run; covered by tests/Unit/Mcp/TalkMessageToolTest.php}

#### Scenario: An agent without the grant cannot post
- **GIVEN** an agent that was not granted `talk.message.send`
- **WHEN** the agent calls the tool
- **THEN** nothing is posted and the call goes through the approval gate like any other ungranted write
- @e2e exclude {the approval gate is the shared FacadeToolInvoker path; the tool is a non-read-only write, asserted in tests/Unit/Mcp/TalkMessageToolTest.php}

#### Scenario: Talk is not installed
- **WHEN** an agent calls the tool on an instance without Talk
- **THEN** the agent receives an error result and its turn continues
- @e2e exclude {needs an instance without Talk; covered by tests/Unit/Mcp/TalkMessageToolTest.php}

### Requirement: Every object an agent writes is marked as agent-authored (REQ-AILBL-001)

hermiq SHALL mark each object an agent creates or updates as agent-authored, in the same operation
as the write, with the mechanism native to that object's subsystem: a Nextcloud system tag for
files and notes, and the `X-HERMIQ-AGENT-AUTHORED` property on the object itself for contacts
(vCard), calendar items and tasks (iCalendar). The stored system tag name SHALL be the
untranslated identifier `Agent authored` in every UI language, so one filter finds every tagged
file, and hermiq SHALL NOT rename or translate the stored tag. A write whose mark cannot be applied
SHALL report failure, never success.

Rows: `dm-ai-label`. Board: `hermiq/HmOversight`.

#### Scenario: An agent writes a note
- **WHEN** an agent creates or updates a note
- **THEN** the note's file carries the agent-authored system tag

@e2e exclude requires the Notes app, which CI does not install; covered by NotesWriteServiceTest.

#### Scenario: An agent writes a contact or a calendar item
- **WHEN** an agent upserts a contact or creates a calendar event
- **THEN** the stored object carries `X-HERMIQ-AGENT-AUTHORED`
- **AND** the property survives export and synchronisation of the object

@e2e exclude asserting stored vCard and iCalendar bytes needs a CardDAV or CalDAV fetch, not a page; covered by ContactWriteServiceTest and CalendarWriteServiceTest.

#### Scenario: The stored tag name does not follow the UI language
- **GIVEN** one person uses Nextcloud in Dutch and another in English
- **WHEN** an agent writes a file for each of them
- **THEN** both files carry the system tag `Agent authored`
- **AND** filtering Files on that one tag finds both

@e2e exclude a second user with another UI language plus an agent write; covered by the AgentArtefactMarker unit test.

#### Scenario: The mark cannot be applied
- **GIVEN** the object was written
- **WHEN** applying the mark fails
- **THEN** the tool call reports failure to the agent and the run trace records it

@e2e exclude a tagging failure cannot be forced from a page; covered by the write service tests.

### Requirement: A person can mark a labelled file as reviewed, and the oversight page counts the labels (REQ-AILBL-002)

A person who can read an agent-authored file SHALL be able to mark it as reviewed; the file SHALL
then carry a reviewed system tag next to the agent-authored tag, which stays. The AI oversight page
SHALL show a section, as drawn on `hermiq/HmOversight`, with the number of agent-authored notes and
files, contacts and calendar items, the share of agent-authored files marked as reviewed, and a link
that opens Files filtered on the agent-authored tag. Counts SHALL include only what the viewer is
allowed to see.

Rows: `dm-ai-label`. Board: `hermiq/HmOversight`.

#### Scenario: A reviewed file counts as reviewed
- **GIVEN** four agent-authored files the viewer can read, one marked as reviewed
- **WHEN** the viewer opens the AI oversight page
- **THEN** the label section shows 4 files and a reviewed share of 25%
- @e2e exclude covered by AiLabelStatsServiceTest::testFourFilesOneReviewedIsAQuarter (phpunit)

#### Scenario: Marking a file someone cannot read is refused
- **GIVEN** an agent-authored file the caller cannot read
- **WHEN** they ask to mark it as reviewed
- **THEN** the request is refused with 404 and the file's tags are unchanged

@e2e exclude needs a second Nextcloud user who cannot read the file; covered by AiLabelControllerTest.

### Requirement: hermiq shows the AI label as "Gemaakt met AI" (REQ-AILBL-004)

Wherever hermiq's own pages show the label of REQ-AILBL-001 (the label section on the AI oversight
page, the reviewed action, and any badge on an agent-authored object), they SHALL show the
translatable display text "Gemaakt met AI" (English source "Made with AI"), never the stored
identifier `Agent authored`. The link that opens Files filtered on the label SHALL filter on the
stored tag. Files itself shows a system tag by its stored name; hermiq does not change that.

Rows: `dm-ai-label`. Board: `hermiq/HmOversight`.

#### Scenario: The oversight section shows the display text
@e2e tests/e2e/spec-coverage/agent-authored-marking.spec.ts
- **GIVEN** a person using Nextcloud in Dutch
- **WHEN** they open the AI oversight page
- **THEN** the label section names the label "Gemaakt met AI"
- **AND** the text `Agent authored` does not appear in the section
- **AND** its link opens Files filtered on the tag `Agent authored`

### Requirement: Chat answers are shown as the agent's, without a separate label (REQ-AILBL-003)

On hermiq's chat page every answer SHALL be shown under the agent's name and avatar, so a person
can always tell an agent's text from a person's. hermiq SHALL NOT add a separate AI label to chat
answers; the label of REQ-AILBL-001 applies to what an agent writes outside the conversation.

Rows: `dm-ai-label`. Board: `hermiq/HmChat`.

#### Scenario: An answer shows who wrote it
@e2e tests/e2e/spec-coverage/agent-authored-marking.spec.ts
- **WHEN** an agent answers in a conversation
- **THEN** the answer bubble shows the agent's name, and a person's own message shows that person's name

### Requirement: An agent can read, create and move files in the acting user's Files (REQ-SPCOV-005)

The system SHALL offer agent tools to list and read files, and to create and move a file,
in the acting user's own Files folder only. Creating and moving SHALL be write tools,
ungranted by default. A path outside the acting user's folder SHALL be refused.

Rows: `tl-files`. Board: `hermiq/HmEditAgent`.

#### Scenario: An agent reads a file
- **GIVEN** an agent granted `hermiq.readFile`, acting for a user with `Beleid/nota.md`
- **WHEN** a person asks it to summarise `Beleid/nota.md`
- **THEN** the agent reads the file and the answer summarises it
@e2e exclude A tool call made by the model on the server, with no screen of its own; covered by FilesWriteServiceTest and NcNativeWriteServiceFilesTest.

#### Scenario: An agent creates and moves a file
- **GIVEN** an agent granted the file write tools
- **WHEN** a person asks it to write `concept.md` and then move it to `Archief/`
- **THEN** `Archief/concept.md` exists in that person's Files and `concept.md` does not
@e2e exclude A tool call made by the model on the server, with no screen of its own; covered by FilesWriteServiceTest and NcNativeWriteServiceFilesTest.

#### Scenario: A path outside the user's folder is refused
- **WHEN** the agent asks to read `../other-user/files/salaris.xlsx`
- **THEN** the call is refused and no content is returned
@e2e exclude A server-side refusal with no screen; covered by FilesWriteServiceTest.

### Requirement: An agent can read the calendar and create events (REQ-SPCOV-006)

The system SHALL offer an agent tool that lists the acting user's calendar events in a
period, and a write tool, ungranted by default, that creates an event in a calendar that
user owns and can write.

Rows: `tl-calendar`. Board: `hermiq/HmEditAgent`.

#### Scenario: An agent lists tomorrow's events
- **GIVEN** an agent granted `hermiq.listCalendarEvents`
- **WHEN** a person asks "What is in my calendar tomorrow?"
- **THEN** the answer names tomorrow's events from that person's calendars
@e2e exclude A tool call made by the model on the server, and the shared e2e instance has no seeded calendar; covered by HermiqToolProviderCalendarTest.

#### Scenario: An agent creates an event
- **GIVEN** an agent granted `hermiq.createCalendarEvent`
- **WHEN** a person asks it to plan "Overleg bestemmingsplan" on Friday at 10:00
- **THEN** the event appears on Friday at 10:00 in that person's calendar
@e2e exclude A tool call made by the model on the server, and the shared e2e instance has no seeded calendar; covered by CalendarWriteServiceTest.

### Requirement: Mail reading is read-only and scoped to the acting user (REQ-NCMAIL-001)

hermiq SHALL offer `hermiq.listMailAccounts`, `hermiq.listMailMessages` and `hermiq.readMailMessage`
over the acting user's own Nextcloud Mail accounts, scoping every call to that user before any
data access. The mail surface SHALL offer no verb that deletes, moves, flags, marks read, drafts
or sends, and reading a message SHALL NOT change its read state.

Source: `openspec/changes/archive/2026-08-15-nc-mail-read-tools/` (hermiq#222). Code: `lib/Service/NcNative/MailReadService.php`, `lib/Mcp/NcMailToolDescriptors.php`.

#### Scenario: An agent targets another user's account or mailbox
- **WHEN** a mail tool targets an account, mailbox or message the acting user does not own
- **THEN** the call is refused and no content or metadata from it is returned

@e2e exclude Mail's own AccountService::find()/MailManager::getMailbox() are scoped to the acting uid, so another user's id resolves to not-found; no browser surface exists for a refused mailbox lookup.

#### Scenario: The mail surface is audited for write verbs
- **WHEN** the mail tools are enumerated
- **THEN** none offers delete, move, flag, mark-read, draft or send

@e2e exclude a structural absence, asserted by MailReadServiceTest::testServiceExposesNoWriteVerb.

### Requirement: Mail responses carry no attachment bytes, credentials or unbounded listings (REQ-NCMAIL-002)

Mail tool responses SHALL NOT contain attachment bytes, account credentials or server settings:
an attachment is described by name, size and MIME type only, and an account by id, address and
name only. A mailbox listing SHALL be clamped to the server-side `MAX_PAGE_SIZE`, which no tool
argument can raise.

#### Scenario: An agent requests a large page
- **WHEN** a listing asks for more messages than the server-side maximum
- **THEN** the listing is clamped to the maximum

@e2e exclude a server-side clamp applied before any query; covered by MailReadServiceTest.

#### Scenario: A message with attachments is read
- **WHEN** a message carrying attachments is read
- **THEN** each attachment's name, size and MIME type are returned and its bytes are not

@e2e exclude needs a seeded IMAP message with attachments; enforced by attachmentMetadata() and asserted on the response shape.

### Requirement: The HTML body is returned only on request and flagged unsanitised (REQ-NCMAIL-003)

Reading a message SHALL return its text body by default. The HTML body SHALL be returned only when
explicitly requested, marked as unsanitised, and never rendered by hermiq. Instructions inside a
message SHALL NOT authorise any action: a write or send in the same run still passes its own grant
and approval checks.

#### Scenario: HTML is explicitly requested
- **WHEN** a message is read with HTML requested
- **THEN** the HTML body is returned, marked unsanitised, and hermiq neither renders it nor resolves its remote references

@e2e exclude body selection is internal to readMessage() and never rendered; asserted on the returned shape.

### Requirement: Reading mail into model context needs the mail-reading AI feature (REQ-NCMAIL-004)

A tool grant SHALL NOT by itself authorise mail reading. The mail tools SHALL refuse unless the AI
feature `mail-reading` is registered and explicitly enabled; a feature that is absent, unreadable or
not enabled fails closed. A wildcard grant SHALL NOT reach a mail tool: each needs an exact-id grant.

#### Scenario: The tool is granted but the AI feature is disabled
- **GIVEN** an agent granted a mail tool and the `mail-reading` feature not enabled
- **WHEN** the agent invokes the tool
- **THEN** the call is refused and no mail is read

@e2e exclude covered by MailReadServiceTest as a control pair with testEnabledFeaturePassesTheGateAndFailsOnMailInstead.

### Requirement: A mail read is traced with its engine and without mail content (REQ-NCMAIL-005)

The record of a mail read SHALL identify the account, mailbox, message id, counts, timing and
outcome, and the run's trace SHALL identify the engine (provider and model) that processed the
mail, so a read on a hosted engine is recognisable. The record SHALL NOT contain any subject, body,
address or attachment name.

#### Scenario: An operator reviews an agent's mail activity
- **WHEN** the agent's tool invocation records are reviewed
- **THEN** each mail read shows its identifiers, counts, outcome and engine, and no subject, body, address or attachment name

@e2e exclude populating the oversight table needs a completed agent run against a live model; covered by FacadeToolInvokerTest.

### Requirement: A missing or changed Mail app degrades softly (REQ-NCMAIL-006)

Nextcloud Mail publishes no stable public contract, so hermiq SHALL resolve its services lazily
and probe their shape before use. When Mail is absent or its internal API has a different shape,
every mail tool SHALL return a structured error naming the cause, and the agent run SHALL continue.
Any future capability that writes a mail object SHALL mark it as agent-authored (REQ-AILBL-001) and
SHALL NOT be offered while it cannot.

#### Scenario: Mail is not installed
- **WHEN** an agent invokes a mail tool on an instance without Mail
- **THEN** it receives a structured error naming the missing app and its turn continues

@e2e exclude CI installs no Mail app, so every unit run takes this path; covered by MailReadServiceTest::testMailAbsentIsAStructuredErrorForEveryTool.

### Requirement: Contacts and Notes have create/update tools scoped to the acting user (REQ-NCWRITE-001)

hermiq SHALL offer `hermiq.upsertContact` and the Notes tools `hermiq.listNotes`,
`hermiq.createNote` and `hermiq.updateNote`, resolving only resources the acting user owns before
any data access. A contact upsert SHALL refuse the system address book, another user's (shared)
address book and an unknown id, even when the agent's grant allows that argument value. Notes is
optional: it is resolved lazily, and without the Notes app each Notes tool returns a structured
error and the run continues. `hermiq.createCalendarEvent` (REQ-SPCOV-006) SHALL refuse a
subscription or read-only calendar rather than write elsewhere.

Source: `openspec/changes/archive/2026-08-15-nc-native-write-tools/` (hermiq#221). Code: `lib/Mcp/NcNativeWriteToolDescriptors.php`, `lib/Service/NcNative/`.

#### Scenario: An agent targets an address book it does not own
- **WHEN** a contact upsert names the system address book, a book shared with the user, or an unknown id
- **THEN** the call is refused and no contact is written or returned

@e2e exclude a service-internal ownership guard with no rendered surface; covered by three ContactWriteServiceTest cases.

#### Scenario: The target calendar is not writable
- **WHEN** an event is created in a subscription or a read-only share
- **THEN** the call is refused with a structured error and no event is created elsewhere

@e2e exclude covered by CalendarWriteServiceTest::testReadOnlyCalendarIsRefused.

#### Scenario: Notes is not installed
- **WHEN** an agent invokes a Notes tool on an instance without Notes
- **THEN** it receives a structured error naming the missing app and its turn continues

@e2e exclude CI installs no Notes app; covered by NotesWriteServiceTest::testUnresolvableNotesReturnsStructuredErrorForEveryTool.

### Requirement: Creating an event with attendees is classified external and destructive (REQ-NCWRITE-002)

Because attendees receive invitation emails that cannot be recalled, `hermiq.createCalendarEvent`
SHALL declare reach `external` and `destructiveHint: true`, and its description SHALL say that
adding attendees sends them invitations. The invocation record SHALL count the attendees and SHALL
NOT contain their addresses. An event without attendees sends no invitation.

#### Scenario: An operator inspects the tool before granting it
- **WHEN** the calendar-event tool is shown in the tool catalogue
- **THEN** it is classified destructive and its description says attendees receive invitations

@e2e exclude proven in part by tests/e2e/spec-coverage/nc-native-write-tools.spec.ts (playwright) and tests/Unit/Mcp/HermiqToolProviderTest.php (phpunit): the calendar tool is offered in the grant matrix marked as needing an explicit grant, and its destructive hint is declared; no test asserts the wording of its description about invitations

#### Scenario: An agent creates an event with attendees
- **WHEN** an event is created with attendees
- **THEN** the record holds the number of attendees and not their addresses

@e2e exclude a live run would send real invitations from CI; covered by CalendarWriteServiceTest::testAttendeesAreAcceptedAndOnlyCounted.

### Requirement: Writes are recorded by identity, never by content, and nothing is deleted (REQ-NCWRITE-003)

Each write SHALL be recorded with the identity of the object written (file id or object UID) and
the acting agent, and SHALL NOT record the object's field values (no contact details, event
description or note body). No NC-native tool SHALL delete a calendar event, contact, note, file or
message.

#### Scenario: The tool surface is audited for delete verbs
- **WHEN** the NC-native write services are enumerated
- **THEN** none offers a delete operation

@e2e exclude a structural property, asserted by NotesWriteServiceTest::testNoWriteServiceExposesADeleteVerb.

#### Scenario: An operator reviews an agent's write activity
- **WHEN** the agent's invocation records are reviewed
- **THEN** each write names the object and the agent, and no field value of the object

@e2e exclude needs a completed agent run against a live model; covered by FacadeToolInvokerTest.

### Requirement: Every write tool declares honest hints and is default-denied (REQ-NCWRITE-004)

Each NC-native write tool SHALL declare `readOnlyHint: false` and a `destructiveHint` matching its
real effect, and SHALL therefore be left out of an agent's tools until an operator grants it by
exact id in the per-agent tool catalogue, where it is listed with its write classification. A
granted write tool's invocation SHALL pass the approval gate before data is written.

#### Scenario: An agent has no explicit grant
- **GIVEN** an agent whose granted tool list is empty
- **WHEN** its resolved tool set is computed
- **THEN** no NC-native write tool is in it

@e2e tests/e2e/spec-coverage/nc-native-write-tools.spec.ts

#### Scenario: An operator reviews an agent's available tools
- **WHEN** the per-agent tool catalogue is opened
- **THEN** every NC-native write tool is listed with its write classification and can be granted or withheld on its own

@e2e tests/e2e/spec-coverage/nc-native-write-tools.spec.ts

## User Stories

- As an agent builder, I want my agent to read and write Files/Contacts/Calendar/Deck so that it can act on real Nextcloud data.
- As an agent builder, I want my agent to send email on my behalf so that it can complete tasks that require outbound communication.
- As a security reviewer, I want every NC-native tool to enforce per-object authorization so that agents cannot access data outside the acting user's permissions.
- As a platform architect, I want remote-system calls centralized in OpenConnector so that Hermiq doesn't grow a second integration layer.

## Acceptance Criteria

- [ ] Files, Contacts, Calendar, Deck tool providers implement OR's `IMcpToolProvider`
- [ ] An `IMailer`-backed outbound email tool is registered the same way
- [ ] Every provider enforces a per-object IDOR guard before returning or mutating data
- [ ] No direct third-party HTTP calls exist in Hermiq tool provider code; all route via OpenConnector `CallService`
- [ ] Tools appear in the standard OR `ToolRegistry` tool listing alongside OR's native MCP tools

## Notes

Depends on OpenRegister's MCP stack (`McpServerController`, `McpToolsService`, `McpProviderBridge`,
`ToolRegistry`) and OpenConnector's `CallService`. Related: ADR-001 (Option C+ — Hermiq delegates
tools/governance to OR, connectors to OpenConnector). IDOR guard pattern should follow the
`hydra-gate-no-admin-idor` convention used elsewhere in the fleet.
