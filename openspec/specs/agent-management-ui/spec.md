# Agent Management UI Specification

**Status**: active (shipped to `main` v0.1.10; agent catalog + attach-schedule + Run-now + run-history live-verified)
**Standards**: WCAG 2.1 AA
**Feature tier**: MVP

**OpenSpec changes:**
- `openspec/changes/agent-management-ui/` — agent catalog + detail + schedule modals + run-now endpoint + run-history view (kind: code)
- `openspec/changes/archive/2026-10-02-agents-instruction-variables/`: placeholders in an agent's instructions and start fields before a conversation (kind: code)

## Purpose

Give users a Nextcloud-native interface to manage agents and their schedules: browse an
agent catalog, create/configure an agent, attach schedules, trigger a run manually, and
review run history. This is the "+" in Option C+ — Hermiq owns the management surface while
the agents themselves live in OpenRegister.

## Requirements

### Requirement: Agent catalog [MVP]
The system MUST list the agents the user may see, showing name, model, whether a schedule is attached, and last-run status.

#### Scenario: Open the agent catalog
@e2e tests/e2e/spec-coverage/agent-detail-memory-and-catalog.spec.ts
- GIVEN a user with access to several agents
- WHEN they open Hermiq
- THEN the system MUST show those agents (scoped by Nextcloud group/RBAC) with their schedule and last-run status

### Requirement: Create and configure an agent [MVP]
The system MUST let a user create an agent (name, model/provider, prompt, enabled tools) via
a create form, and MUST let a user edit an existing agent's configuration fields inline from
the agent detail view using a schema-driven, click-to-edit widget, persisting via
OpenRegister. Tenancy/noise fields (invited users, groups, views, private flag, quotas,
acting user, configuration, context refs, skill installs) MUST NOT be shown in the inline
config widget. The Provider and Model fields MUST be presented as selectable options drawn
from the caller's effective `ModelPolicy` rather than free text, and the system MUST reject
saving an agent whose provider/model falls outside that effective policy.

#### Scenario: Create an agent
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- **GIVEN** the create form
- **WHEN** the user fills in name, selects a model, writes a prompt, and saves
- **THEN** the system MUST create the agent as an OpenRegister object owned by the user's organisation

#### Scenario: Edit a config field inline from the detail view
@e2e tests/e2e/spec-coverage/agent-detail-grid-and-inline-edit.spec.ts
- **GIVEN** an agent detail view rendering the schema-driven config widget
- **WHEN** the user clicks a config field (e.g. name, prompt, temperature) and saves a new value
- **THEN** the system MUST persist the change via OpenRegister
- **AND** the detail view MUST reflect the saved value without opening the Edit modal

#### Scenario: Edit the tool allowlist inline from the detail view
- **GIVEN** an agent detail view rendering the schema-driven config widget
- **WHEN** the user opens the tools field
- **THEN** the system MUST present the current, dynamically-fetched tool catalog as selectable options
- **AND** selecting or deselecting tools and saving MUST persist the updated tool allowlist via OpenRegister
@e2e exclude live-verified end-to-end: opening the tools field rendered the dynamic /api/agents/tools catalog, selecting a tool and confirming issued the agent PUT (200), and the Tools cell displayed the saved tool. Dedicated Playwright coverage deferred.

#### Scenario: Model and Provider choices are filtered to the organisation's policy
@e2e tests/e2e/spec-coverage/agent-form-model-policy.spec.ts
- **GIVEN** the create/edit agent form for a user in an organisation whose effective
  `ModelPolicy` allows only `ollama` (any model)
- **WHEN** the user opens the Provider field
- **THEN** the system MUST offer only `ollama` as a selectable provider
- **AND** the Model field MUST be populated from the models available for the chosen provider
  under the effective policy, not a free-text input

#### Scenario: Saving an out-of-policy provider/model is rejected
- **GIVEN** an agent form pre-filled (e.g. via a raw API edit or a stale form state) with a
  provider/model combination outside the caller's effective policy
- **WHEN** the user attempts to save
- **THEN** the system MUST reject the save with a clear error naming the disallowed
  provider/model
- **AND** the agent's previously-saved (in-policy or unset) configuration MUST remain
  unchanged
- @e2e exclude covered by AgentModelPolicyGuardListenerTest::testANewAgentOutsideThePolicyIsRefusedNamingTheModel (phpunit)

### Requirement: Attach a schedule and run now [MVP]
From an agent's detail view the user MUST be able to add/edit a schedule (see `agent-schedule`),
trigger an immediate real run, and trigger a dry-run preview that makes no real side effects.

<!-- Previous behavior: this requirement covered only the real "Run now" action. run-replay-and-dry-run
adds a second, clearly distinguished "Dry-run" action beside it, sharing the same schedule/agent
binding and the same disabled/loading affordances. -->

#### Scenario: Run an agent manually
- GIVEN an agent detail view
- WHEN the user clicks "Run now"
- THEN the system MUST start a run under the user's identity and show its result and audit entry

#### Scenario: Preview an agent run without side effects
- GIVEN an agent detail view with a schedule attached
- WHEN the user clicks "Dry-run"
- THEN the system MUST run the agent's real prompt/model/tools with side-effecting tool calls
  neutralised, and show the resulting step timeline clearly labelled as a dry-run
- AND no real side effect (message sent, object written, notification delivered) MUST occur
@e2e exclude covered by ScheduleServiceTest::testDryRunNowWritesMarkedAuditEntryAndDoesNotMutateSchedule (phpunit)

#### Scenario: Dry-run is unavailable without the in-app engine
- GIVEN an agent whose instance has `hermiq.engine.enabled` off (the default)
- WHEN the user clicks "Dry-run"
- THEN the system MUST show a clear, actionable message explaining the feature flag is required,
  rather than silently running the agent for real
@e2e exclude covered by ScheduleServiceTest::testDryRunNowThrowsWhenEngineDisabled (phpunit)

### Requirement: Run history view [MVP]
Each agent's detail view MUST show its run history (see `run-audit-log`) with status, timing, and
output/audit links, MUST let the user expand any run to see its step timeline and download that run's
trace as a redacted JSON file, and MUST let the user replay any past run as a dry-run and see a
step-by-step diff against the original.

<!-- Previous behavior: this requirement covered viewing and downloading a run's trace.
run-replay-and-dry-run adds a "Replay" action per run and a diff render against the original run,
built on the same trace data already fetched for the Details expand. -->

#### Scenario: View an agent's run history
- GIVEN an agent detail view for an agent whose schedule has run
- WHEN the user views the Run history section
- THEN the system MUST list past runs with their status, timing, and output/audit links
- AND an agent with no runs MUST show an empty-state hint instead of an error
- AND a dry-run/replay entry MUST be visually distinguished from a real run in the list
@e2e exclude covered in part by tests/vitest/run-widgets-rendered.spec.js (vitest): an agent whose schedule has not run shows the "No runs yet." hint and no error. Not asserted: the output and audit links, and a dry-run entry looking different from a real run (the list shows no such distinction today)

#### Scenario: View a run's step timeline
- GIVEN an agent detail view showing a completed run in the Run history section
- WHEN the user expands that run
- THEN the system MUST render its ordered step timeline (each step's type, name, duration, and
  outcome) fetched from the run-trace endpoint
- AND a run whose execution path did not record tool-call detail MUST show that plainly rather than
  appearing to have no tool activity
- AND a `would-have-called` step MUST show its (redacted) arguments alongside its name

#### Scenario: Download a run's trace as JSON
- GIVEN an agent detail view showing a completed run in the Run history section
- WHEN the user chooses "Download trace (JSON)" for that run
- THEN the system MUST retrieve the run's full trace via the owner-scoped endpoint and save it as a
  local JSON file
- AND the downloaded content MUST be the same already-redacted data shown in the expanded timeline
@e2e exclude covered by tests/vitest/json-download.spec.js 'downloads the expanded trace as run-trace-<id>.json' (vitest)

#### Scenario: Replay a past run and see the diff
- GIVEN a completed run in the Run history section
- WHEN the user chooses "Replay" for that run
- THEN the system MUST re-execute that run's exact recorded prompt as a dry-run
- AND MUST show, per tool-call position, whether the replay's tool matches the original, and whether
  the final output text changed
@e2e exclude the per-position match and the changed output are asserted by ScheduleServiceTest::testReplayRunDiffDetectsChangedToolSequence (phpunit); that the replay re-sends the recorded prompt is not asserted yet, and the button flow is asserted by tests/vitest/run-widgets-rendered.spec.js (vitest)

#### Scenario: Replay is refused for a gated or blocked schedule
- GIVEN a schedule whose kill-switch is engaged, budget is exhausted, or that requires approval
- WHEN the user chooses "Replay" for one of its past runs
- THEN the system MUST show the same gate-refusal message a blocked "Dry-run"/"Run now" attempt would
  show, rather than silently failing
@e2e exclude covered by tests/vitest/run-widgets-rendered.spec.js (vitest): a replay the server refuses shows the server's refusal message as an error and renders no preview

### Requirement: Agent detail manages skills in place [MVP]
The agent detail view MUST list the agent's installed skills, let the user attach an
uninstalled catalog skill, and let the user detach an installed skill, without navigating
away from the detail page.

#### Scenario: Attach a skill from the detail page
@e2e tests/e2e/spec-coverage/agent-skills-attach-detach.spec.ts
- GIVEN an agent detail view and a `Skill` in `active` state not yet installed on this agent
- WHEN the user selects it in the attach picker
- THEN the system MUST install the skill onto the agent
- AND the detail view MUST show the skill in the installed list afterward
- e2e: `tests/e2e/spec-coverage/agent-skills-attach-detach.spec.ts`

#### Scenario: Detach a skill from the detail page
@e2e tests/e2e/spec-coverage/agent-skills-attach-detach.spec.ts
- GIVEN an agent detail view showing an installed skill
- WHEN the user triggers the detach action for that skill
- THEN the system MUST remove the skill from the agent's installed skills
- AND the detail view MUST no longer show the skill in the installed list afterward
- e2e: `tests/e2e/spec-coverage/agent-skills-attach-detach.spec.ts`

### Requirement: Agent detail manages memory in place [MVP]
The agent detail view MUST show the agent's memory (char-budget bar, entry list, add-fact
input, Consolidate action) using the same implementation as the standalone memory view, so
memory can be reviewed and updated without leaving the detail page.

#### Scenario: Add a memory fact from the detail page
@e2e tests/e2e/spec-coverage/agent-detail-memory-and-catalog.spec.ts
- GIVEN an agent detail view with its Memory section visible
- WHEN the user submits a new fact via the add-fact input
- THEN the system MUST persist the fact to the agent's `Memory` object
- AND the fact MUST appear in the entry list without a full page navigation
- e2e: `tests/e2e/spec-coverage/agent-detail-memory-and-catalog.spec.ts`

### Requirement: Agent detail manages the webhook trigger in place [MVP]

The agent detail view MUST show whether a webhook trigger is configured for
the agent, its enabled state, masked secret prefix, and last-used time, and
MUST let the owner create, rotate, and revoke the webhook secret without
navigating away from the detail page (see `agent-webhook-trigger` for the
backend secret-lifecycle contract this panel drives). A newly created or
rotated secret MUST be shown in a copy-once reveal dialog that cannot be
reopened after dismissal — the panel never displays the full secret again
afterward, only its prefix.

#### Scenario: Creating a webhook from the agent detail page

@e2e tests/e2e/spec-coverage/agent-webhook-panel.spec.ts
- **GIVEN** an agent detail view for an agent with no webhook configured
- **WHEN** the owner clicks "Create webhook"
- **THEN** the system MUST create the secret and show it once in a
  copy-to-clipboard dialog
- **AND** the panel MUST subsequently show the webhook as enabled with a
  masked secret prefix, never the full secret
- e2e: `tests/e2e/spec-coverage/agent-webhook-panel.spec.ts`

#### Scenario: Rotating a webhook secret from the agent detail page

@e2e tests/e2e/spec-coverage/agent-webhook-panel.spec.ts
- **GIVEN** an agent detail view showing an enabled webhook
- **WHEN** the owner rotates its secret
- **THEN** the system MUST show the new secret once in the same copy-once
  dialog
- **AND** the panel MUST reflect the updated `rotatedAt` timestamp afterward
- e2e: `tests/e2e/spec-coverage/agent-webhook-panel.spec.ts`

#### Scenario: Revoking a webhook from the agent detail page

@e2e tests/e2e/spec-coverage/agent-webhook-panel.spec.ts
- **GIVEN** an agent detail view showing an enabled webhook
- **WHEN** the owner revokes it
- **THEN** the panel MUST show the webhook as disabled
- **AND** the trigger endpoint MUST reject subsequent requests for that agent
- e2e: `tests/e2e/spec-coverage/agent-webhook-panel.spec.ts`

### Requirement: Agent detail manages the delegation allowlist in place [MVP]
The system MUST let a user edit an agent's `delegationAllowlist` (which other agents it may delegate
a sub-task to) from the agent create/edit form, presenting the caller's visible agent catalog as
selectable options, and MUST default a newly created agent's `delegationAllowlist` to empty.

#### Scenario: Configure an agent's delegation allowlist
@e2e tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts
- **GIVEN** the agent create/edit form for agent A, with other agents B and C visible in the
  caller's agent catalog
- **WHEN** the user selects agent B in the delegation-allowlist field and saves
- **THEN** the system MUST persist agent A's `delegationAllowlist` as containing agent B's UUID via
  OpenRegister
- **AND** agent C MUST remain excluded from agent A's `delegationAllowlist` until explicitly added
- e2e: `tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts`

#### Scenario: A newly created agent cannot delegate until configured
@e2e tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts
- **GIVEN** the agent create form with the delegation-allowlist field left empty
- **WHEN** the user saves the new agent
- **THEN** the system MUST create the agent with `delegationAllowlist: []`
- **AND** the new agent MUST be unable to delegate to any other agent until an admin explicitly
  adds one
- e2e: `tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts`

#### Scenario: An agent cannot select itself in its own allowlist
@e2e tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts
- **GIVEN** the agent edit form for agent A
- **WHEN** the user opens the delegation-allowlist field
- **THEN** the system MUST NOT offer agent A itself as a selectable option
- e2e: `tests/e2e/spec-coverage/agent-delegation-allowlist.spec.ts`

### Requirement: Only an agent's owner may change it

An agent object MUST reject `create`, `update` and `delete` from any principal
that is neither its owner nor an instance admin, and this MUST be enforced by
OpenRegister on the object itself rather than by any Hermiq controller — the
app's own editor writes straight to the OpenRegister objects API and never
passes through Hermiq's guarded endpoints, so a controller-side check cannot see
the request at all.

#### Scenario: A non-owner cannot rewrite an agent's tool grants

- **GIVEN** an agent owned by one user, granting only a read tool
- **WHEN** a different authenticated user PUTs that agent with a grant for an
  irreversible external tool
- **THEN** the write MUST be refused with 403
- **AND** the stored grants MUST remain exactly as the owner left them
@e2e tests/e2e/spec-coverage/tool-grant-reach.spec.ts — "a non-owner is refused on BOTH grant write paths" asserts this against the generic OpenRegister object path AND Hermiq's own endpoint, and re-reads the stored grants afterwards.

#### Scenario: A non-owner cannot repoint an agent's model or instructions

- **GIVEN** an agent owned by one user
- **WHEN** a different authenticated user PUTs that agent with a changed
  `prompt`, `model`, `requiresApproval` or `delegationAllowlist`
- **THEN** the write MUST be refused
@e2e exclude Same request shape and same gate as the scenario above; a second browser-driven copy would assert the same code path twice.

### Requirement: Closing the write path MUST NOT close the read path

Agents MUST remain readable by the principals who can read them today, because
Hermiq shares agents through its own `invitedUsers` and `groups` fields — checked
in PHP after the object is fetched — and never projects those into OpenRegister
object grants. An authorization block that admitted only the owner would close
the hole and break sharing in the same commit.

#### Scenario: A non-owner who may see an agent still sees it

- **GIVEN** an agent owned by one user
- **WHEN** a different authenticated user reads that agent
- **THEN** the read MUST succeed
@e2e exclude Cross-user read against the OpenRegister objects API, outside the browser session model.

#### Scenario: The owner retains full control

- **GIVEN** an agent owned by one user
- **WHEN** its owner updates it
- **THEN** the update MUST succeed
@e2e exclude The control row that distinguishes a working fix from one that denies everybody; covered by the live four-way check recorded in the archived proposal.

### Requirement: An agent can be switched off and on without deleting it (REQ-AGOFF-001)

The system MUST let the agent owner, an instance admin, or the owner of the agent's organisation switch an agent off and on from the agent page. Switching off MUST require a reason. The system MUST record who switched the agent, when and why, on the agent and in the audit trail. Any other user MUST get HTTP 403.

#### Scenario: An organisation admin switches off an agent that sends wrong reminders
@e2e tests/e2e/spec-coverage/agents-switch-off-and-stop.spec.ts
- GIVEN an organisation admin on the page of the agent "Permit reminder" owned by a colleague
- WHEN they choose "Switch off", enter the reason "Sends reminders for closed permits" and confirm
- THEN the page shows "Switched off" with their name, the time and the reason, and the agent catalog shows the agent as switched off

#### Scenario: A colleague without rights cannot switch the agent
- GIVEN a user who neither owns the agent nor administers its organisation
- WHEN they call `POST /api/agents/{id}/availability` with `active` false
- THEN the answer is HTTP 403 and the agent stays on
- @e2e exclude authorization contract on the endpoint, covered by PHPUnit and Newman

#### Scenario: Switching on again
@e2e tests/e2e/spec-coverage/agents-switch-off-and-stop.spec.ts
- GIVEN a switched-off agent
- WHEN its owner chooses "Switch on"
- THEN the agent runs again from chat and its schedules fire at their next due time

### Requirement: A switched-off agent does not run on any path (REQ-AGOFF-002)

The system MUST refuse to start a turn for a switched-off agent from chat, the chat stream, Talk, the ContextAgent provider, the case assistant surface, a schedule, run now, a webhook, a flow and a delegation. A scheduled occurrence MUST be recorded as `skipped_agent_off` and its next run MUST advance. A chat request MUST get HTTP 409 with the message "This agent is switched off."

#### Scenario: A schedule of a switched-off agent is skipped and recorded
- GIVEN a switched-off agent with a schedule due now
- WHEN the scheduler runs
- THEN no model is called, the run history shows the occurrence as skipped because the agent is switched off, and the next run moves to the following due time
- @e2e exclude background job, covered by PHPUnit on ScheduleService

#### Scenario: A person opens chat with a switched-off agent
@e2e tests/e2e/spec-coverage/agents-switch-off-and-stop.spec.ts
- GIVEN a switched-off agent
- WHEN a user sends it a message on the chat page
- THEN the chat shows "This agent is switched off." and no answer is generated

### Requirement: A run in progress stops when its agent is switched off (REQ-AGOFF-003)

The system MUST stop a running turn of an agent that is switched off while it runs, no later than the turn's next tool call. The run trace MUST record the step "Stopped: agent switched off".

#### Scenario: An agent in a loop is stopped by its owner
- GIVEN an agent in the middle of a turn that keeps calling a search tool
- WHEN its owner switches it off
- THEN the next tool call is not made, the turn ends, and the run trace shows "Stopped: agent switched off"
- @e2e exclude timing-dependent engine behaviour, covered by PHPUnit on FacadeToolInvoker and ToolLoop

### Requirement: Deleting an agent removes its schedules (REQ-AGOFF-004)

The system MUST delete every schedule of an agent when the agent is deleted, declared as `onDelete: CASCADE` on `Schedule.agentId`. The delete confirmation MUST say how many schedules are deleted with the agent.

#### Scenario: An agent with two schedules is deleted
@e2e tests/e2e/spec-coverage/agents-switch-off-and-stop.spec.ts
- GIVEN the owner of an agent with two schedules on the agent catalog
- WHEN they choose delete on its row
- THEN the confirmation says "2 schedules are deleted with this agent", and after confirming neither schedule exists or fires

### Requirement: An agent owner ties an agent to the app it serves (REQ-APPAG-001)

The system MUST let an agent owner choose on the agent form the app the agent serves, from the installed apps and OpenBuild applications, and store it in `applicationSlug`.

#### Scenario: An owner ties an agent to a built app
- GIVEN the owner of the agent "Subsidy desk helper" on its agent form
- WHEN they choose the app "subsidies" under "App this agent serves" and save
- THEN the agent page shows "App: subsidies"

### Requirement: An organisation admin picks the agent that answers in an app (REQ-APPAG-002)

The system MUST let an organisation admin mark one agent per app per organisation as the app's assistant, and the choice MUST hold only while the agent serves that app. When a chat request names no agent, both chat endpoints MUST answer with that app's assistant if the user may use it, else with an accessible agent of that app, else with the first accessible agent. A second assistant for the same app MUST be refused with HTTP 409.

#### Scenario: The companion in a built app answers with that app's agent
- GIVEN the agent "Subsidy desk helper" marked as the assistant for "subsidies"
- WHEN a user opens the companion on a page of the subsidies app and asks a question
- THEN the answer comes from "Subsidy desk helper", named at the top of the chat panel

#### Scenario: A second assistant for the same app is refused
@e2e tests/e2e/spec-coverage/agent-app-assistant.spec.ts
- GIVEN an app that already has an assistant
- WHEN an organisation admin marks another agent as its assistant
- THEN the save is refused with "Another agent already answers in this app"
- e2e: `tests/e2e/spec-coverage/agent-app-assistant.spec.ts`

### Requirement: An app's agent answers from the app's data first (REQ-APPAG-003)

The system MUST scope object retrieval of an agent tied to an app, and with no views of its own, to that app's registers (the registers OpenRegister records as imported by that app). Each source in the answer MUST name the register it came from.

#### Scenario: A question in a built app is answered from its records
- GIVEN a built app "subsidies" with a register of applications and an agent tied to it
- WHEN a user asks the companion "How many applications are waiting for a decision?"
- THEN the answer cites records from the subsidies register only

### Requirement: Placeholders in an agent's instructions are filled in per turn (REQ-AGVAR-001)

The system MUST replace the placeholders `{{user.displayName}}`, `{{user.id}}`, `{{user.language}}`, `{{organisation.name}}`, `{{today}}`, `{{now}}`, `{{agent.name}}`, `{{app.id}}` and `{{field.<key>}}` in `Agent.prompt` at the start of every turn, for the acting person. It MUST NOT treat any other text of the turn as a template. An unknown placeholder MUST be left as written.

#### Scenario: An agent greets a person by name and knows the date
- GIVEN an agent whose instructions say "Address {{user.displayName}}. Today is {{today}}."
- WHEN the case handler Fatima el Amrani sends it a message on 27 September 2026
- THEN the model receives "Address Fatima el Amrani. Today is 2026-09-27."
- @e2e exclude model input, covered by PHPUnit on PromptVariableResolver and ResponseGenerationHandler

#### Scenario: The owner previews the filled-in instructions
@e2e tests/e2e/spec-coverage/agents-instruction-variables.spec.ts
- GIVEN the owner of that agent on its agent form
- WHEN they choose "Preview"
- THEN the preview shows the instructions with their own name and today's date

### Requirement: An agent can ask for fields before a conversation starts (REQ-AGVAR-002)

The system MUST let an agent owner declare up to ten start fields of type short text, long text, choice, number or date. When a person starts a session with that agent, the chat page MUST show the fields before the composer and MUST NOT send the first message until every required field is filled. The answers MUST be stored on the session and usable as `{{field.<key>}}`.

#### Scenario: A person picks a department before asking
@e2e tests/e2e/spec-coverage/agents-instruction-variables.spec.ts
- GIVEN an agent with a required choice field "Department" with the options "Permits" and "Taxes"
- WHEN a person starts a new session with it
- THEN the chat page asks for the department first, and after choosing "Permits" and sending a question the session header shows "Department: Permits"

#### Scenario: A scheduled run uses the default answers
- GIVEN an agent with a start field whose default is "Permits" and a schedule with no values of its own
- WHEN the schedule runs
- THEN the instructions receive "Permits" for that field
- @e2e exclude background job, covered by PHPUnit on ScheduleService

### Requirement: The agent page shows what an agent may use (REQ-SPCOV-001)

The agent page SHALL show, on one page, the skills installed on the agent, the tools it is
granted and the model and provider it runs on. A person SHALL see all three without leaving
the page or opening a dialog.

Rows: `ag-capability-profile`. Board: `hermiq/HmAgent`.

#### Scenario: An owner checks what an agent can reach
@e2e tests/e2e/spec-coverage/spec-coverage-built-rows.spec.ts
- **GIVEN** an agent "Permit helper" with the skill "Summarise a permit", a read grant on the
  permits schema and the model `qwen2.5` on `ollama`
- **WHEN** its owner opens the agent page
- **THEN** the page lists the skill "Summarise a permit", the read grant on permits and
  "ollama, qwen2.5"
- **AND** no dialog has to be opened to see them

### Requirement: An agent answers with the temperature its owner sets (REQ-SPCOV-002)

The agent form SHALL offer a temperature from 0 to 2. The system SHALL send the saved value
to the model provider on every turn of that agent, and SHALL refuse a value outside 0 to 2.

Rows: `dm-temperature`. Board: `hermiq/HmEditAgent`.

#### Scenario: A low temperature reaches the provider
- **GIVEN** an agent whose owner set the temperature to 0.2 and saved
- **WHEN** a person sends that agent a message
- **THEN** the provider request carries the temperature 0.2
@e2e exclude The provider request is built on the server and is not visible in the browser; covered by ProviderFactoryDriverOptionsTest (the agent's temperature on the driver options).

#### Scenario: A value out of range is refused

@e2e tests/e2e/spec-coverage/spec-coverage-built-rows.spec.ts
- **WHEN** the owner enters 3 as the temperature and saves
- **THEN** the form says the temperature must be between 0 and 2
- **AND** the stored agent keeps its old temperature

### Requirement: A described agent becomes a draft in chat (REQ-AGBUILD-001)

The system MUST provide a seeded "Agent builder" agent that answers a description of an agent with a draft in a `hermiq-agent-draft` block, holding name, description, instructions, provider, model, tools, sharing and an optional schedule. The builder MUST NOT create, change or delete any agent itself.

#### Scenario: A team lead describes an agent
- GIVEN a team lead chatting with "Agent builder"
- WHEN they write "An agent that summarises new objections every Monday at eight and posts them in the legal team's Talk room"
- THEN the answer explains the proposed agent and carries a draft, and the agent catalog still has no new agent

### Requirement: A draft opens in the full agent form after a check (REQ-AGBUILD-002)

The system MUST offer "Open as agent" on an assistant message that carries a draft. It MUST check the draft against the tool catalogue, the organisation's model policy, the groups the user can see and the schedule syntax, and MUST open the full agent form pre-filled with the draft and each finding shown next to its field. The agent MUST only exist after the person saves the form.

#### Scenario: The team lead opens the draft and fixes the model
@e2e tests/e2e/spec-coverage/agents-plain-language-builder.spec.ts
- GIVEN the draft from the previous scenario names a model the organisation's policy does not allow
- WHEN the team lead chooses "Open as agent"
- THEN the agent form opens with every field filled in, the model field says "Not allowed by your organisation" and suggests an allowed model, and after choosing it and saving the agent appears in the catalog

#### Scenario: The proposed schedule is offered after saving
@e2e tests/e2e/spec-coverage/agents-plain-language-builder.spec.ts
- GIVEN a saved agent from a draft with a weekly schedule
- WHEN the agent form closes
- THEN the schedule form opens pre-filled with "every Monday at 08:00", and the team lead saves or skips it

#### Scenario: The draft check refuses a malformed draft
- GIVEN a draft block that is not valid JSON
- WHEN `POST /api/agents/draft-check` receives it
- THEN the answer is HTTP 422 with "This draft could not be read" and no form opens
- @e2e exclude API contract, covered by PHPUnit and Newman

### Requirement: An agent owner decides who can use the agent (REQ-AGSHARE-001)

The system MUST let an agent owner choose on the agent form between "Only me", "People and groups I choose" and "Everyone in my organisation". The choice MUST be stored in `isPrivate`, `invitedUsers` and `groups`. Only the owner MUST be able to change it.

#### Scenario: A team lead shares an agent with the planning desk
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN the owner of the agent "Permit intake helper" on its agent form
- WHEN they choose "People and groups I choose", pick the group "Planning desk" and save
- THEN a member of the planning desk sees the agent in their catalog and can chat with it, and a colleague outside the group does not see it

#### Scenario: A new agent is private
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN a user creating an agent without touching the sharing field
- WHEN they save it
- THEN the agent form shows "Only me" and no colleague sees the agent

### Requirement: Group sharing is enforced wherever an agent is read or run (REQ-AGSHARE-002)

The system MUST grant read and use of a private agent to a member of any group in its `groups`, in the one access predicate every hermiq route uses. A user outside the owner, the invited users and the groups MUST get HTTP 404 for the agent.

#### Scenario: A member of a shared group opens the agent
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN a private agent shared with the group "Planning desk"
- WHEN a member of that group calls `GET /api/agents/{id}`
- THEN the answer is HTTP 200 with the agent
- e2e: `tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts`

#### Scenario: Someone outside the group cannot confirm the agent exists
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN the same agent
- WHEN a user who is not the owner, not invited and not in the group calls `GET /api/agents/{id}`
- THEN the answer is HTTP 404
- e2e: `tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts`

### Requirement: The agent catalog shows owner, sharing and status (REQ-AGSHARE-003)

The system MUST list in the agent catalog only the agents the user may use, with the columns Name, Owner, Who can use it, Status and Model. Paging and the total count MUST count only those agents.

#### Scenario: A case handler looks for an agent to use
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN a case handler with access to twelve agents in an organisation of forty
- WHEN they open the agent catalog
- THEN they see twelve rows, each with its owner, who can use it, and "On" or "Switched off"
- e2e: `tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts`

### Requirement: An organisation admin sees every agent of the organisation (REQ-AGSHARE-004)

The system MUST show an organisation admin every agent of their organisation in the catalog, with the same columns. For a private agent the admin could not otherwise use, the agent page MUST show name, owner, status, sharing and run history, and MUST NOT show its prompt or tools.

#### Scenario: An organisation admin reviews all agents
@e2e tests/e2e/spec-coverage/agents-sharing-and-catalog-columns.spec.ts
- GIVEN an organisation admin whose organisation has forty agents, ten of them private
- WHEN they open the agent catalog
- THEN they see forty rows, and opening a private agent shows its owner and run history but not its prompt

### Requirement: The companion starts on the person's default or a plain assistant (REQ-AGDEFAULT-001)

The system SHALL seed one organisation-shared agent named "Assistant" with no tools and no
skills, and SHALL NOT create it again while an agent with that name exists. The agent list
SHALL put the caller's own default chat agent (REQ-PREF-002) first, then the agents named
"Assistant", then the other agents in store order, and the "Agent builder" last. Ordering
SHALL NOT change which agents a page holds or the total.

#### Scenario: A fresh instance answers a plain question plainly
- **GIVEN** a fresh instance with the seeded "Assistant" and "Agent builder"
- **AND** a person who set no default chat agent
- **WHEN** they open the AI companion in any app
- **THEN** the companion starts on "Assistant", not on "Agent builder"
@e2e exclude covered by PreferredAgentsFirstTest::testThePlainAssistantLeadsAndTheBuilderTrails (phpunit)

#### Scenario: The person's own default wins
- **GIVEN** a person who set "Standaardagent in de chat" to "Hulp bij Woo-besluit"
- **WHEN** the agent list is read for them
- **THEN** "Hulp bij Woo-besluit" is the first agent, before "Assistant"
@e2e exclude covered by PreferredAgentsFirstTest::testThePersonsDefaultAgentComesFirst (phpunit)

#### Scenario: An admin's edit of the assistant survives an upgrade
- **GIVEN** an admin who switched the seeded "Assistant" off
- **WHEN** hermiq is upgraded
- **THEN** the "Assistant" is still switched off and there is still only one

@e2e exclude covered by SeedPlainAssistantTest::testAnExistingAssistantIsLeftAloneAndOthersDoNotCount (phpunit)

## User Stories

- As an agent builder, I want a form to create and configure an agent so that I do not edit JSON by hand.
- As a user, I want to attach a schedule to an agent in one place so that setup is simple.
- As a user, I want a "Run now" button so that I can test an agent before scheduling it.
- As a user, I want to see past runs so that I know the agent is working.

## Acceptance Criteria

- [ ] An agent catalog lists agents scoped by NC group/RBAC with schedule + last-run status.
- [ ] Create/edit agent forms persist via OpenRegister (no bespoke store; Options API + createObjectStore).
- [ ] Agent detail lets the user add/edit a schedule and "Run now".
- [ ] Agent detail shows run history with status/timing and audit/output links.
- [ ] UI uses `@conduction/nextcloud-vue` components and meets WCAG 2.1 AA.

## Notes

- Frontend follows Conduction conventions: Vue 2.7 + Options API, `createObjectStore`, no
  custom Pinia stores; component logic that belongs in the shared lib lives in
  `@conduction/nextcloud-vue`.
- Consumes OpenRegister for all agent/schedule/run data (ADR-001).
- Related: `agent-schedule`, `run-audit-log`, `talk-delivery`; **ADR-001**.
