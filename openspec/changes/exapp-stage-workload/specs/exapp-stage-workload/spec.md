## ADDED Requirements

### Requirement: The runner ExApp can run a command over a checked-out ref

The runner ExApp SHALL expose `POST /stage`, which clones `{repo, ref}` into a
throwaway scratch directory, runs a command over the clone, and returns
`{exitCode, output, ref}`. The scratch directory SHALL be removed on every exit
path, success or failure, because it is where the askpass helper lives. The
clone SHALL NOT be shallow: the gates diff against a base, and with no history
`--scope-to-diff` sees an empty change set and reports zero failures —
indistinguishable from a clean run.

#### Scenario: A ref is checked out and a command runs over it

- **GIVEN** a repository and a ref
- **WHEN** a stage is dispatched with an allowlisted command
- **THEN** the command runs inside the clone and its output is returned
- @e2e exclude covered by 'a remote-only branch checks out, and the exit code comes back verbatim' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

#### Scenario: A branch that exists only on the remote still checks out

- **GIVEN** a repository whose default branch is `main`
- **WHEN** a stage asks for `development`
- **THEN** the checkout resolves it as `origin/development` and succeeds
- @e2e exclude covered by 'a remote-only branch checks out, and the exit code comes back verbatim' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

#### Scenario: The scratch tree does not survive a failure

- **GIVEN** a stage whose clone fails
- **WHEN** the stage returns
- **THEN** no scratch directory remains
- @e2e exclude covered by 'the scratch tree is removed after a successful run AND after a failed one' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

### Requirement: The command is an allowlist, checked before the clone

The runner SHALL execute only commands on a configured allowlist, matched
against the first argv token, and SHALL refuse a command that is not on it
BEFORE cloning anything. The caller is a flow — authored data — so a free
command string would make authoring a flow equivalent to remote code execution
inside the ExApp. A refusal after the fetch is a refusal that has already paid
for the attack.

#### Scenario: An unlisted command is refused

- **GIVEN** a stage naming a command that is not on the allowlist
- **WHEN** it is dispatched
- **THEN** it is refused, and nothing is cloned
- @e2e exclude covered by 'the refusal happens BEFORE anything is cloned' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

#### Scenario: Arguments are not part of the match

- **GIVEN** an allowlisted command with flags appended
- **WHEN** it is dispatched
- **THEN** it runs, and the flags are passed through unexamined
- @e2e exclude covered by 'a command must be a non-empty argv array' (isAllowedCommand(['./probe.sh', '--flag'])) (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh) and 'every generated stage gives the recorded result' case 7 (./probe.sh a b runs and prints ARGS=a b) (node test in exapp/llm-runner/test/stage.golden.test.js, run by its test/test.sh)

### Requirement: A forge token never reaches argv or a persistent file

When a stage needs a credential, the runner SHALL take it in the request body,
place it in the child ENVIRONMENT, and give git access to it through
`GIT_ASKPASS`. It SHALL NOT appear on any command line — the process table is
world-readable — and SHALL NOT be written to a file that outlives the run.

#### Scenario: git receives the token through the askpass helper

- **GIVEN** a stage carrying a forge token
- **WHEN** the command inspects its own environment
- **THEN** `GIT_ASKPASS` points at the helper and the token is in the environment
- @e2e exclude covered by 'the forge token reaches git through GIT_ASKPASS and never through argv' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

### Requirement: A private target arrives as a broker-fetched archive, never through a forge token in the ExApp

A stage with `targetArchive: true` SHALL have its target fetched as
`GET /repos/{owner}/{name}/tarball/{ref}` through OpenRegister's credential broker and sent to
the runner as `targetTarball`, so no forge secret reaches the ExApp. The archive has no git
history, so such a stage SHALL NOT push, and a missing archive SHALL refuse the stage.

#### Scenario: A private target is fetched by the broker

- **GIVEN** a stage with `targetArchive: true`, a broker credential and ref `main`
- **WHEN** it is dispatched
- **THEN** the broker is asked for the target's tarball at `main`
- **AND** the runner receives `targetTarball` and runs the command over the extracted tree
- @e2e exclude covered by StageDispatchPayloadGoldenTest::testATargetArchiveIsFetchedThroughTheBrokerAndSent (phpunit) and 'a base64 TARGET archive replaces the clone: the command runs over its tree (task 10b)' (node test in exapp/llm-runner/test/stage.test.js, run by its test/test.sh)

#### Scenario: A pushing stage cannot use an archive

- **GIVEN** a stage with `targetArchive: true` and a `push` declaration
- **WHEN** it is dispatched
- **THEN** it is refused before the broker or the runner is called
- @e2e exclude covered by StageDispatchPayloadGoldenTest::testATargetArchiveThatCannotBeHadRefusesTheStage ('a pushing stage') (phpunit)

#### Scenario: A missing archive is a refusal, not a clone

- **GIVEN** a stage with `targetArchive: true` whose broker fetch returns nothing
- **WHEN** it is dispatched
- **THEN** the stage fails with the reason and the runner is not called
- @e2e exclude covered by StageDispatchPayloadGoldenTest::testATargetArchiveThatCannotBeHadRefusesTheStage ('the broker fetched nothing') (phpunit)

### Requirement: A flow can dispatch a workload as a step

hermiq SHALL contribute `hermiq.workload-step` as an OpenRegister `IFlowNode`
through `RegisterFlowNodesEvent`. The step SHALL run once per item, render
`{{dotted.path}}` placeholders into the repo, the ref AND each argv element, and
place the result under the configured output key (default `stage`). A step
naming no repo, no ref or no command SHALL be refused both at save time and at
execution time, because a flow that is imported or seeded reaches execution
unvalidated.

#### Scenario: The workload node is in the shared palette

- **GIVEN** hermiq and OpenRegister both installed
- **WHEN** OpenRegister builds its flow palette
- **THEN** `hermiq.workload-step` is in it
- @e2e exclude covered by FlowStepValuesTest::testTheListenerRegistersTheFourNodesOnThePaletteEvent (phpunit)

#### Scenario: A placeholder in an argument is rendered

- **GIVEN** a step whose command carries `{{base}}`
- **WHEN** it runs against an item holding a base
- **THEN** the command receives the base, not the placeholder
- @e2e exclude covered by HermiqWorkloadNodeTest::testPlaceholdersAreRenderedInRepoRefAndArguments (phpunit)

#### Scenario: An unconfigured step does not pass items through

- **GIVEN** a seeded flow with a workload step naming no command
- **WHEN** the step executes
- **THEN** the step fails rather than returning the items unchanged
- @e2e exclude covered by HermiqWorkloadNodeTest::testAnUnconfiguredStepFailsInExecuteToo (phpunit)

### Requirement: A command that ran and failed is data, not a step failure

The step SHALL return a non-zero exit code as part of the item, and SHALL throw
only when the workload could not be run at all — an unreachable ExApp, a refused
command, a failed clone, or an answer that is not a stage result. A malformed
answer SHALL NOT be mapped to `exitCode: 0`.

The two are different questions and a flow needs both: hydra's gate runner uses
its exit code as a failure COUNT, so a router is meant to read it; while a
downstream router cannot tell "the gates found nothing" from "the gates never
ran", and both would otherwise look like a clean tick.

#### Scenario: Failing gates are routable

- **GIVEN** a workload whose command exits 18
- **WHEN** the step completes
- **THEN** the item carries exit code 18 and the run continues
- @e2e exclude covered by HermiqWorkloadNodeTest::testNonZeroExitCodeIsDataNotAFailure (phpunit)

#### Scenario: An unreachable ExApp fails the step

- **GIVEN** a workload step whose ExApp is not running
- **WHEN** the step executes
- **THEN** the step fails, so the run's `onError` policy decides
- @e2e exclude covered by HermiqWorkloadNodeTest::testADispatchFailurePropagates (phpunit)

#### Scenario: An answer that is not a stage result is never a pass

- **GIVEN** a runner answering with an error object or non-JSON
- **WHEN** the dispatcher maps it
- **THEN** the step fails rather than reporting exit code 0
- @e2e exclude covered by StageDispatchServiceTest::testAMalformedBodyIsNeverAPass (phpunit)

### Requirement: A workload step is attributable or it does not run

The step SHALL determine an owner from its own `owner` config or the run's
triggering user, and SHALL REFUSE to dispatch when neither yields one. The
result SHALL carry `owner`, and — only when a credential was used —
`credential_owner` and `credential_name`; with no credential both SHALL be null
rather than defaulted to the owner.

Attribution SHALL travel on the result itself rather than beside it, so that a
step fanned out over several repositories attributes each one.

Two reasons, and the second is the security one. hydra's durable record answers
"who ran this, on whose credential" out of `cycles[].owner` and
`stages[].credential_owner`; a stage that cannot say costs the record that
answer permanently, because the run is durable and the missing attribution is
not recoverable afterwards. And an unattributed stage is the shape a credential
misuse takes — a subscription serves its owner and never a pool, so "no owner"
is precisely the state in which none may be selected.

#### Scenario: An unattributable stage is refused before dispatch

- **GIVEN** a step naming no owner, and a run recording none
- **WHEN** the step executes
- **THEN** it is refused, and nothing is dispatched
- @e2e exclude covered by HermiqWorkloadNodeTest::testAnUnattributableStageIsRefused (phpunit)

#### Scenario: The run's owner attributes the stage

- **GIVEN** a step naming no owner and a run triggered by a user
- **WHEN** the step completes
- **THEN** the result carries that user as its owner
- @e2e exclude covered by HermiqWorkloadNodeTest::testTheRunOwnerAttributesTheStage (phpunit)

#### Scenario: A public clone records no credential attribution

- **GIVEN** a step configured with no credential
- **WHEN** the step completes
- **THEN** `credential_owner` and `credential_name` are null
- @e2e exclude covered by HermiqWorkloadNodeTest::testNoCredentialMeansNoCredentialAttribution (phpunit)

#### Scenario: A fan-out attributes every item

- **GIVEN** a step running over several items
- **WHEN** it completes
- **THEN** every item's result carries the attribution
- @e2e exclude covered by HermiqWorkloadNodeTest::testAttributionTravelsWithEachItemsResult (phpunit)
