# agent-template-github-store Specification

**Status**: active (agent-template + skill GitHub search + publish live; unified into one Marketplace page)

**OpenSpec changes:** `agent-template-github-store` — DONE: server-backed GitHub search for `topic:hermiq-agent-template` repos (`GitHubTemplateCatalogService`) + broker-authed publish (`GitHubTemplatePushService`, the GitHub token never reaches Hermiq). `hermiq-github-store` — DONE: generalises both services to also index/push skills, and replaces `AgentTemplateGallery` with one unified Marketplace page (agent templates + skills, per-kind filter); the `/agent-templates` route + menu item are removed.

## Purpose
TBD - created by archiving change agent-template-github-store. Update Purpose after archive.
## Requirements
### Requirement: The system MUST provide a server-backed search for hermiq-agent-template repos
The search MUST query GitHub for repositories tagged `topic:hermiq-agent-template` **and**
`topic:hermiq-skill`, optionally narrowed by a free-text term, and return normalised result cards each
tagged with its `kind` (`agent-template` | `skill`), without exposing the raw GitHub response body or any
token. A per-kind filter MUST let the caller restrict results to one kind. Fetching a card's package
content MUST use the package filename for that card's kind (the agent-template package file for
`agent-template`, the agentskills.io skill package file for `skill`).

#### Scenario: Default search with no query returns tagged repos of both kinds
- GIVEN an authenticated Hermiq user opens the unified "Store" page
- WHEN no search term has been entered and no kind filter is applied
- THEN the system queries GitHub for both `topic:hermiq-agent-template` and `topic:hermiq-skill` and
  renders one card per result, each carrying its `kind`, owner, repo, name, description, version, and
  stars
@e2e exclude covered by tests/vitest/template-store-search.spec.js 'searches both kinds and merges their cards' (vitest)

#### Scenario: The kind filter restricts results to one kind
- GIVEN the Marketplace page is open with results of both kinds
- WHEN the user selects the "Skills" kind filter
- THEN only `kind: "skill"` cards are shown, and template cards are hidden
@e2e exclude covered by tests/vitest/template-store-search.spec.js 'searches one kind under a kind filter, and a failed search answers unreachable' (vitest)

#### Scenario: Free-text term narrows the search
- GIVEN the Marketplace page is open
- WHEN the user types a search term into the search box
- THEN the term is appended to the topic query and the result cards update to the narrowed set across
  the active kind(s)
@e2e exclude covered by tests/vitest/template-store-search.spec.js 'searches both kinds and merges their cards' (vitest)

### Requirement: The system MUST degrade gracefully when GitHub is rate-limited or unreachable
The search endpoint MUST return a 200 response with an empty card list and a clear outcome/
rate-limit indicator when the anonymous GitHub call is rate-limited or fails, rather than
surfacing a 5xx to the caller, and MUST hint that supplying a GitHub credential raises the limit.

#### Scenario: Anonymous rate limit is hit
@e2e exclude covered by GitHubTemplateCatalogEngineSearchTest::testARateLimitedEngineSearchSaysSo (phpunit)
- GIVEN no `github`-provider credential is configured for the caller
- WHEN the anonymous GitHub search call returns HTTP 403/429
- THEN the search endpoint responds 200 with `cards: []`, `outcome: "github_rate_limited"`,
  `rateLimited: true`
- AND the gallery shows a non-blocking hint to add a GitHub credential to raise the limit

#### Scenario: A broker credential upgrades the call
- GIVEN the caller has an allowed `github`-provider credential
- WHEN the caller performs a search with that credential's id attached
- THEN the search is routed through the OpenRegister credential broker and the response reports
  `brokerUsed: true`
- @e2e exclude covered by GitHubTemplateCatalogEngineSearchTest::testASearchGoesThroughTheEngineAsHermiq (phpunit)

### Requirement: The system MUST install a discovered template through the existing quarantine gate
Installing a chosen GitHub result MUST fetch its template package file and pass it through the
UNCHANGED `AgentTemplateService::importPackage()` path with `source='hub'` — the same quarantine +
`ContentScanService` scan a pasted hub package already undergoes. No new quarantine or scanning
logic MUST be introduced.

#### Scenario: Installing a GitHub template lands it quarantined
- GIVEN a search result card is installable
- WHEN the user clicks "Install" on that card
- THEN the system fetches the repo's template package file, calls `importPackage(source: 'hub')`,
  and the resulting `AgentTemplate` is created with `state: "quarantined"` and a populated
  `scanReport`, identical in shape to a pasted-package hub import
- @e2e exclude covered by AgentTemplateControllerTest::testGithubInstallImportsWithHubSource (phpunit)

#### Scenario: A dangerous scan verdict still blocks one-click approval
- GIVEN a GitHub-installed template's `systemPrompt` triggers a `dangerous` content-scan verdict
- WHEN a reviewer attempts to approve it without `force`
- THEN the approval is refused (409) exactly as `AgentTemplateController::approve()` already
  refuses a pasted-package import with the same verdict
- @e2e exclude covered by AgentTemplateControllerTest::testApproveConflictNotFoundAndFailure (the approve path is the same for a GitHub-installed template) (phpunit)

### Requirement: The system MUST validate repo coordinates before any GitHub call
`owner`, `repo`, and an optional `ref` MUST be validated against safe patterns
(`^[A-Za-z0-9._-]{1,100}$` for owner/repo; a safe git-ref pattern) before interpolating them into
any GitHub API path, for both search-result installs and publish targets.

#### Scenario: An invalid owner/repo is rejected before any outbound call
- GIVEN a client sends an install or publish request with an owner or repo value that does not
  match the safe pattern
- WHEN the request is validated
- THEN the system returns 400 `invalid_repo` and makes no outbound GitHub call
- @e2e exclude covered by AgentTemplateControllerTest::testGithubInstallInvalidRepoIsBadRequest (phpunit)

### Requirement: The system MUST let a template owner publish it to a new tagged GitHub repository
Publishing MUST create a new GitHub repository — under a caller-chosen owner/repo name and
visibility — carrying a `topic:hermiq-agent-template` descriptor, with the committed file built
from `AgentTemplateSerializer::toPackage()` — the same package shape `exportTemplate()` already
produces.

#### Scenario: Publish creates a repo and commits the package
@e2e exclude covered by GitHubTemplatePushEngineTest::testAFirstPublishCommitsThroughTheEngine (phpunit)
- GIVEN the caller owns/can view an active `AgentTemplate` and supplies a broker `github`
  credential, target owner, repo name, and visibility
- WHEN the caller publishes the template
- THEN the system creates the repository, commits a single blob containing the serialized
  package, and returns the repo URL and commit SHA

### Requirement: The system MUST never hold or log the GitHub token
Every publish/search/install GitHub call MUST route through the OpenRegister credential broker by
`{method, path, body}` plus a credential UUID, MUST NOT accept or persist a raw GitHub token from
the client, and MUST fail closed (never fall back to an app-held token) when the broker is
unavailable. Broker-call failures MUST be logged with method + path only, never a body or
token-shaped string.

#### Scenario: Publish without the broker installed fails closed
- GIVEN the OpenRegister credential broker is not available on this instance
- WHEN a publish is attempted
- THEN the system refuses with an error indicating the broker is required, and no GitHub call is
  attempted
- @e2e exclude covered by AgentTemplateControllerTest::testPublishGithubFailsClosedWithoutBroker (phpunit)

#### Scenario: A broker call failure never logs the token
- GIVEN a broker-mediated GitHub call fails
- WHEN the failure is logged
- THEN the log entry contains only the HTTP method and path, never the request body or any
  token-shaped string
- @e2e exclude covered by GitHubBrokerClientTest::testAFailedBrokerCallNeverLogsTheBodyOrTheToken (phpunit)

### Requirement: The system MUST refuse to overwrite an existing GitHub repository
Publish MUST check that the target `owner/repo` does not already exist before creating it, and
MUST refuse the publish with a clear error when it does, rather than force-pushing over existing
content.

#### Scenario: Publishing to an existing repo is refused
@e2e exclude covered by GitHubTemplatePushEngineTest::testAFirstPublishStillRefusesAnExistingRepository (phpunit)
- GIVEN a repository already exists at the caller-chosen owner/repo
- WHEN the caller attempts to publish an `AgentTemplate` there
- THEN the system refuses with an "already exists" error and creates nothing

### Requirement: The system MUST record GitHub publish provenance without leaking it into packages
A successful publish MUST record the last publish target (`githubOwner`, `githubRepo`,
`publishedAt`) on the `AgentTemplate` object, and MUST NOT include these provenance fields in the
portable package `AgentTemplateSerializer::toPackage()` produces.

#### Scenario: A successful publish updates provenance fields
- GIVEN a publish succeeds
- WHEN the template is subsequently read
- THEN `githubOwner`, `githubRepo`, and `publishedAt` reflect the just-completed publish
- @e2e exclude covered by AgentTemplateControllerTest::testPublishGithubSucceedsAndRecordsProvenance (phpunit)

#### Scenario: Provenance never leaks into the exported package
- GIVEN a template has been published and carries `githubOwner`/`githubRepo`/`publishedAt`
- WHEN the template is exported via `exportTemplate()`
- THEN the resulting package contains none of those three fields
- @e2e exclude covered by AgentTemplateSerializerTest::testToPackageEmitsOnlyPortableFields (phpunit)

### Requirement: The system MUST scope publish to templates the caller can already see
Publish MUST resolve the template through the same tenant-scoped `AgentTemplateService::get()`
path every other template action uses, so a caller cannot publish a template outside their
organisation's visibility.

#### Scenario: A caller cannot publish a template from another organisation
- GIVEN an `AgentTemplate` belongs to an organisation the caller is not a member of
- WHEN the caller attempts to publish it by UUID
- THEN the system responds as if the template does not exist (404), identical to `show()`/
  `update()`'s existing tenant-scoping behaviour
- @e2e exclude covered by AgentTemplateControllerTest::testPublishGithubNotFound (phpunit)

### Requirement: A single unified Store page replaces the Agent templates gallery
The system MUST present one "Store" manifest page that serves discovery and publish for both agent
templates and skills, and MUST retire the standalone `AgentTemplateGallery` page: its `/agent-templates`
route and its "Agent templates" menu item MUST be removed, with any in-app reference to the retired
route repointed to the Marketplace page. The Marketplace page MUST reuse the existing `agent-template-github-store`
store widget and the `agent-template-row-actions` / `skill-row-actions` widgets rather than introduce a
new action surface.

#### Scenario: The Agent templates menu item and route are gone
- GIVEN the app is loaded after this change
- WHEN the user inspects the navigation menu and the router
- THEN there is no "Agent templates" menu item and no `/agent-templates` route
- AND the unified "Store" page is reachable and shows both agent-template and skill discovery
- @e2e exclude covered by tests/vitest/store-replaces-agent-templates.spec.js (vitest; menu, route and Store page are manifest-declared)

#### Scenario: An in-app link that used to open the gallery now opens the Store
- GIVEN an in-app action previously navigated to the `AgentTemplateGallery` route
- WHEN that action is triggered after this change
- THEN it navigates to the Marketplace page instead, with no dead route
- @e2e exclude a route-table property; covered by tests/vitest/store-replaces-agent-templates.spec.js 'has no Agent templates menu item and no /agent-templates route' and 'reaches the Store page from the menu' (vitest)

### Requirement: The system MUST install a discovered skill through the skill quarantine gate
Installing a chosen GitHub result of kind `skill` MUST fetch its agentskills.io package file and pass it
through the UNCHANGED `SkillMarketplaceService::installFromSource(source: 'hub')` path — the same
quarantine + `ContentScanService` scan a pasted/OpenConnector-sourced skill package already undergoes.
No new quarantine or scanning logic MUST be introduced; coordinate validation MUST run before any GitHub
call exactly as for template installs.

#### Scenario: Installing a GitHub skill lands it quarantined
@e2e exclude covered by SkillMarketplaceServiceTest::testInstallFromSourceQuarantines (phpunit)
- GIVEN a search result card of kind `skill` is installable
- WHEN the user clicks "Install" on that card
- THEN the system fetches the repo's skill package file, calls
  `installFromSource(source: 'hub')`, and the resulting `Skill` is created with `state: "quarantined"`
  and a populated `scanReport`, identical in shape to an OpenConnector hub install

#### Scenario: A dangerous scan verdict still blocks one-click approval for a GitHub skill
- GIVEN a GitHub-installed skill's content triggers a `dangerous` content-scan verdict
- WHEN a reviewer attempts to approve it without `force`
- THEN the approval is refused exactly as `SkillMarketplaceController::approve()` already refuses a
  dangerous-verdict skill, requiring the `skill.override-scan-verdict` action (ADR-023)
- @e2e exclude covered by SkillMarketplaceControllerGoldenTest::testApproveAnswers and ::testApproveActionChecks (the approve path is the same for a GitHub-installed skill) (phpunit)

### Requirement: The store MUST reach GitHub only through OpenRegister's federated config engine, keeping its wire behaviour

The marketplace's search, install and publish SHALL run on OpenRegister's
`FederatedConfigService` (store-through-federated-config): searches through
`discoverOutcome()`, every repository read through `fetchPackage()`, every commit
through `publishFiles()`. Hermiq SHALL make no GitHub search, read or commit of
its own; it keeps only the repository creation, the refusal of an existing
repository on a first publish, the republish existence check and the topic merge,
all through the credential broker. An engine that is absent or fails SHALL make
the store report GitHub unreachable, and a publish the engine did not commit SHALL
fail with nothing committed. The behaviour below SHALL hold on that route.

#### Scenario: A brokered call names hermiq and the acting user
@e2e exclude pinned by FederatedStorePublisherWireTest::testEveryBrokerCallNamesHermiqAndTheActingUser and FederatedStoreCatalogWireTest::testAPackageReadNamesHermiqTheActingUserAndTheCredentialToTheEngine; a browser run cannot see which app id reached the broker.

- GIVEN a user picks a GitHub credential whose `allowedApps` contain `hermiq`
- WHEN the marketplace makes a brokered GitHub call with it, or asks the engine to
- THEN the call names `hermiq` as the app and carries the user as the acting user

#### Scenario: Publishing a bundle keeps the repository's other topics
@e2e exclude pinned by FederatedStorePublisherWireTest::testBundlePublishKeepsTheRepositorysOtherTopics; an end-to-end run would write topics on a real GitHub repository.

- GIVEN a repository already carries the topic `openbuild-app`
- WHEN a skill bundle is published into it
- THEN the repository carries both `openbuild-app` and `hermiq-skill-bundle`

#### Scenario: A publish the engine did not commit fails
@e2e exclude pinned by FederatedStorePublisherWireTest::testAFailingEngineFailsThePublish and GitHubTemplatePushEngineTest::testAFailingEngineFailsThePublish; the engine cannot be made to fail on demand in a live run.

- GIVEN the engine fails or names no commit
- WHEN a bundle, a skill or a template is published
- THEN the publish fails saying nothing was published
- AND hermiq uploads no blob and moves no ref of its own

#### Scenario: A publish hands the engine every file and returns its commit
@e2e exclude pinned by FederatedStorePublisherWireTest::testPushReturnsTheEnginesCommitSha, testBundlePublishHandsTheEngineEveryPathInOneCommit and testRepublishCommitsAuxiliaryFilesAtTheirOwnPaths; an end-to-end run would commit to a real GitHub repository.

- GIVEN a repository the publish created or found
- WHEN a bundle, a skill or a template is published
- THEN every safe path is handed to the engine in one commit on the branch the repository reports
- AND the publish returns the sha of the engine's commit

#### Scenario: The chosen visibility reaches repository creation
@e2e exclude pinned by FederatedStorePublisherWireTest::testPushCreatesTheRepositoryWithTheChosenVisibility and testBundlePublishCreatesAnAbsentRepositoryWithTheChosenVisibility; an end-to-end run would create a real GitHub repository.

- GIVEN a user publishes with visibility `private`
- WHEN the marketplace creates the repository
- THEN the repository is created private
- AND a marketplace publish never creates a public repository the user did not ask for

#### Scenario: Install reads the whole package, not one file
@e2e exclude pinned by FederatedStoreCatalogWireTest::testAuxiliaryFilesAreEveryBlobExceptThePackage and testABundleKeepsItsAgentDefinitions; the fake GitHub controls the tree, which a live repository cannot.

- GIVEN a skill repository holds `hermiq-skill.md` and `references/steps.md`
- AND a bundle repository holds `hermiq-skills.json`, `skills/` and `agents/`
- WHEN either is installed
- THEN the skill arrives with its auxiliary files
- AND the bundle arrives with its skills and its agent definitions

#### Scenario: Search sends the free-text term to the engine
@e2e exclude pinned by FederatedStoreCatalogWireTest::testSearchSendsTheFreeTextTermToTheEngine; a browser run cannot see the query hermiq hands the engine.

- GIVEN a user searches the marketplace for `meeting notes`
- WHEN the marketplace searches
- THEN the engine is asked for the kind's topic and the term together, as hermiq

#### Scenario: Without the engine the store is unreachable, never a GitHub call of its own
@e2e exclude pinned by GitHubTemplateCatalogEngineSearchTest::testWithoutTheEngineTheStoreIsUnreachable and GitHubTemplateCatalogEngineReadTest::testWithoutTheEngineTheStoreReadsNothing; a live instance always has the engine.

- GIVEN an OpenRegister without the federated config engine
- WHEN the marketplace searches or installs
- THEN the search reports GitHub unreachable and the install reads nothing
- AND hermiq makes no GitHub request itself

### Requirement: An agent owner can keep an agent in a git repository (REQ-AGEXP-004)

The system MUST let an agent owner publish the agent's package to a new GitHub repository, stamp the repository on the agent, and push later edits only to that stamped repository. Coordinates MUST be read from the agent, never from the request. Publishing to an existing repository MUST be refused.

#### Scenario: An owner publishes an agent to GitHub
- GIVEN the owner of an agent with a GitHub credential in the credential broker
- WHEN they choose "Keep in git", then "Publish to GitHub", with the repository name "complaint-router-agent"
- THEN the repository holds `agent.json` and the agent page shows the repository link
- @e2e exclude needs a GitHub credential and a real repository; covered by AgentGitServiceTest::testThePublishCreatesTheRepositoryAndStampsItOnTheAgent (the secret-free package is pushed and the repository is stamped on the agent) (phpunit) and tests/agent-git.spec.js 'the repository link is built from the stamp only' (node)

#### Scenario: A push cannot be redirected to another repository
- GIVEN an agent stamped with one repository
- WHEN a request to push names a different owner and repository
- THEN the push goes to the stamped repository or is refused, never to the named one
- @e2e exclude request tampering, covered by PHPUnit

### Requirement: Edits made in git come back into the same agent after a diff (REQ-AGEXP-005)

The system MUST let the owner pull the package from the stamped repository and ref, content-scan it, show a diff of the fields it carries against the current agent, and on confirm save it as a new version of the same agent. A dangerous scan verdict MUST block the pull. Sharing, schedules, credentials and memory MUST NOT change.

#### Scenario: A developer edits the prompt in git and the owner pulls it
- GIVEN an agent kept in git and a commit on `main` that changes its prompt
- WHEN the owner chooses "Pull from git"
- THEN a diff shows the old and new prompt, and after confirming the agent has the new prompt and version history lists the pull as a new version that can be rolled back
- @e2e exclude needs a real repository with a commit; covered by AgentGitServiceTest::testThePullPreviewShowsOnlyTheFieldsThatChanged (the diff) and ::testAConfirmedPullWritesThePackageFieldsAndNothingElse (the new prompt, written through the normal save path that records the version) (phpunit)

#### Scenario: A pulled prompt with an injection is blocked
- GIVEN a commit whose prompt the content scan rates dangerous
- WHEN the owner chooses "Pull from git"
- THEN the pull is refused with the scan reason and the agent is unchanged

@e2e exclude covered by AgentGitServiceTest::testADangerousPromptBlocksThePullAndLeavesTheAgentAlone (phpunit)
