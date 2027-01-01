# Skills Marketplace Specification

**Status**: active (Hermiq surface live-verified; content-scan + a live hub are OpenRegister/OpenConnector seams; GitHub publish live alongside hub publish; republish carve-out + learning-candidates export strip shipped via `skill-self-improvement`)

**Feature tier**: V2

**OpenSpec changes:** `skills-marketplace` — DONE: `Skill` schema gains `quarantined` state + `source`/`quarantineReason`/`lastActivityAt`/`staleSince`/`archivedAt`; `SkillMarketplaceService` (installFromSource → quarantine; approveQuarantined review gate → active; age-based `curate()` active→stale→archived that NEVER hard-deletes; publishToHub via SkillSerializer + OpenConnector CallService, structured error when unavailable); `SkillCuratorTask` (daily TimedJob); `SkillMarketplaceController` + routes; Skills UI gains a quarantine badge + Approve + Publish + "Install from hub (quarantine)". The content **security scan** (OR has no scanner — SecurityService is auth rate-limiting) is a documented seam realised as the review gate; a live external **hub** needs an OpenConnector connector; usage-based staleness needs OR run-loop last-used stamping.
`hermiq-github-store` — DONE: adds GitHub publish for skills (generalise `GitHubTemplatePushService` to push a Skill's agentskills.io package to a `topic:hermiq-skill` repo, stamping `githubOwner`/`githubRepo`/`publishedAt`); the OpenConnector `publishToHub` path stays secondary.
`skill-self-improvement` — DONE (archived 2026-07-27; delta): the GitHub publish requirement gains (a) a REPUBLISH carve-out — an update-mode push allowed ONLY to the skill's own provenance-stamped `githubOwner`/`githubRepo`, same publish action authorization, never automatic; and (b) an export-policy refinement — publish AND republish (both routes) ship `files['learnings.md']` but STRIP `files['learning-candidates.md']` (unvetted observations never leave the instance). See `openspec/changes/archive/2026-07-27-skill-self-improvement/specs/skills-marketplace/spec.md`.
`skill-source-identity-schema` — IN PROGRESS: `Skill` gains `sourceUrl` (canonical origin, no git ref) and `sourceUpdatedAt` (last refresh FROM source, deliberately distinct from `publishedAt`, which is empty on an instance that only installs).
`skill-install-idempotency` — IN PROGRESS: installing a skill already present UPDATES it instead of duplicating it (match on `sourceUrl`, one-time name fallback, mirror hosts normalised); content is replaced but curation (`maturityLevel`/`targetLevel`/`levelEvidence`/`installedOn`) is not; any content change RE-QUARANTINES; local `learnings.md` is never overwritten when local learnings postdate the last sync.

## Purpose

Extends the skills catalog (V1) to let organisations share skills across their own tenants and
publish to/consume from external hubs (ClawHub, skills.sh) in the agentskills.io format. Every
inbound skill passes through quarantine and a security scan before activation, and a background
Curator job manages the skill lifecycle without ever hard-deleting a skill.
## Requirements
### Requirement: Quarantine + security scan on install
The system MUST place any skill installed from another organisation or an external hub into a
quarantine state and MUST run OR's `SecurityService` scan on it before the skill can transition to
`active`.

#### Scenario: An org installs a skill published by another tenant

@e2e exclude legacy skills-marketplace scenario predating this wave (swept into diff
scope by the skill-self-improvement publish delta only); no committed Playwright
fixture provisions a second organisation — covered by
SkillMarketplaceServiceTest::testInstallFromSourceQuarantines and
testInstallRecordsDangerousScanReport.

- GIVEN organisation B publishes a skill to the shared marketplace
- WHEN organisation A installs that skill
- THEN the system MUST place the installed skill in a quarantine state
- AND the skill MUST NOT become usable by an agent until OR's `SecurityService` scan completes and passes

#### Scenario: A dangerous payload hidden in an auxiliary file is caught
@e2e tests/e2e/spec-coverage/skill-multifile-install.spec.ts
- GIVEN a package whose body is benign but whose `references/steps.md` carries a dangerous pattern
- WHEN a user installs that package
- THEN the scan report MUST reflect the dangerous verdict
- AND the skill MUST land quarantined
- AND one-click approval MUST remain blocked until the stricter override is used


### Requirement: Curator manages lifecycle without hard-delete
The system MUST run a background Curator job that transitions skills through active → stale →
archived based on usage/age, and MUST NOT hard-delete a skill at any point in that lifecycle.

@e2e exclude legacy scenario predating this wave: a daily background-job transition
with no browser trigger — covered by
SkillMarketplaceServiceTest::testCurateTransitionsAndNeverDeletes.

#### Scenario: A skill goes unused past the staleness threshold
- GIVEN a `Skill` object has not been used by any agent run for longer than the configured staleness threshold
- WHEN the Curator background job runs
- THEN the system MUST transition the skill's state from `active` to `stale`
- AND the system MUST NOT delete the skill or its underlying object/files

### Requirement: Publish to and consume from external hubs
The system MUST support publishing a locally-authored skill to an external hub (ClawHub, skills.sh)
and importing a skill from those hubs, both in agentskills.io format, reusing the `SkillSerializer`
from the skills-catalog spec.

@e2e exclude legacy scenario predating this wave: no live external hub exists in any
test environment (the OpenConnector hub route is a documented seam) — the structured
no-connector error path is covered by
SkillMarketplaceServiceTest::testPublishStructuredErrorWithoutConnector.

#### Scenario: A user publishes a local skill to an external hub
- GIVEN a locally-authored `Skill` object in `active` state
- WHEN the user chooses to publish it to an external hub
- THEN the system MUST serialize it to agentskills.io format via `SkillSerializer`
- AND the system MUST submit it to the selected hub's publish endpoint

### Requirement: Approving a quarantined skill requires action authorization
The system MUST require the caller to hold the `skill.approve-quarantined` action (via
`ActionAuthService::requireAction()`) before transitioning a `quarantined` skill towards
`active`. A caller without the action MUST receive `403 Forbidden` and the skill MUST
remain unchanged.

@e2e exclude legacy scenario predating this wave: the committed Playwright fixture
authenticates as admin only (admin always passes the ADR-023 matrix), so a browser
403 cannot be produced — covered by
SkillMarketplaceControllerTest::testApproveForbiddenForNonAdmin.

#### Scenario: A non-admin tenant member attempts to approve a quarantined skill
- **GIVEN** a `quarantined` `Skill` and a caller whose groups are not mapped to
  `skill.approve-quarantined` in the action matrix
- **WHEN** the caller calls `POST /api/skills/{id}/approve`
- **THEN** the system MUST respond `403 Forbidden`
- **AND** the skill's `state` MUST remain `quarantined`

@e2e exclude a server-side guard with no screen of its own. `SkillMarketplaceControllerTest::testApproveForbiddenForNonAdmin` (phpunit) sees a caller without the approve action get 403 and the service's approve never called, so the skill stays quarantined.

### Requirement: Overriding a dangerous scan verdict requires a stricter action
The system MUST require the caller to additionally hold the `skill.override-scan-verdict`
action before applying `force=true` to a skill whose content-scan verdict is `dangerous`.
Holding `skill.approve-quarantined` alone MUST NOT be sufficient to override a dangerous
verdict.

@e2e exclude legacy scenarios predating this wave: producing a dangerous-verdict
quarantined skill plus differently-granted callers needs fixtures no committed
Playwright suite provisions — covered by
SkillMarketplaceControllerTest::testApproveForceForbiddenWithoutOverrideAction and
testApproveForceSucceedsWithOverrideAction.

#### Scenario: A caller with approve rights but not override rights forces a dangerous skill
- **GIVEN** a `quarantined` `Skill` with a `dangerous` scan verdict
- **AND** a caller granted `skill.approve-quarantined` but not `skill.override-scan-verdict`
- **WHEN** the caller calls `POST /api/skills/{id}/approve` with `force=true`
- **THEN** the system MUST respond `403 Forbidden`
- **AND** the skill's `state` MUST remain `quarantined`

@e2e exclude a server-side guard with no screen of its own. `SkillMarketplaceControllerTest::testApproveForceForbiddenWithoutOverrideAction` (phpunit) grants the approve action but not the override action and sees `force=true` answered 403 with the service's approve never called. `SkillMarketplaceServiceTest::testApproveBlocksDangerousUntilForced` shows the service itself keeps a dangerous skill quarantined until forced.

#### Scenario: An admin overrides a dangerous scan verdict

@e2e exclude covered by SkillMarketplaceServiceTest::testApproveBlocksDangerousUntilForced (phpunit)
- **GIVEN** a `quarantined` `Skill` with a `dangerous` scan verdict
- **AND** an instance admin caller
- **WHEN** the admin calls `POST /api/skills/{id}/approve` with `force=true`
- **THEN** the system MUST transition the skill's `state` to `active`

### Requirement: Publishing a skill to a hub requires action authorization
The system MUST require the caller to hold the `skill.publish-hub` action before submitting
a skill to an external hub via OpenConnector.

@e2e exclude legacy scenario predating this wave: the admin-only Playwright fixture
cannot produce an action-matrix 403 — covered by
SkillMarketplaceControllerTest::testPublishForbiddenForNonAdmin.

#### Scenario: A non-admin tenant member attempts to publish a skill
@e2e tests/e2e/spec-coverage/skill-publish-authorization.spec.ts
- **GIVEN** a caller whose groups are not mapped to `skill.publish-hub`
- **WHEN** the caller calls `POST /api/skills/{id}/publish`
- **THEN** the system MUST respond `403 Forbidden`
- **AND** no outbound OpenConnector call MUST be made

### Requirement: A skill can be published to a tagged GitHub repository as the primary path
The system MUST let a skill owner publish an existing `Skill` to a NEW GitHub repository tagged
`topic:hermiq-skill`, committing the skill in agentskills.io format produced by `SkillSerializer`
(via `SkillService::exportSkill()`). Publish MUST reuse the broker-mediated, fail-closed
`GitHubTemplatePushService.push()` path: it MUST validate owner/repo coordinates before any GitHub call,
MUST refuse to overwrite an existing repository — with exactly ONE carve-out: a REPUBLISH of the
same skill to the exact `githubOwner`/`githubRepo` already stamped on that skill's provenance
MUST be allowed as an update-mode push, and publishing to any OTHER existing repository MUST
still be refused — and MUST never hold or log the GitHub token. Republish MUST require the same
publish action authorization as first publish, MUST be triggered only by an explicit user action
(the system MUST NEVER republish automatically), and MUST restamp `publishedAt` on success. The
file selection committed by publish AND republish MUST include `files['learnings.md']` when
present and MUST strip `files['learning-candidates.md']` — unvetted observations never leave the
instance; the strip is file SELECTION at export time and MUST NOT alter `SkillSerializer`'s
byte-for-byte round-trip of the files it does emit. Publish MUST be scoped to skills the caller
can already see — a skill outside the caller's tenant visibility MUST yield a 404 (never a 403
that confirms existence), matching template publish. The OpenConnector `publishToHub` path MUST
remain available as the secondary publish route.
<!-- Previous behavior: publish refused to overwrite ANY existing repository with no republish
     carve-out, and the exported file selection was not constrained — learning-candidates.md did
     not exist as a concept before skill-learnings/skill-self-improvement. -->

#### Scenario: Publishing a skill creates a tagged repo and stamps provenance
- GIVEN an authenticated user who can see `Skill` X and has an allowed `github` broker credential
- WHEN they publish `Skill` X to owner/repo `YOUR_OWNER_HERE/hermiq-skill-example` (visibility private)
- THEN the system exports the skill via `SkillSerializer`, creates the repo, tags it
  `topic:hermiq-skill`, and commits the agentskills.io package
- AND `Skill` X is updated with `githubOwner`, `githubRepo`, and `publishedAt` set
- AND the GitHub token is never held or logged by Hermiq

@e2e exclude no test environment performs real outbound GitHub calls (repo creation,
topic tagging), so the happy path cannot be asserted in a browser — covered by
SkillMarketplaceControllerTest::testGithubPublishSucceedsAndStampsProvenance and the
GitHubTemplatePushServiceTest suite.

#### Scenario: Publish fails closed when the broker is unavailable
- GIVEN the OpenRegister credential broker is not available
- WHEN a user attempts to publish a skill to GitHub
- THEN the publish is refused (503) and no token-bearing fallback is attempted

@e2e exclude broker unavailability cannot be staged from the committed Playwright
suite — fail-closed posture covered by
SkillMarketplaceControllerTest::testGithubPublishFailsClosedWhenBrokerUnavailable.

#### Scenario: Publish refuses to overwrite an existing repository

@e2e exclude covered by FederatedStorePublisherWireTest::testPushRefusesARepositoryThatAlreadyExists (phpunit)

- GIVEN the target owner/repo already exists on GitHub
- AND it is NOT the repo stamped on this skill's own `githubOwner`/`githubRepo` provenance
- WHEN a user attempts to publish a skill to it
- THEN the publish is refused and no commit is made, exactly as template publish refuses

#### Scenario: Republishing to the skill's own provenance repo updates it
- GIVEN `Skill` X was previously published and carries `githubOwner`/`githubRepo`/`publishedAt`
- AND an accepted new version postdates `publishedAt`
- WHEN a caller holding the publish action authorization triggers Republish
- THEN the system MUST push the current active version to exactly that provenance repo
  (update mode) and restamp `publishedAt`
- AND a republish attempt targeting any other owner/repo MUST be refused

#### Scenario: Republish never happens automatically
- GIVEN a published skill whose draft was just accepted (local version now newer)
- WHEN no user triggers the Republish action
- THEN the system MUST make no outbound GitHub call for that skill, indefinitely
- @e2e exclude covered by RepublishIsNeverAutomaticTest::testNoUnattendedCodePathRepublishesASkill (phpunit)

#### Scenario: The committed package ships learnings but never learning-candidates
- GIVEN a skill whose `files` map contains both `learnings.md` and `learning-candidates.md`
- WHEN it is published or republished to GitHub
- THEN the committed package MUST contain `learnings.md`
- AND MUST NOT contain `learning-candidates.md`
- AND the files that ARE emitted MUST round-trip byte-for-byte per the serializer contract
- @e2e exclude covered by SkillServiceTest::testPublishFileSelectionStripsCandidatesAndKeepsLearnings (phpunit)

#### Scenario: Publishing a skill outside the caller's visibility is a 404
- GIVEN a `Skill` that is not visible to the caller's tenant
- WHEN the caller attempts to publish it to GitHub
- THEN the system returns 404 (never a 403), and makes no outbound GitHub call

@e2e exclude no committed hermiq Playwright fixture provisions a second tenant, so
the cross-tenant 404 cannot be produced in a browser — covered by
SkillMarketplaceControllerTest::testGithubPublishSkillOutsideVisibilityIsNotFound.

#### Scenario: The provenance fields are never emitted into the committed package
- GIVEN a skill being published to GitHub
- WHEN `SkillSerializer` produces the agentskills.io package that is committed
- THEN the package MUST NOT contain `githubOwner`, `githubRepo`, or `publishedAt` — those are stamped on
  the `Skill` object only, mirroring `AgentTemplateSerializer::toPackage()` never emitting provenance

@e2e exclude the committed package's byte content is a serializer property no browser
assertion can observe — covered by the SkillSerializerTest suite (the serializer
emits only frontmatter/body/files; provenance fields are never part of the package
shape) and SkillServiceTest::testPublishFileSelectionStripsCandidatesAndKeepsLearnings.

### Requirement: A locally-authored skill can be installed through the quarantine gate

The system MUST accept `source: "local"` on the install-from-source quarantine path
(`SkillMarketplaceController::installFromSource` → `SkillMarketplaceService::installFromSource`)
so a skill authored inside this instance (e.g. via the chat "Save as skill" seam) is landed
`quarantined`, content-scanned via OpenRegister `ContentScanService`, and recorded with honest
`source` `local` provenance. `local` is already a valid value of the `Skill` schema's `source`
enum (`["local","org","hub"]`), so this MUST require no schema change — only the controller's
existing `org`/`hub` source whitelist is relaxed to also accept `local`. The quarantine
invariant MUST hold unchanged: a skill installed through this path MUST NOT be `active`, and
MUST require the existing action-gated Approve (`skill.approve-quarantined`) before an agent
can use it.

#### Scenario: A chat-authored skill lands quarantined with local provenance

@e2e tests/e2e/spec-coverage/skill-quarantine-landing.spec.ts
- GIVEN a user has reviewed a chat-produced SKILL.md in the authoring modal
- WHEN the seam installs it through `installFromSource` with `source: "local"`
- THEN the resulting `Skill` MUST have `state` `quarantined` and `source` `local`
- AND `ContentScanService` MUST have run over its body + frontmatter, recording a `scanReport`
- AND the skill MUST NOT be usable by an agent until it is Approved

#### Scenario: An unknown source value still defaults safely

@e2e tests/e2e/spec-coverage/skill-quarantine-landing.spec.ts
- GIVEN a caller passes a `source` value that is not one of `local`, `org`, or `hub`
- WHEN `installFromSource` runs
- THEN the source MUST default to `hub` (the existing safe fallback), and the skill MUST
  still land `quarantined`

### Requirement: A skill bundle MAY additionally carry agent definitions

A skill bundle repository (`hermiq-skills.json` + `skills/<name>/…`) MUST be extendable
with a sibling `agents[]` manifest section + `agents/<name>.json` files, so a virtual
app whose functionality lives in Hermiq AGENTS (reasoning personas with tools/prompts —
not documentation skills) can still be exported and reinstalled through the same
GitHub-backed bundle mechanism OpenBuild uses for its `skills` channel. This closes a
gap where an app's most operationally critical content (its agents) was invisible to
every export path: neither the connectors channel (OpenConnector-shaped) nor the
existing skills channel (SKILL.md-shaped) had anywhere to put an agent.

`SkillBundleSerializer::toBundle()`/`fromBundle()`/`agentsFromBundle()` MUST treat a
1.0 bundle (no `agents` key) as valid and agent-less — this is purely additive, and
`FORMAT_VERSION` only bumped its MINOR component (1.0 → 1.1) for exactly that reason.
`SkillBundleInstaller::installAgents()` MUST NOT overwrite an existing agent matched by
`name` — an agent's live-tuned prompt/tools are hand-authored content a silent
re-import must not clobber, unlike a skill (which the existing install path DOES
update). Publishing agents MUST require only READ access to the agent
(`AgentAccessService::loadAccessibleAgent()`), not modify rights — publishing
reads the agent and writes to an external repo, it never changes the live
object, so gating it on ownership would make any system-owned agent (owner
`__system__`) permanently unpublishable by any real user.

@e2e exclude bundle (de)serialization and idempotent-agent-upsert are unit-level
properties with no distinct UI surface beyond the existing bundle-publish/
bundle-install screens already covered — see SkillBundleSerializerTest below.

#### Scenario: A bundle with both skills and agents installs both

@e2e exclude covered by SkillBundleInstallerFromRepoTest::testInstallsSkillsAndAgentsAndSummarisesTheResult (phpunit)

- GIVEN a GitHub repository whose `hermiq-skills.json` manifest declares both `skills[]`
  and `agents[]`, each with matching `skills/<name>/` or `agents/<name>.json` content
- WHEN `SkillBundleInstaller::installFromRepo()` runs
- THEN every skill MUST install through the unchanged per-skill quarantine path, AND
  every agent MUST be created (if no agent of that `name` already exists) via
  `ObjectService::saveObject()` against the `hermiq`/`agent` register/schema

#### Scenario: Reinstalling a bundle never overwrites an existing agent

@e2e exclude covered by SkillBundleInstallerTest::testInstallAgentsNeverOverwritesAnExistingAgent (phpunit)

- GIVEN an agent named "Hydra Triage" already exists on this instance, hand-tuned since
  its last import
- WHEN a bundle also declaring an agent named "Hydra Triage" is installed again
- THEN the existing agent's `prompt`/`tools`/other fields MUST be left unchanged, and the
  outcome MUST report `unchanged` for that agent, never `installed` or a silent overwrite

#### Scenario: A 1.0 bundle with no agents key still installs its skills

@e2e exclude covered by SkillBundleSerializerTest::testLegacyBundleWithNoAgentsKeyParsesAsAgentless (phpunit)

- GIVEN a bundle published before this requirement existed (no `agents` key in its manifest)
- WHEN it is installed
- THEN every skill MUST install exactly as before, and `agentsFromBundle()` MUST return an
  empty array rather than treating the bundle as unparseable

Covered by SkillBundleSerializerTest (testAgentRoundTripsThroughBundle,
testLegacyBundleWithNoAgentsKeyParsesAsAgentless,
testDuplicateAgentFileNameIsDroppedNotOverwritten). `SkillBundleInstaller`'s
idempotent-upsert behaviour (never overwriting an existing agent) has no
dedicated unit test yet — verified instead via the live clean-install cycle
this requirement was built to pass; a `SkillBundleInstallerTest` is follow-up
work, not fabricated here.

### Requirement: The curator SHALL propose merging duplicate skills

The curator background job SHALL find active skills that duplicate each other and propose a
merge for each pair, naming the skill that stays and the one that goes. A merge SHALL wait for
a person's approval. On approval the system SHALL keep the surviving skill active, archive the
duplicate, and move every agent that used the duplicate to the survivor. It SHALL NOT
hard-delete either skill.

Rows: `sk-curator` (hermiq matrix).

#### Scenario: Two duplicate skills get one merge proposal

@e2e exclude covered by SkillMergeServiceTest::testTwoDuplicateSkillsGetOneProposal (phpunit)
- **GIVEN** two active skills that do the same thing
- **WHEN** the curator job runs
- **THEN** one merge proposal names the skill that stays and the skill that goes
- **AND** both skills stay active until a person decides

#### Scenario: An approved merge archives the duplicate and moves its agents

@e2e tests/e2e/spec-coverage/skills-curator-merges-duplicates.spec.ts
- **GIVEN** a merge proposal and an agent that uses the duplicate skill
- **WHEN** a person approves the merge
- **THEN** the duplicate is archived, not deleted
- **AND** the agent now uses the surviving skill

#### Scenario: A rejected merge changes nothing

@e2e tests/e2e/spec-coverage/skills-curator-merges-duplicates.spec.ts
- **WHEN** a person rejects a merge proposal
- **THEN** both skills stay active and the curator does not propose the same pair again

### Requirement: An installed skill records its canonical origin

A skill installed from a published bundle SHALL record the canonical location it came
from in `sourceUrl`, in the form `https://<host>/<owner>/<repo>/skills/<bundleName>`.

The recorded URL SHALL NOT include a git ref. A branch is not identity, and pinning
one would make the same skill on two branches two different skills.

#### Scenario: The schema accepts a canonical source URL
@e2e tests/e2e/spec-coverage/skill-canonical-origin.spec.ts
- **WHEN** a skill object is written with `sourceUrl` set to
  `https://github.com/ConductionNL/buildiq-hydra/skills/example-skill`
- **THEN** the value is stored and returned unchanged

#### Scenario: A skill without an origin is still valid
@e2e tests/e2e/spec-coverage/skill-without-origin.spec.ts
- **WHEN** a skill object is written with no `sourceUrl` at all
- **THEN** the write succeeds
- **AND** every one of the 101 pre-existing skills remains valid

### Requirement: The refresh clock is separate from the publish clock

A skill SHALL record when it was last updated FROM its source in `sourceUpdatedAt`,
distinct from the existing `publishedAt`.

`publishedAt` records publication TO a remote and is empty on an instance that only
installs. Answering "has anything changed since we last synced?" against it would
therefore always answer no, so the install direction SHALL have its own field.

#### Scenario: The two clocks are independent

@e2e exclude covered by SkillUpsertPolicyTest::testTheLearningsClockIsSourceUpdatedAtNotPublishedAt (phpunit)
- **WHEN** a skill has `sourceUpdatedAt` set and `publishedAt` empty
- **THEN** both values are stored as given, and neither is derived from the other

### Requirement: Installing a skill that is already present updates it

A bundle install SHALL match each incoming skill against the skills already on the
instance and update the match in place. It SHALL NOT create a second object for a
skill it already has.

Matching resolves in order: an exact `sourceUrl` match; failing that, a ONE-TIME
fallback to the normalised skill name among skills that carry no `sourceUrl`. On any
match the resolved `sourceUrl` SHALL be stamped, so every later install matches
exactly and the fallback is never needed twice for the same skill.

#### Scenario: Re-installing a bundle does not duplicate its skills

@e2e exclude covered by SkillMarketplaceServiceTest::testReinstallFromTheSameSourceUpdatesInPlace (phpunit)
- **WHEN** a bundle of 94 skills is installed onto an instance that already holds
  those 94 skills
- **THEN** no new skill objects are created
- **AND** the total skill count is unchanged

#### Scenario: A skill installed before identity existed is matched once by name

@e2e exclude covered by SkillIdentityResolverTest::testSkillWithoutIdentityIsMatchedByName (phpunit)
- **WHEN** a skill exists with no `sourceUrl` and the same normalised name as an
  incoming skill
- **THEN** the existing skill is updated rather than duplicated
- **AND** its `sourceUrl` is stamped with the incoming canonical URL

#### Scenario: A name collision against an already-identified skill does not match

@e2e exclude covered by SkillIdentityResolverTest::testNameFallbackDoesNotMatchAnAlreadyIdentifiedSkill (phpunit)
- **WHEN** an incoming skill shares a normalised name with an existing skill that
  ALREADY carries a DIFFERENT `sourceUrl`
- **THEN** the name fallback does not match it
- **AND** the incoming skill is installed as a distinct skill

### Requirement: The same skill from a mirror is the same skill

Known mirror hosts SHALL be normalised to a single canonical host before `sourceUrl`
is compared or stored, so that a skill installed from a mirror and one installed
from the origin resolve to one object. Repositories are mirrored across hosts.

#### Scenario: A mirrored origin resolves to the canonical one

@e2e exclude covered by SkillIdentityResolverTest::testMirrorHostResolvesToTheCanonicalOne (phpunit)
- **WHEN** a skill previously installed from `https://github.com/OWNER/REPO/skills/example`
  is installed again from the equivalent mirrored host
- **THEN** it matches the existing skill and updates it
- **AND** no second object is created

### Requirement: Curated state survives an update

Updating a skill SHALL replace only content carried by the bundle — `body`,
`frontmatter`, `files`, `description`. It SHALL NOT modify `maturityLevel`,
`targetLevel`, `levelEvidence`, `installedOn`, `createdBy`, `publishedAt`,
`archivedAt` or `lastAcceptedVersionAt`.

Those record human decisions and earned history. An app shipping new content has no
standing to reset them.

#### Scenario: An update leaves curation untouched

@e2e exclude covered by SkillUpsertPolicyTest::testCurationSurvivesAnUpdate (phpunit)
- **WHEN** a skill with a maturity level, evidence and two agent installations is
  updated from its bundle
- **THEN** its body and files reflect the bundle
- **AND** its maturity, evidence and agent installations are unchanged

### Requirement: A content change returns a skill to quarantine

When the incoming content differs from what is stored, the updated skill SHALL be set
to `quarantined` with a reason naming the change, regardless of its previous state.

Preserving an approval across a content change would allow unreviewed content to run
under a decision made about different content.

#### Scenario: An approved skill whose content changed is re-quarantined

@e2e exclude covered by SkillUpsertPolicyTest::testContentChangeReQuarantines (phpunit)
- **WHEN** an `active` skill is updated and the incoming body differs
- **THEN** its state becomes `quarantined`
- **AND** the quarantine reason identifies that the content changed on update

#### Scenario: An unchanged skill keeps its state

@e2e exclude covered by SkillUpsertPolicyTest::testIdenticalContentLeavesStateUntouched (phpunit)
- **WHEN** a skill is re-installed and the incoming content is identical
- **THEN** its state is unchanged
- **AND** it is reported as unchanged rather than updated

### Requirement: Local learnings are never overwritten by an update

An incoming `learnings.md` SHALL NOT replace the local one when learnings have been
accepted locally since the last sync from source — a skill accumulates local
learnings in `learnings.md` (ADR-068 §3). Every other part of the update
SHALL still apply, and the outcome SHALL report that the local learnings were kept.

The condition SHALL require BOTH that `lastAcceptedVersionAt` postdates
`sourceUpdatedAt` AND that the incoming `learnings.md` actually differs, so that it
cannot fire for a skill nobody has taught anything.

This SHALL NOT be derived from `publishedAt`, which records publication TO a remote
and is empty on an instance that only installs — a check against it would silently
never fire.

#### Scenario: Local learnings survive an update that would replace them

@e2e exclude covered by SkillUpsertPolicyTest::testLocalLearningsAreKeptAndTheRestStillUpdates (phpunit)
- **WHEN** a skill whose `lastAcceptedVersionAt` postdates its `sourceUpdatedAt` is
  updated from a bundle carrying a DIFFERENT `learnings.md`
- **THEN** the stored `learnings.md` is unchanged
- **AND** the body and other files are updated
- **AND** the outcome reports the local learnings were kept

#### Scenario: A skill with no local learnings takes the incoming ones

@e2e exclude covered by SkillUpsertPolicyTest::testWithoutLocalLearningsTheIncomingOnesAreTaken (phpunit)
- **WHEN** a skill whose `lastAcceptedVersionAt` does NOT postdate `sourceUpdatedAt`
  is updated from a bundle carrying a different `learnings.md`
- **THEN** the incoming `learnings.md` is stored
- **AND** nothing is reported as kept

### Requirement: Every installed skill records when it was refreshed

On every successful install or update from a bundle, `sourceUpdatedAt` SHALL be
stamped. Without it the learnings comparison has no clock and would never fire twice.

#### Scenario: The refresh clock advances on update

@e2e exclude covered by SkillUpsertPolicyTest::testIdentityAndRefreshClockAreStamped (phpunit)
- **WHEN** a skill is updated from its bundle
- **THEN** its `sourceUpdatedAt` reflects that update
- **AND** its `lastAcceptedVersionAt` is unchanged

### Requirement: A person can see why a skill needs review and where it came from

The skill's detail page SHALL show everything this change decides: that a skill was
re-quarantined, why, where it was installed from, when it was last refreshed, and
whether local learnings are ahead of the source.

Before this, all of it was reported ONLY in the install API response, which is
nowhere a person looks. A warning that never reaches a person is not a warning.

The learnings notice SHALL render only when `lastAcceptedVersionAt` postdates
`sourceUpdatedAt`, the same condition under which an update preserves the local
file, so a skill nobody has taught anything never shows it.

The surface SHALL be read-only: it reports state and never changes it. Approval
stays with the existing quarantine review gate.

#### Scenario: A quarantined skill shows its state and the reason
- **WHEN** a skill that was re-quarantined by a content change is opened
- **THEN** its detail page shows that it is awaiting review
- **AND** shows the recorded quarantine reason

#### Scenario: An installed skill shows where it came from and when it was refreshed
- **WHEN** a skill installed from a bundle is opened
- **THEN** its detail page shows the canonical source URL it was installed from
- **AND** shows when it was last updated from that source

#### Scenario: The learnings notice appears only when learnings are ahead of the source
- **WHEN** a skill whose `lastAcceptedVersionAt` postdates its `sourceUpdatedAt` is opened
- **THEN** its detail page warns that local learnings are ahead of the source
- **AND** a skill whose learnings are NOT ahead shows no such warning

### Requirement: Many skills publish to a single repository
The system MUST be able to publish a set of skills to one repository, laying each skill out under `skills/<name>/` with its `SKILL.md` and its auxiliary files at their own relative paths, and MUST write a root `hermiq-skills.json` manifest describing the set.

#### Scenario: A set of skills publishes as one artefact

@e2e exclude covered by SkillBundleSerializerGoldenTest::testToBundleWritesExactFilesAndDrops (phpunit)

- GIVEN three skills, one of which carries auxiliary files
- WHEN the set is published to a bundle repository
- THEN the repository MUST contain `hermiq-skills.json` at its root
- AND each skill MUST appear under `skills/<name>/SKILL.md`
- AND the auxiliary files MUST appear under that same skill's directory at their original relative paths

#### Scenario: An existing bundle repository is updated, not refused

@e2e exclude covered by FederatedStorePublisherGoldenTest::testBundlePublish (phpunit)

- GIVEN a bundle repository that already exists
- WHEN the same set is published again with a changed skill
- THEN the publish MUST succeed
- AND the response MUST report `created: false`
- AND paths outside `skills/` and `hermiq-skills.json` MUST be preserved

#### Scenario: A bundle repo is not mistaken for a single-skill repo
@e2e tests/e2e/spec-coverage/skill-bundle.spec.ts
- GIVEN a published bundle repository
- WHEN the single-skill catalogue searches its own discovery topic
- THEN the bundle repository MUST NOT be returned as an installable single skill

### Requirement: A bundle installs as many individually-quarantined skills
The system MUST install every skill in a bundle through the same per-skill path an individual install uses: each skill MUST be content-scanned individually, and each MUST land in the quarantine state. The system MUST NOT offer a bulk approval that clears a bundle's skills without individual review.

#### Scenario: Installing a bundle quarantines every skill
- GIVEN a bundle containing three skills
- WHEN the bundle is installed
- THEN three skills MUST be persisted
- AND every one of them MUST be in the quarantine state
- AND each MUST carry its own scan report
- @e2e exclude covered by SkillBundleInstallQuarantineTest::testInstallingABundleQuarantinesEverySkill (phpunit)

#### Scenario: One dangerous skill does not contaminate or block the others
- GIVEN a bundle where exactly one skill carries a dangerous payload in an auxiliary file
- WHEN the bundle is installed
- THEN that skill MUST be recorded with a dangerous verdict
- AND the remaining skills MUST still install
- AND the response MUST identify which skill was flagged
- @e2e exclude covered by SkillBundleInstallQuarantineTest::testOneDangerousSkillDoesNotContaminateOrBlockTheOthers (phpunit)

#### Scenario: A partial failure is reported, not hidden

@e2e tests/e2e/spec-coverage/skill-bundle.spec.ts
- GIVEN a bundle in which one entry cannot be parsed
- WHEN the bundle is installed
- THEN the response MUST report a non-zero `failed` count
- AND MUST list the per-skill outcome for every entry
- AND MUST NOT report overall success

### Requirement: Bundle entries are validated before use as paths
The system MUST validate each skill name from the bundle manifest as a kebab-case slug before using it as a directory component, and MUST reject any entry whose resolved path escapes its own `skills/<name>/` prefix. Rejection MUST drop the entry rather than rewrite it to a safe form.

#### Scenario: A crafted skill name cannot escape the bundle

@e2e tests/e2e/spec-coverage/skill-bundle.spec.ts
- GIVEN a bundle manifest declaring a skill named `../../etc`
- WHEN the bundle is installed
- THEN that entry MUST be rejected
- AND the rejection MUST be logged
- AND no file MUST be written outside the skill objects

#### Scenario: A bundle bounded by size reports truncation

@e2e exclude covered by SkillBundleSerializerTest::testSkillCapIsEnforced (phpunit)
- GIVEN a bundle exceeding the per-bundle skill or byte bound
- WHEN it is installed
- THEN the response MUST report `truncated: true`
- AND MUST NOT silently present a partial install as complete

### Requirement: A multi-file skill survives the install round trip intact
The system MUST persist auxiliary files supplied with an installed skill into the Skill's `files[]`, so that a skill published with auxiliary files installs with those same files. The system MUST NOT report a successful install while silently discarding auxiliary content.

#### Scenario: A skill published with reference files installs with them
@e2e tests/e2e/spec-coverage/skill-multifile-install.spec.ts
- GIVEN a skill whose package carries `references/local-checks.md` and `learnings.md`
- WHEN a user installs that package
- THEN the persisted Skill MUST have exactly two `files[]` entries
- AND the entry named `references/local-checks.md` MUST have byte-identical content to the supplied file
- AND the entry named `learnings.md` MUST be present

#### Scenario: A single-file package still installs unchanged

@e2e tests/e2e/spec-coverage/skill-multifile-install.spec.ts

- GIVEN a package consisting only of a `---` fenced frontmatter block and a body
- WHEN a user installs that package
- THEN the install MUST succeed
- AND the persisted Skill MUST have an empty `files[]`
- AND the frontmatter MUST round-trip byte-for-byte as it does today

#### Scenario: Frontmatter fidelity is preserved through the directory form
- GIVEN a skill package in directory form whose `SKILL.md` carries a frontmatter block with comments and non-canonical key ordering
- WHEN the package is parsed and then re-serialised
- THEN the emitted `SKILL.md` frontmatter MUST be byte-identical to the input
- AND the auxiliary file set MUST be unchanged in both names and contents
- @e2e exclude covered by SkillSerializerTest::testDirectoryFormKeepsFrontmatterAndFilesByteForByte (phpunit)

### Requirement: Auxiliary file paths are validated on install
The system MUST reject an auxiliary file whose name is absolute, contains a `.` or `..` or empty path segment, contains a backslash, or exceeds 200 characters. The system MUST reject the offending entry rather than rewriting it to a safe form, and MUST record that the entry was rejected.

#### Scenario: A traversal path is rejected, not sanitised

@e2e tests/e2e/spec-coverage/skill-multifile-install.spec.ts

- GIVEN a package carrying an auxiliary file named `../../etc/passwd`
- WHEN a user installs that package
- THEN that entry MUST NOT appear in the persisted `files[]`
- AND the rejection MUST be logged
- AND no file MUST be written outside the Skill object

#### Scenario: A package of entirely unsafe paths still installs its body
- GIVEN a package whose every auxiliary entry has an unsafe name
- WHEN a user installs that package
- THEN the install MUST succeed
- AND the persisted Skill MUST have an empty `files[]`
- AND the Skill's body and frontmatter MUST be persisted unchanged
- @e2e exclude covered by SkillSerializerTest::testAllUnsafePathsStillYieldsValidBody (phpunit)

#### Scenario: A nested path within bounds is accepted

@e2e exclude covered by SkillSerializerTest::testPathSafetyBoundaries and SkillSerializerTest::testDirectoryFormRoundTripsAuxiliaryFiles (phpunit)

- GIVEN a package carrying an auxiliary file named `references/persona.md`
- WHEN a user installs that package
- THEN the entry MUST be persisted with its name preserved exactly, including the `/` separator

## User Stories

- As an org admin, I want to share skills across tenants within my organisation so that teams don't duplicate work.
- As a skill author, I want to publish my skill to ClawHub or skills.sh so that the wider community can use it.
- As a security reviewer, I want every externally-sourced skill quarantined and scanned before it can run so that malicious skills can't execute unchecked.
- As a platform operator, I want stale skills archived rather than deleted so that historical agent configurations remain reconstructable.

## Acceptance Criteria

- [ ] Skills installed from another org or external hub start in a quarantine state
- [ ] OR `SecurityService` scan must pass before a quarantined skill can become `active`
- [ ] Curator background job transitions active→stale→archived on a schedule
- [ ] No code path hard-deletes a `Skill` object
- [ ] Publish/import to at least one external hub (ClawHub or skills.sh) works via `SkillSerializer`

## Notes

Depends on `skills-catalog` (V1) for the base `Skill`/`SkillSource` schemas and `SkillSerializer`, and
on OpenRegister's `SecurityService`. Related: ADR-003 (memory & skills as OR objects). External hub
API contracts (ClawHub, skills.sh) are unconfirmed and need research before moving to `planned`.
