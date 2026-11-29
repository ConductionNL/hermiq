# Tasks: admin-settings-tabs

## 1. The tab list

- [x] 1.1 `AdminRoot.vue`: one `CnAdminSettingsShell` with `tabs` (general, assistants, runs, research,
      integrations, backups: the board HmBeheer strip, amended in design-system#1243), `look="board"`,
      `tabsVariant="underline"`, `tabInFragment` and `lazyTabs`; every section in its tab's slot.
- [x] 1.2 `AdminSettings::getForm()` provides the `version` initial state the shell's version card reads.
- [x] 1.3 vitest on the tab list and the section split; PHPUnit on the initial state.

## 2. Live

- [ ] 2.1 Playwright on `#runs` (`tests/e2e/spec-coverage/admin-settings-tabs.spec.ts`, written) and axe on the six tabs.
- [ ] 2.2 The pixel pass against HmBeheer and the settings-floor speed check (sandbox reference stack).
