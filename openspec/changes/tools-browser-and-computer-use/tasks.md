# Tasks: tools-browser-and-computer-use

Kind: code. Size L. Rows `hermiq:dm-browser-use`, `hermiq:dm-computer-use`.

## Implementation tasks

### Task 1: The browser service and its egress
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/browser-use/spec.md#requirement-the-browser-reaches-only-what-the-egress-policy-allows-req-browse-001`
- **files**: `exapp/code-sandbox/src/browser.js`, `exapp/code-sandbox/deploy/docker-compose.yml`, `exapp/code-sandbox/deploy/browser-egress-proxy`, `lib/Controller/EgressAuthorizeController.php` (accept the sandbox's run token)
- **acceptance_criteria**:
  - GIVEN a URL the policy refuses WHEN the browser opens it THEN no connection is made
  - GIVEN a conversation WHEN it ends or idles 10 minutes THEN its browser context is closed
- [x] Implement
- [x] Test (the ExApp tests against a proxy stub; PHPUnit on the decision point)

### Task 2: The browser tools and untrusted snapshots
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/browser-use/spec.md#requirement-pages-reach-the-model-as-untrusted-content-req-browse-002`
- **files**: `lib/Mcp/BrowserToolDescriptors.php`, `lib/Mcp/HermiqToolProvider.php`, `lib/Service/Browser/BrowserClient.php`
- **acceptance_criteria**:
  - GIVEN a page WHEN it is returned THEN it is a snapshot with references, at most 20 KB, between the untrusted markers, after filterInput
- [x] Implement
- [x] Test (PHPUnit with the browser stubbed)

### Task 3: Click, fill and the password refusal
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/browser-use/spec.md#requirement-clicking-and-filling-are-default-denied-approval-gated-under-policy-and-never-type-a-password-req-browse-003`
- **files**: `lib/Mcp/BrowserToolDescriptors.php`, `exapp/code-sandbox/src/browser.js`
- **acceptance_criteria**:
  - GIVEN the descriptors WHEN classified THEN click and fill are destructive with reach external
  - GIVEN a password field WHEN fill is called THEN nothing is typed
- [x] Implement
- [x] Test (PHPUnit on classification; the ExApp tests on the field refusal)

### Task 4: ComputerTarget and its admin screen
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001`
- **files**: `lib/Settings/hermiq_register.json` (ComputerTarget), `lib/Service/ComputerUse/ComputerTargetService.php`, `lib/Controller/Settings/ComputerTargetController.php`, `appinfo/routes.php`, `src/components/settings/ComputerTargets.vue`, `src/modals/ComputerTargetFormModal.vue`
- **acceptance_criteria**:
  - GIVEN an integriq source WHEN an admin takes a test screenshot THEN it goes through CallService and is shown, not stored
  - GIVEN a non-admin WHEN they call the routes THEN they are refused
- [x] Implement (backend: the `ComputerTarget` schema, `ComputerTargetService`, the admin-only `ComputerTargetController` and its routes; the admin settings section `src/components/settings/ComputerTargets.vue` with `src/modals/ComputerTargetFormModal.vue`: list, add, edit, delete, and a test screenshot shown in place and never stored)
- [x] Test (PHPUnit with CallService stubbed; Newman on the admin routes; Playwright under tests/e2e/spec-coverage/)
  - PHPUnit: `ComputerTargetServiceTest`, `ComputerTargetControllerTest`. Newman written: `tests/integration/hermiq-computer-targets.postman_collection.json` (admin list, the name and source refusals, 403 for a user who is not an admin on every route, 404 for an unknown target). Playwright written: `tests/e2e/spec-coverage/tools-browser-and-computer-use.spec.ts` (the admin section, the refusals). The test screenshot needs a registered machine. Newman and Playwright not yet run against a live instance.
  - 2026-11-24: written, runs in nightly (UNBLOCK rule 3); not verified against a live instance here.

### Task 5: The computer tools, the AI feature and the image path
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-computer-use-is-a-high-risk-ai-feature-that-a-grant-alone-cannot-unlock-req-computer-002`
- **files**: `lib/Mcp/ComputerToolDescriptors.php`, `lib/Service/ComputerUse/ComputerUseService.php`, `lib/Repair/SeedAiFeatures.php`, `lib/Service/Engine/ToolLoop.php` (leave out on image-less paths), `lib/Service/Llm/ProviderFactory.php` (image tool results)
- **acceptance_criteria**:
  - GIVEN the feature disabled WHEN a computer tool is called THEN nothing reaches integriq
  - GIVEN an image-less provider path WHEN the catalogue is built THEN the computer tools are absent
- [x] Implement
  - `lib/Mcp/ComputerToolDescriptors.php` (screenshot read-only; click, type and key destructive; all reach external, each names a `target`), listed by `HermiqToolProvider` and routed to `ComputerUseService` (`ComputerUseServiceInterface`). The service refuses every call unless the `computer-use` AI feature is explicitly enabled (seeded in `SeedAiFeatures`: high-risk, disabled), the machine is registered and switched on, and the arguments are well formed; it reaches the machine through `ComputerTargetService::screenshot()` / `act()` (integriq `CallService`, `POST /action`).
  - `ResponseGenerationHandler` drops the computer tools once the driver is known unless it is Anthropic over HTTP (`ComputerToolDescriptors::forDriver()`); `AnthropicMessageFormat` turns a screenshot result into an image block. No OpenAI Responses path exists in hermiq yet. The agent form hint "Computer use needs a model that can read images." is not built.
- [x] Test (PHPUnit on the gate, the catalogue filter and the Anthropic image tool result)
  - `ComputerUseServiceTest`, `ComputerToolDescriptorsTest`, `AnthropicMessageFormatTest::testAScreenshotToolResultIsAnImageBlock`, `ComputerTargetServiceTest::testAnActionPostsItsBodyToTheMachineAndAnswersWithTheNewScreen`; catalogue and seed tests updated.

### Task 6: The approval floor and the run-scoped pre-authorisation
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-every-computer-action-passes-the-approval-gate-req-computer-003`
- **files**: `lib/Service/Engine/FacadeToolInvoker.php`, `lib/Service/ApprovalService.php`, `src/views/ApprovalInbox.vue`
- **acceptance_criteria**:
  - GIVEN a policy that allows computerClick WHEN it is called THEN it still needs approval
  - GIVEN a 15 minute pre-authorisation WHEN it expires or another machine or run is named THEN a new approval is needed
  - GIVEN a screenshot WHEN it is called THEN no approval is created
- [x] Implement
  - Done: the floor. `FacadeToolInvoker::classifyTool()` returns `confirm` for click, type and key whatever the policy says (a `deny` still refuses), and an owner's `#noapproval` waiver never answers them (`waivable()`). A screenshot creates no approval.
  - Done: the 15 minute run-scoped pre-authorisation per machine. Approving a computer action with `scope: machine-run` (`ApprovalController::approve()`) records a `computer-run` Approval decided by the reviewer with `expiresAt` fifteen minutes on (`ApprovalService::preauthoriseComputerRun()`; Approval declares `runId` and `expiresAt`, schema 0.9.0). The invoker takes the run id (`ToolLoop::buildFunctionInfos(runId:)`: the run token's id on the governed transport, `conversation:<id>` in chat, where a held action ends the turn and the next turn retries it) and lets a click, typing or key action through under `computerRunPreAuthorisation()` while it lasts for that run and machine, as `invoked_under_preauthorisation` with its approval id on the step; another run, another machine or a moment past its end asks anew. A toolcall approval of a computer action records its run.
  - Done: the approval card in `src/views/ApprovalInbox.vue` names the machine and the action with its point, offers "Approve for 15 minutes", and on "Show the screen" reads the machine's screen now through `GET /api/approvals/{id}/screenshot` (reviewer of a pending computer action only, through the computer-use gate, never stored) with the point marked.
- [x] Test (PHPUnit with a fake clock; Playwright under tests/e2e/spec-coverage/ on the approval card)
  - PHPUnit on the floor done: `FacadeToolInvokerComputerTest` (no policy, auto, waiver, deny, screenshot, pre-authorised machine, run on the request). Fake clock: `ApprovalServiceComputerRunTest` (fifteen minutes, sixteen minutes later a new approval, another run or machine, unsigned or denied records). `ApprovalControllerTest` on the scope and the reviewer's screen; Vitest `approval-inbox-rows.spec.js` on the card. Playwright needs a live instance and was not run.
  - Playwright written: the held-click card in `tests/e2e/spec-coverage/tools-browser-and-computer-use.spec.ts` (machine, "Click at 412, 230", "Approve for 15 minutes"), on a seeded pending approval. Not yet run against a live instance.
  - 2026-11-24: written, runs in nightly (UNBLOCK rule 3); not verified against a live instance here.

### Task 7: The run record for browser and computer actions
- **spec_ref**: `openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004`
- **files**: `lib/Service/Engine/FacadeToolInvoker.php` (trace extra), `src/views/Runs.vue`
- **acceptance_criteria**:
  - GIVEN a computer action WHEN it is traced THEN machine, action, coordinates, redacted text and approval id are kept and a screenshot is a hash and size
- [x] Implement
  - Done: `ComputerActionRecord` builds the trace extra (`computer`: target, action, x/y, redacted text, keys, approvalId, screenshot sha256 and bytes), added by `FacadeToolInvoker::traceExtraFor()` with the approval id threaded through `FacadeCall`; the streamed tool result carries the hash instead of the image (`ToolCallReporter`).
  - Done: the run list row carries `computerActions` (machine, action, point, redacted text or keys, approval id, screenshot hash and size; nothing else of the step, and only on a run that used a computer) read from the run's recorded steps (`AnalyticsService`), and `src/views/Runs.vue` lists them under the run's summary: "Clicked at 412, 230 on Werkplek 03", its approval, and "Screen <hash>, <bytes> bytes, not kept". Covered by `AnalyticsServiceTest::testARunRowListsItsComputerActions` and Vitest `runs-table-rows.spec.js`.
- [x] Test (PHPUnit on the trace extra)
  - `ComputerActionRecordTest`, `FacadeToolInvokerComputerTest` (approval id and coordinates on the step, no image in the trace or the stream).

## Verification
- [x] `openspec validate tools-browser-and-computer-use --type change --strict` passes
  - 2026-11-21: valid under `@fission-ai/openspec@1.2.0`, the version hydra's apply loop pins.
- [x] PHPUnit, the ExApp tests, Newman and Playwright run once before push, exit codes read
  - 2026-11-29, sandbox rig (Nextcloud 34 on PostgreSQL 16, OpenRegister main 2.2.0-dev.66, hermiq development): PHPUnit on the change's 17 test classes all OK, exit 0; the code-sandbox ExApp suite (`browser.test.js`, `installer.test.js`, `installerServer.test.js`, `installedTool.test.js`, `run.test.js`, `server.test.js`, `deploy.posture.test.js`) in the image built from `exapp/code-sandbox/Dockerfile`, run with the README posture (`--network none`, read-only root, the tmpfs mounts, SETUID/SETGID only, as the server uid): 63 pass, 0 fail, exit 0; Newman `tests/integration/hermiq-computer-targets.postman_collection.json` 10 requests, 13/13 assertions, exit 0; Playwright `tests/e2e/spec-coverage/tools-browser-and-computer-use.spec.ts` 4 passed, exit 0, after one spec fix in this PR (the non-admin request context sends its credentials up front, `send: 'always'`: OCS answers 401 without a Basic challenge, so the user was anonymous and the identity check read `undefined`). The live browser session and the Windows click below stay open.
- [x] One live browser session against a public test form
  - 2026-12-06 (live-2, sandbox Nextcloud 34.0.6 on PostgreSQL 16, php -S; OpenRegister main 2.2.0-dev.72, hermiq development 3bee13f plus this PR): the code-sandbox app registered as a manual-install AppAPI app, its browser service (headless Chromium 158, as an unprivileged user) behind the browser egress proxy asking Hermiq's egress PDP, `httpbin.org` on the web research allowlist. An agent granted only the four browser tools, driven through the governed MCP transport (`POST /api/mcp/run` with a run token for the agent, admin and a conversation): `browserOpen https://httpbin.org/forms/post` answered the snapshot inside the untrusted-content fence (16 element references); every `browserFill` and `browserClick` was held as `approval_required` and ran after the reviewer approved it in the approval API; filling name, e-mail and instructions, choosing Medium and Onion and clicking "Submit order" landed on `https://httpbin.org/post`, which echoed `custname: Fenna de Vries`, `custemail: fenna@example.org`, `size: medium`, `topping: onion`, `comments: Bel aan bij de achterdeur`. `browserOpen https://example.com/` was refused `not_allowlisted`; the proxy log shows ALLOW only for httpbin.org:443.
  - Found live and fixed here: on the governed MCP transport every browser call answered `no_conversation` ("The browser is available inside an agent conversation only"), because `McpRunController::handleToolCall()` built the invoker without the token's conversation; deep research on that transport had the same gap. It now passes the token's `conversationId` (unit `McpRunControllerDispatchPathsTest::testTheInvokerIsBuiltForTheTokensConversation`; `testATokenWithoutAProjectBuildsNoProjectKey` pinned the empty conversation by position instead of the project key and now checks the project key).
- [ ] One approved click on a test Windows machine through an integriq source
  - Blocked: needs a test Windows machine behind an integriq source (BLOCKED-EXTERNAL).
