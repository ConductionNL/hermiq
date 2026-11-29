## ADDED Requirements

### Requirement: The admin page is drawn in tabs (REQ-AST-001) [MVP]
The admin settings page MUST be one `CnAdminSettingsShell` in the board look with the tab strip board HmBeheer
draws: General, Assistants, Runs, Web research, Integrations and Backups, drawn as underline tabs, with only the
open tab's panel mounted. The open tab MUST be the URL fragment (`#<id>`), so a link opens it, a reload keeps it and
a change of the fragment opens the tab it names.

#### Scenario: The page opens on General
@e2e admin-settings-page::the-page-opens-on-general

- GIVEN a Nextcloud admin opens Administration → Hermiq without naming a tab
- THEN the General tab MUST be open
- AND the version card MUST be its first card, followed by AI provider, AI features and the organisation credentials

#### Scenario: A link opens the Runs tab
@e2e admin-settings-page::a-link-opens-the-runs-tab

- GIVEN a Nextcloud admin opens the admin page with `#runs` in the address
- THEN the Runs tab MUST be open and show scheduled runs in parallel, AI run retention, trace export, code sandbox
  and computer targets
- AND the sections of the other tabs MUST NOT be mounted

#### Scenario: Each section has one tab
@e2e admin-settings-page::each-section-has-one-tab

- GIVEN the admin page
- THEN assistant prompts, conversational intake, validated documents, report grouping and voices MUST be on
  Assistants, web research on Web research, the Talk chat bridge and remote agents on Integrations and backups on
  Backups
