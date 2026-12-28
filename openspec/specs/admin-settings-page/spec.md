# admin-settings-page Specification

## Purpose
Hermiq's admin settings page (/settings/admin/hermiq): one tabbed CnAdminSettingsShell in the board look, as board HmAdmin draws it. Created by archiving change admin-settings-tabs.

## Requirements
### Requirement: The admin page is drawn in tabs (REQ-AST-001) [MVP]
The admin settings page MUST be one `CnAdminSettingsShell` in the board look with the tab strip board HmAdmin
draws: General, Assistants, Runs, Web research, Integrations and Backups, drawn as underline tabs, with only the
open tab's panel mounted. The open tab MUST be the URL fragment (`#<id>`), so a link opens it, a reload keeps it and
a change of the fragment opens the tab it names.

#### Scenario: The page opens on General
@e2e admin-settings-page::the-page-opens-on-general

- GIVEN a Nextcloud admin opens Administration → Hermiq without naming a tab
- THEN the General tab MUST be open
- AND the version card MUST be its first card, followed by AI providers, AI features and the key vault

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

### Requirement: General draws the key vault (REQ-AST-002)
The General tab MUST draw board HmAdmin's Key vault card: one row per broker credential of the active organisation,
as OpenRegister's credential API lists it, with its name, its provider, what it applies to (the instance when an
instance provider names it, else the organisation), what in Hermiq uses it (the instance's provider and the number
of agents that pin it), when it last changed, and a Rotate action. Rotate MUST send the new secret only to
OpenRegister's credential API, which checks that the admin may manage the credential; the secret MUST NOT be stored
or logged by Hermiq. Hermiq's own read for the card MUST be admin-only and answer credential uuids and counts only.
Add key MUST open the organisation credential manager. Personal credentials MUST NOT be listed on the admin page.

#### Scenario: The vault lists the organisation's keys with their use

- GIVEN the active organisation has a broker credential that the instance's OpenAI provider names and two agents pin
- WHEN a Nextcloud admin opens the General tab
- THEN the Key vault card MUST show that credential with "Instance" under Applies to
- AND "the instance's provider, 2 agents" under Used by
- @e2e exclude covered in part by key-vault-settings.spec.js::draws the board's table and key-vault-settings.spec.js::says what uses a key (vitest; the mounted card is read from its rendered rows, with fourteen agents rather than two, and without opening the General tab around it)

#### Scenario: Rotate replaces the secret in OpenRegister's vault
@e2e exclude Needs a broker credential the admin manages; covered by vitest key-vault-settings.spec.js

- GIVEN the Key vault card lists a credential
- WHEN the admin rotates it with a new secret
- THEN the new secret MUST go to OpenRegister's credential API for that credential and nowhere else
- AND the card MUST read its rows again
