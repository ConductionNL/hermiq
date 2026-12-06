# Tasks: tools-code-sandbox

Kind: code. Size L. Rows `hermiq:tl-code-exec`, `hermiq:fl-code-step`, `hermiq:dm-sandbox-choice`.

## Implementation tasks

### Task 1: The code sandbox ExApp
- **spec_ref**: `openspec/specs/code-sandbox/spec.md#requirement-the-sandbox-runs-code-without-network-without-data-mounts-and-within-limits-req-sandbox-001`
- **files**: `exapp/code-sandbox/Dockerfile`, `exapp/code-sandbox/appinfo/info.xml`, `exapp/code-sandbox/src/server.js`, `exapp/code-sandbox/src/run.js`, `exapp/code-sandbox/deploy/docker-compose.yml`, `exapp/code-sandbox/README.md`, `exapp/code-sandbox/test/`
- **acceptance_criteria**:
  - GIVEN code that opens a socket WHEN it runs THEN it fails and nothing leaves the container
  - GIVEN an endless loop, a memory hog or a fork bomb WHEN it runs THEN the matching limit stops it
  - GIVEN any run WHEN it ends THEN its work directory is gone
- [x] Implement
  - `exapp/code-sandbox/`: `POST /run` behind the AppAPI shared secret, a fresh work directory per run in the `/work` tmpfs removed afterwards, a separate runner uid, `prlimit` caps (address space for Python, heap for Node, 64 processes, 10 MB files), the process group killed at the wall time, 64 KB per output stream, no server environment passed on; Dockerfile with pinned numpy/pandas/python-dateutil, `deploy/docker-compose.yml` with only an internal network, no volumes, read-only root and dropped capabilities.
- [x] Test (the ExApp's own test suite, including the network and limit cases)
  - `npm test` in exapp/code-sandbox: 20 pass (run, server, deploy posture). The network case runs only inside the container (`SANDBOX_IN_CONTAINER=1`), and the per-run process cap only binds the non-root runner uid; both wait on a run of the suite in the built image.
  - 2026-11-25: the suite run in the built image with the compose posture (README, Tests): 63 pass, 0 fail, 0 skipped, the network case included. That run found two faults, both fixed here: a folder the program made stayed behind after the run (the server uid cannot unlink inside a runner-owned folder; `removeRunDir()` now deletes as the runner uid first), and `/layers` was mounted noexec, because Docker mounts a tmpfs noexec unless `exec` is given, so no installed tool could start (`exec` added in `deploy/docker-compose.yml`, asserted by the posture test). New test: `a folder the program made and closed is gone after the run` (fails without the fix).

### Task 2: Dispatch and the backend choice
- **spec_ref**: `openspec/specs/code-sandbox/spec.md#requirement-the-admin-chooses-where-code-runs-req-sandbox-004`
- **files**: `lib/Service/CodeSandbox/CodeSandboxClient.php`, `lib/Service/CodeSandbox/CodeSandboxSettings.php`, `lib/Controller/Settings/CodeSandboxSettingsController.php`, `appinfo/routes.php`
- **acceptance_criteria**:
  - GIVEN backend exapp WHEN a run is dispatched THEN it goes through AppAPI to hermiq-code-sandbox
  - GIVEN backend hosted WHEN a run is dispatched THEN it goes through integriq's CallService on the chosen source and nowhere else
- [x] Implement
  - Done: `CodeSandboxSettings` (backend `exapp` default or `hosted` with a source; any doubtful stored value reads as `exapp`; reach `self` / `external`) and `CodeSandboxClient` (the `exapp` path through AppAPI `POST /run` with clamped limits; "No code sandbox is installed on this instance." when AppAPI or the ExApp is absent). `CodeSandboxSettingsController` (admin only) reads the choice with whether it can take runs and saves it, refusing an unknown backend or a hosted one without its source with 422; routes `GET`/`PATCH /api/settings/code-sandbox`, documented in `openapi.json`; `CodeSandboxSettingsControllerTest`. `HostedSandboxDispatch` sends a hosted run to the chosen integriq source's `/run` through integriq's CallService only, with bodies kept out of integriq's call log; without integriq or that source a hosted choice refuses the run and sends nothing. `POST /api/settings/code-sandbox/test` runs `print(1 + 1)`.
- [x] Test (PHPUnit with AppAPI and CallService stubbed; Newman on the admin settings routes)
  - PHPUnit done (`CodeSandboxClientTest`, `HostedSandboxDispatchTest`, `CodeSandboxSettingsControllerTest`); Newman needs a live instance.
  - 2026-11-24: Newman folder "Code sandbox settings" in `tests/integration/hermiq.postman_collection.json` written, runs in nightly (UNBLOCK rule 3): an unknown backend, hosted without a source and an unknown install manager answer 422; hosted with a source is stored and read back; "Run a test" on a missing source answers 503; back on the ExApp the test passes `print(1 + 1)` when it is installed (else 503); a member who is not an admin is refused; the choice is put back. Not verified against a live instance here.

### Task 3: The runCode tool and its AI feature gate
- **spec_ref**: `openspec/specs/code-sandbox/spec.md#requirement-an-agent-runs-code-only-with-a-grant-and-an-enabled-ai-feature-req-sandbox-002`
- **files**: `lib/Mcp/CodeSandboxToolDescriptors.php`, `lib/Mcp/HermiqToolProvider.php`, `lib/Service/CodeSandbox/RunCodeTool.php`, `lib/Repair/SeedAiFeatures.php`
- **acceptance_criteria**:
  - GIVEN the feature disabled WHEN runCode is called THEN nothing is dispatched and the stated message is returned
  - GIVEN each backend and a files argument WHEN the catalogue is built THEN the reach is self, external or at least user as specified
- [x] Implement
  - `CodeSandboxToolDescriptors` (`hermiq.runCode`, `scope: create`, reach `self` or `external` from the setting, `reachWithArguments.files` at least `user`), `RunCodeTool` (the `agent-code-execution` gate before anything is read or sent, files read from the acting user's own folder, the client's refusals as envelopes), routed from `HermiqToolProvider`; `agent-code-execution` seeded high-risk and disabled.
- [x] Test (PHPUnit on the descriptor, the gate and the files read)

### Task 4: The code-step flow node
- **spec_ref**: `openspec/specs/code-sandbox/spec.md#requirement-a-flow-can-run-a-code-step-over-each-item-req-sandbox-003`
- **files**: `lib/Flow/HermiqCodeStepNode.php`, `lib/Flow/HermiqFlowNodeListener.php`
- **acceptance_criteria**:
  - GIVEN an item and code that prints JSON WHEN the node runs THEN the item is replaced
  - GIVEN code that fails WHEN the node runs THEN the item is failed with the stderr tail
  - GIVEN no sandbox WHEN the palette is built THEN the node is absent
- [x] Implement
  - `HermiqCodeStepNode` (item JSON on stdin, the printed JSON object replaces it, a failing, timed-out or unprintable run keeps the item with an `error` and the stderr tail, 1 to 30 seconds, the same AI feature gate, absent from the palette while no sandbox can take runs), registered last by `HermiqFlowNodeListener`.
- [x] Test (PHPUnit with the client stubbed; a live flow run with the ExApp)
  - PHPUnit done (`HermiqCodeStepNodeTest`); the live flow run waits on the ExApp (Task 1).
  - 6 Dec 2026, live flow run (live lane live-2; sandbox Nextcloud 34.0.6, PostgreSQL 16, OpenRegister main, hermiq development, AppAPI 34.0.0; `exapp/code-sandbox` served by `node src/server.js` and registered as ExApp `hermiq-code-sandbox` on a manual-install daemon): a manual flow `start -> hermiq.code-step` (python, statistics over a list, prints JSON) completed in 173 ms, the item became `{mean: 3.875, max: 9, input: []}`, the ExApp logged `/run 200 in 49 ms`. FOUND by this run: the step first failed with 'Running code must be enabled as an AI feature' although `agent-code-execution` was enabled, because `RunCodeTool::featureEnabled()` read an `enabled` field the AiFeature schema does not have (it carries `lifecycle`); the same read made computer use and image generation impossible to switch on. Fixed in this PR (all three read `lifecycle === 'enabled'`, tests updated; 119 unit tests green). Not covered here: the container posture (no network, uid split), which only holds in the image.

### Task 5: The admin section and the run record
- **spec_ref**: `openspec/specs/code-sandbox/spec.md#requirement-every-code-run-is-on-the-run-record-redacted-and-capped-req-sandbox-005`
- **files**: `src/components/settings/CodeSandboxSettings.vue`, `src/views/AdminRoot.vue`, `lib/Service/Engine/FacadeToolInvoker.php` (trace extra), `l10n/en.json`, `l10n/nl.json`
- **acceptance_criteria**:
  - GIVEN an admin WHEN they run the test THEN the result and the live backend are shown
  - GIVEN a runCode call WHEN it is traced THEN code, limits and exit code are kept and each output is cut to 4 KB and redacted
- [x] Implement
  - `CodeSandboxSettings.vue` in Admin settings (own or hosted with its integriq source, the live backend, "Run a test" through `POST /api/settings/code-sandbox/test`, which runs `print(1 + 1)`), `CodeRunTrace` (the `codeRun` trace extra from `FacadeToolInvoker`: code, language, limits, exit code, duration, `timedOut`, stdout and stderr cut to 4 KB and redacted, e-mail addresses masked, outputs withheld without a redaction service), en/nl strings.
- [x] Test (PHPUnit on the trace extra; Playwright under tests/e2e/spec-coverage/ on the admin section)
  - PHPUnit (`CodeRunTraceTest`, the invoker's trace step, the test route) and vitest (`code-sandbox-settings.spec.js`) done; the Playwright run needs a live instance.
  - 2026-11-21: `tests/e2e/spec-coverage/code-sandbox.spec.ts` written for the admin section (the hosted choice saved for real and put back, "Run a test" answered by page.route); not run here, it needs a running Nextcloud. Open: the auditor scenario has no screen yet, nothing renders the `codeRun` trace extra on the Runs page.
  - 2026-11-27: the auditor scenario has its screen: `CodeRunRows` puts each step's `codeRun` on the run row as `codeRuns` (scalars only, limits narrowed to wall clock and memory), and the Runs page shows the language, how it ended, the code, and each recorded output with its 4 KB cut, or that the output was withheld. Tests: `CodeRunRowsTest`, `AnalyticsServiceTest::testARunRowListsItsCodeRuns`, vitest `code-runs.spec.js` and `runs-table-rows.spec.js`; the Playwright case `an-auditor-reads-what-ran` is in `code-sandbox.spec.ts`, not run here (needs a running Nextcloud), so this line stays open.
  - 2026-11-29: run live on a sandbox rig (Nextcloud 34, PostgreSQL 16, OpenRegister main, hermiq development): `npx playwright test tests/e2e/spec-coverage/code-sandbox.spec.ts` 4 passed, exit 0 (the hosted choice saved and put back, a hosted choice without a source refused, a failed test reported with the own sandbox reading as this server, and `an-auditor-reads-what-ran` on the Runs page).

## Verification
- [x] `openspec validate tools-code-sandbox --type change --strict` passes
  - 2026-11-21: valid under `@fission-ai/openspec@1.2.0`, the version hydra's apply loop pins.
- [x] PHPUnit, the ExApp tests, Newman and Playwright run once before push, exit codes read
  - 2026-11-29, sandbox rig (Nextcloud 34 on PostgreSQL 16, OpenRegister main 2.2.0-dev.66, hermiq development): PHPUnit on the change's 13 test classes (`CodeSandboxClientTest`, `HostedSandboxDispatchTest`, `CodeSandboxSettingsTest`, `CodeSandboxSettingsControllerTest`, `HermiqCodeStepNodeTest`, `RunCodeToolTest`, `CodeRunTraceTest`, `CodeRunRowsTest`, `CodeSandboxToolDescriptorsTest`, `FacadeToolInvokerTest`, `HermiqToolProviderTest`, `FlowStepValuesTest`, `AnalyticsServiceTest`) all OK, exit 0; the ExApp suite in the image built from `exapp/code-sandbox/Dockerfile`, run with the README posture (`--network none`, read-only root, the three tmpfs mounts, SETUID/SETGID only, as the server uid): 63 pass, 0 fail, 0 skipped, exit 0; Newman folder "Code sandbox settings" 14/14 assertions, exit 0; Playwright `tests/e2e/spec-coverage/code-sandbox.spec.ts` 4 passed, exit 0. The live chat turn below stays open.
- [x] One live chat turn in which an agent runs a calculation in the installed sandbox, with the network test from Task 1 repeated on that host
  - 2026-12-06, live-2 (sandbox Nextcloud 34.0.6, PostgreSQL 16, OpenRegister main 2.2.0-dev.72, hermiq development, AppAPI with a manual-install daemon). The sandbox ran as a container built from `exapp/code-sandbox` (Python 3.12, numpy 2.1.3, pandas 2.2.3) with the compose posture: only an `internal` Docker network, read-only root, all capabilities dropped but SETUID/SETGID, no-new-privileges, pids 256, 3 GB, the three tmpfs mounts; registered as ExApp `hermiq-code-sandbox`. Model: Qwen2.5-7B-Instruct (Q4_K_M) served locally as an OpenAI-compatible endpoint (provider `openai-compatible`, keyless, own network). Agent with only `hermiq.runCode` granted, AI feature `agent-code-execution` acknowledged and enabled.
  - Chat turn (`POST /api/chat/send`, Dutch question: mean and population standard deviation of 12, 7, 3, 21, 9, 14 to 4 decimals): one `hermiq_runCode` step, Python with numpy, exit 0, stdout `11.0 5.6862`, trace extra `codeRun` recorded with limits 30 s / 512 MB; the ExApp logged `/run 200 in 110 ms`; the answer named 11.0000 and 5.6862 (both correct), provenance `openai-compatible` / `qwen2.5-7b-instruct`, 55.7 s on CPU.
  - Network test on that host: the ExApp suite run inside the running container as the server uid: `code cannot reach the internet` ok, 54 of 55 pass; the one failure is `deploy.posture.test.js`, which reads `deploy/docker-compose.yml` that the image does not copy (9/9 pass from the checkout). By hand as the runner uid: `urlopen` fails with a name-resolution error and a raw socket to 1.1.1.1:443 with `Network is unreachable`.
  - Found on the way: the seeded default model policy did not list `openai-compatible` (or `anthropic`), so the first turn was refused; fixed in hermiq#2222. A 3B model wrote broken code and then made up a result; the trace showed it (exit 1, stderr kept), which is what the run record is for.
