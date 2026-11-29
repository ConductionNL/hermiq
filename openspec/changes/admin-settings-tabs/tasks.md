# Tasks: admin-settings-tabs

## 1. The tab list

- [x] 1.1 `AdminRoot.vue`: one `CnAdminSettingsShell` with `tabs` (general, assistants, runs, research,
      integrations, backups: the board HmBeheer strip, amended in design-system#1243), `look="board"`,
      `tabsVariant="underline"`, `tabInFragment` and `lazyTabs`; every section in its tab's slot.
- [x] 1.2 `AdminSettings::getForm()` provides the `version` initial state the shell's version card reads.
- [x] 1.3 vitest on the tab list and the section split; PHPUnit on the initial state.

## 2. Live

- [x] 2.1 Playwright on `#runs` (`tests/e2e/spec-coverage/admin-settings-tabs.spec.ts`, written) and axe on the six tabs.
      - Live 29 Nov 2026 on a sandbox instance (Nextcloud 34, MariaDB, php -S; OpenRegister main, hermiq development with #2146): `admin-settings-tabs.spec.ts` 3 passed of 3 (opens on General with the version card first, `#runs` opens Runs, a tab goes into the address and survives a reload). axe-core 4.10.2 (WCAG 2.0/2.1 A and AA) over `#hermiq-settings` on each of the six tabs (general, assistants, runs, research, integrations, backups): 0 violations on every tab. The tab strip draws as the underline look (tab background transparent, the selected tab underlined), so the library stylesheet #2146 links is applied.
- [ ] 2.2 The pixel pass against HmBeheer and the settings-floor speed check (sandbox reference stack).
