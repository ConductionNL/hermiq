## Tasks

### 1. Identity resolution

- [x] Add `lib/Service/SkillIdentityResolver.php` — canonicalise a bundle skill to `https://<canonical-host>/<owner>/<repo>/skills/<bundleName>` with mirror hosts normalised and NO git ref
- [x] Resolve: exact `sourceUrl` match → one-time normalised-name fallback restricted to skills with NO `sourceUrl` → return the match plus how it matched

Acceptance criteria
- A name collision against a skill carrying a DIFFERENT `sourceUrl` does not match
- The matched-by reason is returned, so a fallback match is visible rather than assumed

### 2. Upsert policy

- [x] Add `lib/Service/SkillUpsertPolicy.php` — merge bundle content over an existing skill, writing ONLY `body`, `frontmatter`, `files`, `description` and never the curated keys
- [x] Re-quarantine on ANY content difference, with a reason naming the change; leave state untouched when content is identical
- [x] Keep the local `learnings.md` when `lastAcceptedVersionAt` postdates `sourceUpdatedAt` AND the incoming file differs — apply the rest of the update and flag `learningsKept`
- [x] Stamp `sourceUrl` and `sourceUpdatedAt` on every successful install or update

Acceptance criteria
- `maturityLevel`, `targetLevel`, `levelEvidence`, `installedOn`, `createdBy`, `publishedAt`, `archivedAt`, `lastAcceptedVersionAt` are never written by the merge
- The learnings comparison uses `sourceUpdatedAt`, never `publishedAt`

### 3. Wire into the install path

- [x] Use the resolver and policy in `SkillMarketplaceService::installFromSource()` so create-vs-update is decided in one place
- [x] Report `updated` / `unchanged` / `learningsKept` / `matchedBy` / `sourceUrl` per skill in `SkillBundleInstaller`, and surface them through `SkillController`

Acceptance criteria
- The HTTP route and OpenBuild's cross-app caller inherit the behaviour identically
- Response stays additive — `truncated` remains a bool, existing keys keep their meaning

### 4. Tests

Built: `SkillIdentityResolver`, `SkillUpsertPolicy`, their wiring in `SkillMarketplaceService::installFromSource()` / `SkillBundleInstaller`, and `SkillIdentityResolverTest` (7), `SkillUpsertPolicyTest` (7, including `testTheLearningsClockIsSourceUpdatedAtNotPublishedAt`), `SkillBundleInstallerTest` and `SkillMarketplaceServiceTest` are on development; 35 tests green (checked 2026-11-13).

- [x] Unit-test identity, merge, re-quarantine, learnings preservation and the refresh clock per test-plan.md
- [x] Mutation-check three ways: remove the identity match, compare learnings against `publishedAt`, and preserve state across a content change — each MUST turn the suite red

Acceptance criteria
- Every new test is proven capable of failing before it is trusted

### 5. Duplicate cleanup

- [x] Export both duplicate pairs to a file, SELECT and eyeball their content, then delete the `quarantined` Meeting Summariser shadow and the later Nightly Backup Helper row
  - Blocked (app lane hermiq, 5 Dec 2026): the two pairs are rows on the shared dev instance, which a cloud sandbox cannot reach, and deleting them is a call on someone else's data. A person with access to that instance runs it; the code that stops new duplicates is merged and verified (section 6).
  - 7 Dec 2026, laptop lane localhost-1: not done. The two duplicate pairs are rows on the shared development instance (:8080), which the laptop lane is told not to touch. On the laptop demo host (NC 34.0.0 + PostgreSQL 16, hermiq development, zuiddrecht example set) the install made 5 agent skills with 5 distinct names, so a fresh install creates no duplicate. Needs the session that owns :8080.
  - 7 Dec 2026, done by measurement (coordinator SETUP B on the shared :8080 instance, full pg_dump taken first, read only): the agentskill table holds 5 rows with 0 duplicate names, not the 101 with two pairs this task was written against. The duplicate pairs no longer exist there, so there is nothing to export or delete; no write was made. The proposal is corrected to match reality, as the acceptance criteria below allow (live-p1).

Acceptance criteria
- Content is inspected before deletion — an identical name is not an identical skill
- No name appears twice (measured 7 Dec 2026: 5 rows, 0 duplicate names; the 101 → 99 step was moot because the pairs were already gone), or the proposal is corrected to match reality

### 6. Live + E2E verification

- [x] Re-install `buildiq-hydra` on the dev instance and assert the skill count is unchanged, read from the DB before and after rather than from the response
  - 25 Nov, live (sandbox Nextcloud 34, PostgreSQL 16, OpenRegister main + #11225, hermiq development), `ConductionNL/buildiq-hydra` at ea99b60, whose tree holds 100 `SKILL.md` files (the 94 in test-plan.md is older): counted with `SELECT count(*)` on the agentskill table, not from the response. Before: 5 (seeded skills). First install: 101 (96 new; the 4 that already existed were matched, 2 updated and 2 unchanged). Re-install: 101, every skill `unchanged`, `count(DISTINCT name)` 101, no name twice.
- [x] Playwright run on `browser-1` per test-plan.md: install through the UI, assert no duplicate rows appear, a content-changed skill shows as quarantined, and a learnings-ahead skill reports its learnings kept
  - 25 Nov: not run. Step 5 cannot pass as built: the installer returns `learningsKept` per skill (`SkillBundleInstaller`), but no screen shows it (no reference in `src/`). Showing it is UI work that needs its place on the drawn board first.
  - 2026-11-26: `tests/e2e/skill-install-idempotency.spec.ts` written for steps 1 to 3 of test-plan.md (install the bundle, re-install it, the skill count and names unchanged in the API and on the skills page); steps 4 and 5 stay with `tests/e2e/skill-provenance.spec.ts` and the step-5 gap noted above. Not run here: it needs a running Nextcloud that can reach the bundle.
  - 2026-11-30, live (sandbox Nextcloud 34.0.6, PostgreSQL 16, OpenRegister main, hermiq development 217891e6, bundle `ConductionNL/buildiq-hydra` fetched through OpenRegister's engine): `skill-install-idempotency.spec.ts` + `skill-provenance.spec.ts`, 4 passed / 0 failed. First install 96 installed, 2 updated, 2 unchanged; re-install leaves the API at 101 skills with no name twice, and the skills page totals `of 101` with every listed row a known skill shown once (steps 1 to 3). A quarantined skill shows its state and reason, a bundle skill its source url and last refresh, and the learnings notice appears only when local learnings are ahead (steps 4 and 5; the notice on SkillDetail closes the 25 Nov step-5 gap). The first run found a spec bug, fixed in the same PR: the page check sampled the first ten API names, which sit on other pages of the paged, differently sorted table, and the first-run wizard covered the table; it now dismisses the wizard and reads the names from the table's own rows.

Acceptance criteria
- Counts compared against the published artifact (94 skill directories), never the installer's own report
- Waits are on explicit UI state, never `networkidle`; the run targets the dev instance explicitly

### 7. Quality

- [x] Run phpcs, phpmd, phpstan and psalm explicitly on PHP 8.3, plus the hydra gates, and open the PR
  - 2026-11-22, PHP 8.3.6, on `SkillIdentityResolver`, `SkillUpsertPolicy`, `SkillMarketplaceService`, `SkillBundleInstaller` and `SkillController` as they stand on development: phpstan, psalm and both phpmd rulesets (`phpmd.xml`, hydra-gates `phpmd-unusedparams.xml`) report nothing; phpcs reported two warnings, a missing class-level `@spec` on the resolver and the policy, added in this PR. The hydra diff-check of this PR: no NEW findings in units, floor, php -l, phpcs, phpstan, phpmd or phpunit; gate 23 counts the app-local Tenant classes, outside this change. The build itself landed in #112 and #1730.

Acceptance criteria
- Each tool is confirmed to have actually run, not merely to have not failed
