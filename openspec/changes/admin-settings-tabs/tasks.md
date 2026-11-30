# Tasks: admin-settings-tabs

## 1. The tab list

- [x] 1.1 `AdminRoot.vue`: one `CnAdminSettingsShell` with `tabs` (general, assistants, runs, research,
      integrations, backups: the board HmAdmin strip, amended in design-system#1243), `look="board"`,
      `tabsVariant="underline"`, `tabInFragment` and `lazyTabs`; every section in its tab's slot.
- [x] 1.2 `AdminSettings::getForm()` provides the `version` initial state the shell's version card reads.
- [x] 1.3 vitest on the tab list and the section split; PHPUnit on the initial state.
- [x] 1.4 General draws HmAdmin's Cache card (design-system main `screens-src/zuiddrecht/HmAdmin.dc.html`, the six-tab
      board of design-system#1243): `PromptCacheSettings.vue` shows the instance's prompt-cache switch and the retention
      at the provider (5 minutes or 1 hour, `anthropicConfig.promptCaching` / `promptCacheTtl`, already honoured by
      `AnthropicCacheBreakpoints`), read from the settings AdminRoot already loads (no extra General request) and saved
      with the llm merge-PATCH, only those two fields. The board's answer-cache switch is an agent setting in Hermiq
      (models-prompt-and-answer-cache), so the card says where it lives. vitest `prompt-cache-settings.spec.js`,
      `admin-root.spec.js`.
- [x] 1.5 General draws HmAdmin's AI providers card: one row per provider Hermiq has a connection for (the stored
      `openaiConfig`, `anthropicConfig`, `openaiCompatibleConfig`, `fireworksConfig`, `ollamaConfig` blocks, plus Nextcloud AI,
      which needs nothing in Hermiq), the default first, each with its models, its key or address and its API mode on one
      line, Edit per row and the status Default or Connected; Add provider opens the dialog empty. Read from the settings
      AdminRoot already loads (no extra General request); a save reads them again. Editing a connected provider that is not
      the default saves only its block, and "Use as the default provider" makes it the default; Add provider keeps the
      earlier "Use another provider" behaviour (the saved one becomes the default). The board's residency per row stays in
      the provider dialog (one more request per row is outside the settings floor). vitest `admin-provider-rows.spec.js`,
      `admin-root.spec.js`, `llm-provider-modal.spec.js`; e2e `provider-connections.spec.ts` opens the dialog with Add provider.
- [x] 1.6 The instance model defaults (FINISH-ORDER DECISIONS 2026-11-30T10:50Z, option (a)): `hermiq.llm.modelDefaults`
      (`fallbackChain` at most 4 pairs, `attemptsBeforeSwitch` 1-3, `ensembleAllowed`, `referenceModels` at most 3,
      `mergeModel`), each pair naming a connected provider, validated on save (`InstanceModelDefaults`). The instance chain
      is used only where the effective policy names none (REQ-MFAIL-006); the first provider is retried up to
      `attemptsBeforeSwitch` times for a server error, timeout or connection error (REQ-MFAIL-007); the instance switch
      turns ensembles off (REQ-MENS-005); an enabled ensemble without its own picks uses the instance's reference models
      (REQ-MENS-006). PHPUnit `InstanceModelDefaultsTest`, `ProviderFallbackLoopTest`, `EffectiveModelPolicyTest`,
      `ReferenceAnswerRoundTest`, `ReferenceModelSettingsTest`, `ResponseGenerationEnsembleTest`, `LlmSettingsControllerTest`.
- [x] 1.7 The instance merging model (REQ-MENS-007): an ensemble turn merges on `modelDefaults.mergeModel` when it passes
      the agent's policy, residency and redaction checks, else on the agent's own model with the reason on the steps.
      PHPUnit `ResponseGenerationEnsembleTest`, `ReferenceAnswerRoundTest`.
- [x] 1.8 General draws HmAdmin's "Fallback and several models" card (`ModelDefaultsSettings.vue`): the fallback rows
      (provider and model from the connected providers, at most 4), attempts before switching, the several-models switch,
      the reference models and the merging model; read from the settings AdminRoot already loads, saved with the llm
      merge-PATCH, only `modelDefaults`. vitest `model-defaults-settings.spec.js`, `admin-root.spec.js`.
- [x] 1.9 General draws HmAdmin's Key vault card (`KeyVaultSettings.vue`, REQ-AST-002): the active organisation's
      broker credentials from OpenRegister's credential API (metadata only) as the board's table, Key, Provider, Applies
      to, Used by, Last rotated and Rotate; Rotate sends the new secret to OpenRegister (`PUT /api/credentials/{id}`)
      in `KeyRotateModal`; Add key opens `CnCredentials` for the organisation in `KeyVaultManageModal`, which replaces
      the CnCredentials list that sat on the page. Used by comes from Hermiq's admin read
      `GET /api/settings/key-vault/usage` (`KeyVaultUsage`: per credential uuid, the instance providers naming it and
      the agents pinning it). The board's Langfuse row is the trace export's key, which lives in its own settings, not
      the broker. PHPUnit `KeyVaultUsageTest`, `KeyVaultSettingsControllerTest`; vitest `key-vault-settings.spec.js`,
      `admin-root.spec.js`.

## 2. Live

- [x] 2.1 Playwright on `#runs` (`tests/e2e/spec-coverage/admin-settings-tabs.spec.ts`, written) and axe on the six tabs.
      - Live 29 Nov 2026 on a sandbox instance (Nextcloud 34, MariaDB, php -S; OpenRegister main, hermiq development with #2146): `admin-settings-tabs.spec.ts` 3 passed of 3 (opens on General with the version card first, `#runs` opens Runs, a tab goes into the address and survives a reload). axe-core 4.10.2 (WCAG 2.0/2.1 A and AA) over `#hermiq-settings` on each of the six tabs (general, assistants, runs, research, integrations, backups): 0 violations on every tab. The tab strip draws as the underline look (tab background transparent, the selected tab underlined), so the library stylesheet #2146 links is applied.
- [ ] 2.2 The pixel pass against HmAdmin and the settings-floor speed check (sandbox reference stack).
      - 29 Nov 2026, speed half MEASURED, still red (#2151): sandbox reference stack (nginx, php-fpm 8.3 opcache, MariaDB 10.11, APCu, Redis), `PERF_PAGE_RUNS=7`, floor `/index.php/settings/admin/sharing` (budget.json "Admin settings"). Before #2151 1311 ms, 329 ms over a 982 ms floor; after (General no longer reads the Web research and Backups settings) 1104 ms, 248 ms over 856 ms, first content 636 ms against 614. Left over the 150 ms allowance: the admin bundle's script time (app requests start ~170 ms after the floor's) and the AI-feature table's two reads of the feature list (`ai-features` 89 ms, `ai-features/residency` 107 ms sequentially; one combined read changes a route that `models-bind-a-provider-per-feature.spec.ts` mocks). The pixel pass is not run.
      - 30 Nov 2026, pixel pass RUN, still red (sandbox Nextcloud 34, PostgreSQL 16, php -S; OpenRegister main, hermiq development 217891e6; 1920x1080, all six tabs against `hermiq/HmAdmin` as rendered on identity.conduction.nl/screens): the tab strip (underline, six tabs) and the Integrations, Runs, Web research and Backups cards render cleanly. FIXED here: on General the AI features register drew its own second "AI features" heading and intro inside the section that already shows both, and its 960 px centred box spilled its table out of a half-width card; it now draws no heading of its own and its section spans the full row (vitest `ai-feature-register-rows.spec.js`). STILL RED against the board, beyond this change: the board's General draws the provider rows with Add provider, a Key vault table, Fallback and multiple models, Cache, a Talk bridge table, Web search, CLI runner and Tracing cards, while the app shows one AI provider card that defers to Nextcloud's AI settings. Those cards are the screens of models-provider-connections, models-prompt-and-answer-cache, llm-cli-runner-exapp and the Talk bridge changes; the rendered board shows no tab strip, so its amended six-tab version (design-system#1243) still has to reach the published board before a tab-by-tab pass can pass.
      - 30 Nov 2026, server half of `ai-features/residency` (#2154): the overview no longer re-reads each listed feature by slug (one `findAll` per row) and reads each organisation's policy once (`FeatureProviderResolver::bindingForFeature()`). Unit-tested, not yet re-measured: the settings-floor run and the pixel pass stay open.
      - 30 Nov 2026, speed half GREEN (re-measured after #2154): sandbox reference stack (nginx, php-fpm 8.3 opcache, MariaDB, APCu, Redis), Nextcloud 34.0.6, OpenRegister main 12774b4c, hermiq development 72e5959, recommendations/weather_status/related_resources off (deployment decision 27 Nov). `PERF_PAGE_RUNS=7`, the perf spec's own floor `/index.php/settings/admin/sharing`, three rounds: Admin settings 856 / 826 / 845 ms against floors 806 / 844 / 882 (+50 / -18 / -37, allowance 150); first content 464 / 428 / 440 ms against limits 582 / 610 / 610. The spec passes 3 of 3.
      - 30 Nov 2026, pixel pass RUN, not flag-free: design-system compdiff (main 561bccf, board HmAdmin fresh, `--lang en`, admin in en_GB) on the same stack, before and after this PR. 4 of 9 board components paired, 17 flags before, 16 after. Fixed here: (1) Hermiq's strings were Dutch for an English user on a Dutch browser (compdiff browses nl-NL): `Util::addInitScript` ran in `register()`, before any user is known, so Nextcloud added `l10n/nl.js` with it and the tab strip read Algemeen, Assistenten...; the bundles are now added in `boot()` and the page loads `en.js` (unit `InitScriptsAtBootTest`, probe live: tabs General ... Backups). (2) The header's Documentation button the board draws (`docUrl`, pageHeader buttons 0 -> 1). Left, not this app's code: the version card renders after the open tab's sections (live y 2582, board y 252) because `CnAdminSettingsShell` draws the tab panels before the card (nextcloud-vue 2.262.0 and 2.268.1 alike; a library change); the AI features card beside AI provider instead of across the row (#2156 open); the provider list and the key vault the board draws on General (models-provider-connections); font, text colour and the 53 px narrower content are the theme and Nextcloud's navigation width on a sandbox without thematiq (environment).
      - 30 Nov 2026, version card first (help-hermiq-1): not a library change after all. `CnAdminSettingsShell` draws a `tab-<first>` slot inside the strip's panel, above the version card, and draws its default slot below the card on the first tab (the DqSettingsGeneral pattern, `openPanelIsEmpty`). `AdminRoot.vue` put General in `tab-general`; General's sections now sit in the default slot, so the card heads General as HmAdmin draws (vitest `admin-root.spec.js`: the shell mock draws the default slot for the first tab, and General has no `tab-general` slot; full vitest 1920 green). Left for 2.2: the AI features card layout (#2156) and the provider list and key vault (models-provider-connections).
