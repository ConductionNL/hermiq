# personal-preferences Specification

## Purpose

Each person keeps their own preferences for how agents work for them (answer language, default agent, asking before an agent sends something, a notification when a run is done), stored per Nextcloud user and set in hermiq's own settings dialog, never on a personal settings page.

## Requirements

### Requirement: A person's agent preferences are kept per person and set in hermiq's settings dialog (REQ-PREF-001)

hermiq SHALL store each agent preference per Nextcloud user through the preferences endpoint
(`GET`/`PUT /api/preferences/{key}`, `PreferencesController`), so one person's choice never changes
another person's. The preferences SHALL be set in a section of hermiq's user settings dialog (the
`NcAppSettingsDialog` that `CnAppRoot` hosts), opened from the app navigation. hermiq SHALL NOT
register a personal settings page under `/settings/user/hermiq` and SHALL NOT add an in-app route
for these preferences.

Rows: `op-preferences`. Board: `hermiq/HmMySettings`.

#### Scenario: A preference is stored for the person who sets it
- **GIVEN** Pieter and Anouk both use hermiq
- **WHEN** Pieter sets "Taal van antwoorden" to "Nederlands, B1" in the settings dialog
- **THEN** reading the preference as Pieter returns "Nederlands, B1"
- **AND** reading the same preference as Anouk returns her own value, or none
- @e2e exclude needs two signed-in people; covered by PersonalPreferencesTest::testAValueIsReadForThePerson (pieter reads his nl-B1, anouk her own empty value) and ::testTheStoredKeyMatchesTheEndpoint (phpunit)


#### Scenario: The preferences open in the settings dialog
- **GIVEN** a signed-in user in hermiq
- **WHEN** they open the settings from the app navigation
- **THEN** the settings dialog shows the "Voorkeuren" section
- **AND** no personal settings page for hermiq exists in Nextcloud's personal settings

### Requirement: The Voorkeuren section offers the drawn preferences (REQ-PREF-002)

The "Voorkeuren" section SHALL offer the four preferences drawn on `hermiq/HmMySettings`:
the language agents answer in ("Taal van antwoorden"), the agent the chat starts with
("Standaardagent in de chat"), asking before an agent mails or sends something on the person's
behalf ("Vragen voordat een agent namens mij mailt of iets verstuurt"), and a notification when a
run is done ("Melding als een run klaar is"). Each change SHALL be saved at once and shown again
when the dialog reopens. The ask-before-sending preference SHALL only add an approval step for runs
started by that person; it SHALL NOT remove an approval that an agent, a tool or an administrator
requires.

Rows: `op-preferences`. Board: `hermiq/HmMySettings`.

#### Scenario: A chosen default agent opens the chat
- **GIVEN** a person who set "Standaardagent in de chat" to "Hulp bij Woo-besluit"
- **WHEN** they start a new chat
- **THEN** the chat starts with the agent "Hulp bij Woo-besluit"

#### Scenario: Asking before sending adds an approval
- **GIVEN** a person who switched on "Vragen voordat een agent namens mij mailt of iets verstuurt"
- **AND** an agent with a mail tool that needs no approval
- **WHEN** that person starts a run in which the agent sends a mail
- **THEN** the run asks the person for approval before the mail is sent

@e2e exclude needs an agent that really runs against a model and calls a mail tool; covered by FacadeToolInvokerAskBeforeSendTest::testSwitchedOnAMailAsksFirst and ::testTheLoopReadsThePersonsPreference.

#### Scenario: Switching the preference off keeps required approvals
- **GIVEN** a tool that an administrator set to always need approval
- **AND** a person who switched "Vragen voordat een agent namens mij mailt of iets verstuurt" off
- **WHEN** that person starts a run that calls the tool
- **THEN** the run still asks for approval

@e2e exclude needs an administrator-configured approval policy on a tool; covered by FacadeToolInvokerAskBeforeSendTest::testSwitchedOffKeepsRequiredApprovals (phpunit: with the preference off a mail tool that needs no approval sends, and one an administrator set to confirm still answers approval_required)

#### Scenario: A notification when a run is done
- **GIVEN** a person who switched on "Melding als een run klaar is"
- **WHEN** a run they started finishes
- **THEN** they receive a Nextcloud notification naming the agent and the result

@e2e exclude needs a run that really finishes against a model; covered by RunDoneNotifierTest::testTheOwnerWhoAskedIsToldTheAgentAndTheResult and ::testNobodyWhoLeftItOffIsNotified.

### Requirement: The page carries the person's stored preferences (REQ-PREF-003)

For a signed-in person, hermiq's page SHALL carry every preference that person stored for hermiq as the initial state `user_preferences`, shaped `{values: {<stored key>: <value>}}`, each key as `GET /api/preferences/{key}` stores it without `pref_`, with `values` always a JSON object. A key never set MUST be absent. Signed out, nothing MUST be carried, so the shell asks the preferences endpoint as before.

@e2e exclude initial-state payload with no visible surface of its own; DashboardControllerTest::testThePageCarriesEveryStoredPreference asserts the carried values, the empty object and the signed-out case.

#### Scenario: Stored preferences travel with the page
- **GIVEN** a signed-in person with a stored saved-view menu and list columns
- **WHEN** the hermiq page renders
- **THEN** `user_preferences.values` holds both under their stored keys
- **AND** nextcloud-vue answers those reads without `GET /api/preferences/{key}`

@e2e exclude initial state, not a browser interaction; the page side is covered by DashboardControllerTest::testThePageCarriesEveryStoredPreference (phpunit), which asserts `user_preferences.values` holds both stored keys. The library answering those reads without a request is nextcloud-vue's test, not this repo's.
