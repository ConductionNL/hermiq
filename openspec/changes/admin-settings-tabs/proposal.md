# The admin page in tabs

## Why

The fleet change admin-settings-tabs (hydra#797, ADR-004 Settings amended, 29 Nov 2026) makes every admin page one
`CnAdminSettingsShell` with tabs once it has more than one section. Hermiq's admin page drew sixteen sections and the
organisation credentials on one long page, outside the shell.

## What changes

Board HmBeheer is amended first (design-system#1243): the fleet admin head with six tabs, Algemeen, Assistenten,
Runs, Webonderzoek, Koppelingen and Back-ups, as the hydra proposal (row 17) lists them.

- `AdminRoot.vue` is one `CnAdminSettingsShell` with `look="board"`, `tabsVariant="underline"`, `tabInFragment` and
  `lazyTabs`, and six tabs:
  - `general`: the version card, AI provider, AI features and credentials.
  - `assistants`: assistant prompts, conversational intake, validated documents, report grouping and voices.
  - `runs`: scheduled runs in parallel, AI run retention, trace export, code sandbox and computer targets.
  - `research`: web research.
  - `integrations`: the Talk chat bridge and remote agents.
  - `backups`: backups.
- The open tab is the URL fragment (`#runs`), through `tabInFragment`. The dependency is raised to the nextcloud-vue
  release that carries it.
- `AdminSettings::getForm()` provides the `version` initial state that the shell's version card reads.

## Out of scope

The eight in-app `section: "settings"` manifest pages (ADR-079 review, hydra row 17), and the hydra gate (hydra
admin-settings-tabs 1.6).
