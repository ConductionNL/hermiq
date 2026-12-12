## MODIFIED Requirements

### Requirement: Hermiq declares its outside connections in one static file (REQ-HERMIQ-CONN-001)

Hermiq SHALL declare its outside connections in `lib/Settings/connections.json`
following hydra connection-registry design D2 and D12. The file MUST validate
against integriq's `connections.schema.json`, its `app` MUST equal the id in
`appinfo/info.xml`, and every key MUST be unique. A `settingsUrl` SHALL point
only at a tab of the admin page (`/settings/admin/hermiq#<tab id>`, admin-settings-tabs), and that tab SHALL
hold the section the row is about. A family of
per-record targets, such as webhook targets, SHALL be declared as one row. A
connection to Nextcloud on the same instance SHALL NOT be declared.

#### Scenario: the declaration lists the six connections
@e2e app-connections::the-declaration-lists-the-six-connections

- **GIVEN** hermiq and integriq are installed and integriq has synced
- **WHEN** an admin opens the Integrations page
- **THEN** the page SHALL list the six declared connections in declared order
- **AND** every row SHALL have `app` equal to `hermiq`

#### Scenario: a settings link lands on a section that exists
@e2e app-connections::a-settings-link-lands-on-a-section-that-exists

- **GIVEN** the AI provider, web search and GitHub marketplace rows carry a `settingsUrl`
- **WHEN** the admin follows one
- **THEN** the hermiq admin settings page SHALL open on the tab the link names
- **AND** that tab SHALL show the linked section: AI provider and credentials on General, web research on Web
  research, trace export on Runs

#### Scenario: an unset AI provider does not read Simulated
@e2e exclude The claim is a property of the declaration and the save report. tests/Unit/Settings/ConnectionsDeclarationTest.php (testNoRowCanReadSimulated) asserts no row carries an adapter block, and tests/Unit/Controller/Settings/LlmSettingsConnectionReportTest.php (testASaveWithoutAProviderReportsUnconfigured) asserts the unconfigured report.

- **GIVEN** no chat provider is chosen
- **WHEN** the admin saves the AI provider settings
- **THEN** hermiq SHALL report `llm` as `unconfigured`
- **AND** the declaration SHALL NOT mark any row as simulated
