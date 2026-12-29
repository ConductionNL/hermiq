# session-surface Specification

## Purpose
The session surface is hermiq's Chat page: the list of a user's sessions with agents, the thread of the open session, and the start-a-session screen. This spec fixes its vocabulary (one word, session), how sessions are listed and grouped, what each row shows and offers, and how a UI claim about the page is verified.
## Requirements
### Requirement: The application MUST use one word for a session

Every user-visible string, component name, store, route name and API call on the session surface (the Chat page and its rename and delete modals) MUST say "session". "Conversation" survives in the frontend only where it names something else or something deprecated: the Talk bridge, where it is Nextcloud Talk's own word for a room; the wire keys the chat and stream endpoints read; the `hermiq-skill-conversational-authoring` spec name; and the comments that explain the deprecated `/api/conversations/*` aliases.

#### Scenario: A user reads the interface
- **WHEN** a user opens the session surface in English or in Dutch
- **THEN** no rendered string says "conversation", including strings that come from the Dutch catalogue rather than the English source
- @e2e exclude covered by tests/session-word.spec.js 'no English string on the surface says "conversation"' and 'no Dutch string on the surface says "conversation", except for a Talk room' (node, in check:specs)

#### Scenario: A developer greps the frontend
- **WHEN** `grep -ri conversation src/` is run after the change
- **THEN** the only hits are the Talk bridge, the chat and stream wire keys, the conversational-authoring spec name, and the comments explaining the deprecated API aliases
- @e2e exclude a source property; covered on the session surface (the Chat page and its session modals) by tests/session-word.spec.js 'a grep for "conversation" finds only the allowed names' (node, in check:specs)

### Requirement: Starting a new session MUST produce a visible result

The new-session control MUST change something the user can see, whether or not a session is open. With a session open it closes the thread and shows the start-a-session surface; with none open it moves focus to the first agent card's start button, so the click is never silently ignored.

#### Scenario: A session is open
- **WHEN** the user has a session open and activates the new-session control
- **THEN** the thread closes and the start-a-session surface is shown

#### Scenario: No session is open
- **WHEN** no session is open and the user activates the new-session control
- **THEN** the interface still changes visibly rather than appearing to ignore the click
- @e2e tests/e2e/spec-coverage/session-surface-start-and-rows.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'moves focus to the first agent card and scrolls to the top when New session is used with no session open' (vitest); the focus move is the visible change

### Requirement: The empty state MUST invite starting a session

When no session is selected, the thread column MUST show a "Start a session" empty state above the agent cards, and the cards MUST NOT be clipped by their scroll container.

#### Scenario: No session selected
- **WHEN** the user has no session selected
- **THEN** the thread column shows a "Start a session" empty state rather than a bare grid of agent cards
- @e2e tests/e2e/spec-coverage/session-surface-start-and-rows.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'shows the Start a session empty state while no session is selected, and not once one is' (vitest)

#### Scenario: Agent cards are fully visible
- **WHEN** the start-a-session surface renders its agent cards
- **THEN** the first row is fully visible, not clipped above the top of its scroll container

### Requirement: A session row MUST identify its agent and its time

Each row in the session list MUST show an icon for how the session started (by a person, cron, event or flow), the session title, and a line with the agent's name and the time the session was last updated. When the agent is no longer known, the line MUST show the time alone rather than an id the user cannot read.

#### Scenario: Reading the session list
- **WHEN** the session list renders a row for a session whose agent is known
- **THEN** the row shows the origin icon, the title, and the agent's name followed by the session's time, not a bare date
- @e2e tests/e2e/spec-coverage/session-surface-start-and-rows.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'shows the origin icon, the title and the agent name followed by the time on a row' (vitest)

#### Scenario: The agent has been deleted
- **WHEN** the session list renders a row whose agent is not in the loaded agent list
- **THEN** the row's meta line shows only the session's time
- @e2e tests/e2e/spec-coverage/session-surface-start-and-rows.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'shows only the time when the row's agent is not in the loaded agent list' (vitest)

### Requirement: Session row actions MUST live in an action menu

Each session row MUST carry a "Session actions" menu instead of a single archive button. The menu MUST offer Continue (disabled for the session already open), Archive session (Restore session on the Archive tab) and Delete session. Archive, Restore and Delete MUST NOT be offered to a user who only takes part in the session; Invite colleagues MUST appear only when the user may invite.

#### Scenario: Acting on an own session
- **WHEN** the owner of a session opens its row's action menu on the Active tab
- **THEN** Continue, Archive session and Delete session are offered, replacing the single archive button
- @e2e tests/e2e/spec-coverage/session-row-actions.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'offers Continue, Archive session and Delete session to the owner of an active session' (vitest)

#### Scenario: Acting on an archived session
- **WHEN** the owner opens the action menu of a row on the Archive tab
- **THEN** Restore session is offered in place of Archive session
- @e2e tests/e2e/spec-coverage/session-row-actions.spec.ts; unit: tests/vitest/chat-session-action-menu.spec.js 'offers Restore session in place of Archive session on the Archive tab' (vitest)

#### Scenario: A participant opens the menu
- **WHEN** a user whose role in the session is participant opens the row's action menu
- **THEN** Continue is offered and Archive session, Restore session and Delete session are not
- @e2e exclude covered by tests/vitest/chat-session-action-menu.spec.js 'offers a participant Continue only, with no Archive, Restore or Delete' (vitest)
- @e2e exclude a shared session needs a second user; covered by tests/vitest/chat-template-wiring.spec.js 'a participant row has no archive, restore, delete or invite action' (vitest)

### Requirement: Human and automated sessions MUST be listed separately

The session list MUST group the user's own sessions by their trigger origin: "Started by you" for origin `human`, "Started automatically" for `cron`, `event` or `flow`. Sessions the user only takes part in sit in a third group, "Shared with me". When only one group has sessions, its heading is left out because the tab label already says what it holds. A person's chat and a session a schedule started are not the same thing to a user deciding what needs attention.

#### Scenario: An automated session exists
- **WHEN** a session carries a trigger origin of `cron`, `event`, or `flow`
- **THEN** it appears in the automated group and NOT in the human group
- @e2e exclude covered by tests/vitest/chat-page.spec.js 'lists cron, event and flow sessions as automated and human ones as started by you' (vitest)

#### Scenario: A human session exists
- **WHEN** a session carries trigger origin `human`
- **THEN** it appears in the human group and NOT in the automated group
- @e2e exclude covered by tests/vitest/chat-page.spec.js 'lists cron, event and flow sessions as automated and human ones as started by you' (vitest)

#### Scenario: Verifying the split
- **WHEN** the split is tested
- **THEN** it is tested against a session that actually carries a non-`human` origin, because every migrated session is `human`, so an empty automated group renders identically whether the split works or is broken, and proves nothing
- @e2e exclude covered by tests/vitest/chat-page.spec.js 'lists cron, event and flow sessions as automated and human ones as started by you' (vitest)

### Requirement: UI verification MUST run against a confirmed-fresh bundle

A UI claim about this surface MUST be made against a bundle confirmed to be the one just built. Nextcloud's `?v=` cache-buster is keyed on the app version, so rebuilding the frontend without bumping it leaves the browser running the previous bundle: the UI can look unchanged after a correct fix, or correct after a broken one.

#### Scenario: Verifying any of the above in a browser
- **WHEN** a UI claim is about to be made
- **THEN** the app version has been bumped and the served bundle has been confirmed to contain a string unique to the change, before the observation is trusted
- @e2e exclude a rule for whoever verifies the UI by hand, not behaviour of the app; no test can assert it

### Requirement: A session may name the record it is about

A session SHALL be able to carry its subject in `metadata.subject` (`objectUuid`, `register`, `schema`, `appId`). A session started from a turn whose page context names `objectUuid` SHALL record that record as its subject; later turns SHALL NOT change it.

#### Scenario: A chat started on a case page
- **GIVEN** a user sends a first message from a case page whose context names the case's `objectUuid`
- **WHEN** hermiq creates the session
- **THEN** the session's `metadata.subject.objectUuid` SHALL be the case's uuid
- @e2e exclude covered by ChatStreamControllerTest::testAFirstTurnOnACasePageRecordsTheSubject (phpunit)

### Requirement: The session list can be narrowed to one record

`GET /api/sessions?subject=<objectUuid>` SHALL return only the sessions the caller may read whose subject is that record, most recent activity first. It SHALL NOT list a session the caller cannot read.

#### Scenario: The latest session about a case
- **GIVEN** the caller has two sessions about a case and one about another case
- **WHEN** the caller lists sessions with `subject` set to the first case and `limit=1`
- **THEN** the answer SHALL hold the most recently active of the two
- @e2e exclude covered by SessionControllerSubjectTest::testLimitOneIsTheLatestSessionAboutTheRecord (phpunit)

#### Scenario: Another user's session about the same case
- **GIVEN** another user has a session about the case and the caller does not take part in it
- **WHEN** the caller lists sessions with `subject` set to the case
- **THEN** that session SHALL NOT be in the answer
- @e2e exclude covered by SessionControllerSubjectTest::testAnotherUsersSessionAboutTheRecordIsNotListed (phpunit)

### Requirement: A session's messages come with the approvals waiting on its owner

`GET /api/sessions/{uuid}/messages` SHALL return `pendingApprovals` for the session's agent, in the shape the stream's `final` event uses, to a caller who may read the session.

#### Scenario: A reopened session with a pending proposal
- **GIVEN** a session whose agent waits on one approval by the owner
- **WHEN** the owner reads the session's messages
- **THEN** the answer SHALL carry that approval in `pendingApprovals`
- @e2e exclude covered by SessionControllerSubjectTest::testMessagesCarryThePendingApprovalsForTheCaller (phpunit)

### Requirement: A person can search their own sessions by title and content (REQ-SSRCH-001)

Hermiq MUST accept a `search` term on `GET /api/sessions` and MUST return only the caller's own sessions whose title or turn text matches it, within the tab asked for. Each result MUST carry an excerpt and the uuid of the first matching turn. Without a `search` term the list MUST behave as before.

#### Scenario: A tax officer finds the session about a WOZ objection
- GIVEN a municipal tax officer with 40 sessions, one of which contains the turn "Hoe beoordeel ik een WOZ-bezwaar over een monument?"
- WHEN they type "monument" in the search field on `/chat`
- THEN the list shows that one session with the excerpt, and opening it scrolls to the matching turn
- e2e: `tests/e2e/spec-coverage/session-search-and-bulk.spec.ts`

#### Scenario: Another person's words never appear
- GIVEN a shared session owned by a colleague in which the officer took part
- WHEN the officer searches for a word only that session contains
- THEN the search returns no result
- @e2e exclude needs two identities and a shared session; covered by tests/Unit/Controller/SessionSearchAndBulkTest.php::testAColleaguesSessionNeverAnswers (phpunit: a turn of a colleague's session that matches the term gives no result and a total of 0).

### Requirement: A person can archive, restore or delete several sessions in one action (REQ-SSRCH-002)

Hermiq MUST offer `POST /api/sessions/bulk` with an action of `archive`, `restore` or `delete` and 1 to 100 session uuids. It MUST check each uuid as the caller's own and MUST answer per uuid. A uuid that is not the caller's MUST be reported the same way as a missing one.

#### Scenario: A team lead clears out last year's test sessions
- GIVEN a team lead on the Archive tab of `/chat` with 12 archived test sessions
- WHEN they choose "Select", tick all 12 and choose Delete, then confirm "Delete 12 sessions? This cannot be undone."
- THEN all 12 sessions leave the list, and a reload does not bring them back
- e2e: `tests/e2e/spec-coverage/session-search-and-bulk.spec.ts`

#### Scenario: A foreign uuid in the batch changes nothing
- GIVEN a bulk request that names two of the caller's sessions and one of a colleague's
- WHEN the caller sends it with action `delete`
- THEN the two own sessions are deleted, the colleague's session is untouched, and its entry in the answer says `not_found`
- @e2e exclude a crafted request body; covered by tests/Unit/Controller/SessionSearchAndBulkTest.php::testBulkDeleteSkipsAForeignSession (phpunit: the colleague's uuid answers `not_found`).

### Requirement: Deleting a session removes everything that belongs to it (REQ-SSRCH-003)

Every permanent delete of a session, single or bulk, MUST remove its feedback, then its turns, then the session itself.

#### Scenario: No feedback is left behind
- GIVEN a session with two turns that carry thumbs-up feedback
- WHEN its owner deletes it permanently
- THEN no feedback object with that session's id remains
- @e2e exclude orphan objects are not visible in the page; covered by tests/Unit/Controller/SessionControllerTest.php::testDestroyPermanentDeletesFeedbackThenMessagesThenConversation (phpunit: the feedback is deleted before the messages and the conversation).

