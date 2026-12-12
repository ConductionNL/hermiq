## 1. Marking

- [x] 1.1 Repoint the `@spec` tags in `lib/Service/NcNative/AgentArtefactMarker.php` and the four
      write services from the archived `nc-native-write-tools` path to REQ-AILBL-001 in
      `openspec/specs/nc-native-tools/spec.md` (gate 46 resolves them after archive).
      Verify: existing `CalendarWriteServiceTest`, `ContactWriteServiceTest`, `NotesWriteServiceTest`
      and `TaskWriteServiceTest` pass unchanged.

## 2. Reviewed mark

- [x] 2.1 Add `AgentArtefactMarker::markReviewed(int $fileId)` and a reviewed system tag constant;
      route `POST /api/ai-label/files/{fileId}/reviewed` in `appinfo/routes.php` on a new
      `AiLabelController` with `#[NoAdminRequired]` and a per-file read check for the caller before
      tagging. Verify: unit tests for an allowed file, a file the caller cannot read (404) and a file
      without the agent-authored tag (409).

## 3. Oversight section

- [x] 3.1 Add `lib/Service/AiLabelStatsService.php` returning counts of agent-authored notes and
      files, contacts and calendar items, and the reviewed share (design D3), and
      `GET /api/ai-label/stats` on `AiLabelController`. Verify: unit tests for each count.
- [x] 3.2 Add the "AI label" section to the AI oversight page as drawn on HmOversight, as a widget in
      `src/widgets/AiLabelSection.vue` placed through `src/manifest.json` on the `AiOversight` page,
      with the link that opens Files filtered on the agent-authored tag. The section names the label
      `t('hermiq', 'Made with AI')` with the Dutch translation "Gemaakt met AI" in `l10n/nl.json`
      and `l10n/nl.js`, never the stored `Agent authored` (REQ-AILBL-004). Verify: `npm run lint`
      exits 0 and a Vitest test asserts the section renders the translated label, not the tag name.

## 4. Verification

- [x] 4.1 `@spec` tags on every new method (gate 16), an e2e test or a reason-bearing `@e2e exclude`
      per scenario (gate 19).
      - 2026-11-21: `tests/e2e/spec-coverage/agent-authored-marking.spec.ts` written for the two scenarios without an exclude (the Dutch oversight section and its Files link, and who wrote a chat answer); not run here, it needs a running Nextcloud.
      - 2026-11-24: written, runs in nightly (UNBLOCK rule 3); not verified against a live instance here.
