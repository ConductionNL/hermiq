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
      - 29 Nov 2026, speed half MEASURED, still red (#2151): sandbox reference stack (nginx, php-fpm 8.3 opcache, MariaDB 10.11, APCu, Redis), `PERF_PAGE_RUNS=7`, floor `/index.php/settings/admin/sharing` (budget.json "Admin settings"). Before #2151 1311 ms, 329 ms over a 982 ms floor; after (General no longer reads the Web research and Backups settings) 1104 ms, 248 ms over 856 ms, first content 636 ms against 614. Left over the 150 ms allowance: the admin bundle's script time (app requests start ~170 ms after the floor's) and the AI-feature table's two reads of the feature list (`ai-features` 89 ms, `ai-features/residency` 107 ms sequentially; one combined read changes a route that `models-bind-a-provider-per-feature.spec.ts` mocks). The pixel pass is not run.
      - 30 Nov 2026, server half of `ai-features/residency` (#2154): the overview no longer re-reads each listed feature by slug (one `findAll` per row) and reads each organisation's policy once (`FeatureProviderResolver::bindingForFeature()`). Unit-tested, not yet re-measured: the settings-floor run and the pixel pass stay open.
      - 30 Nov 2026, speed half GREEN (re-measured after #2154): sandbox reference stack (nginx, php-fpm 8.3 opcache, MariaDB, APCu, Redis), Nextcloud 34.0.6, OpenRegister main 12774b4c, hermiq development 72e5959, recommendations/weather_status/related_resources off (deployment decision 27 Nov). `PERF_PAGE_RUNS=7`, the perf spec's own floor `/index.php/settings/admin/sharing`, three rounds: Admin settings 856 / 826 / 845 ms against floors 806 / 844 / 882 (+50 / -18 / -37, allowance 150); first content 464 / 428 / 440 ms against limits 582 / 610 / 610. The spec passes 3 of 3.
