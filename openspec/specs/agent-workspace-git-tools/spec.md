# agent-workspace-git-tools Specification

**Status**: implemented (the live end-to-end milestone is not yet run)

**Scope**: hermiq

**OpenSpec changes:** `hermiq-runner-git-capability`, archived 2026-09-30: the read surface
(#1024), the in-workspace writes with the run-scoped pre-authorisation (part 2), and the
argument-scoped push, forge credential, forge egress rule and write audit (part 3).

## Purpose
Hermiq's governed CLI runner is inference-only: every built-in that could touch a shell, the
filesystem or the network is denied, the working directory is a throwaway scratch, and the only
route out is a proxy that asks Hermiq's PDP per CONNECT. This capability defines how a
**code-editing** turn becomes possible under that posture **without relaxing the denylist by a
single entry** — as a closed set of individually-grantable MCP tools over a bounded, run-scoped
workspace that lives on the governed side, with the forge credential held server-side and every
write attributed to a real person.

It is specified as a **contract with two consumers**: Hermiq's `llm-runner` and Hydra's builder
(`hydra-exec-personal-cli-runner`, merged — its `## Investigation` section is the binding input,
and the product owner resolved on 2026-07-27 that the toolset is shared from day one). Related:
ADR-005 (security), ADR-031 (declarative-vs-imperative — see design.md for the exception
argument), `cli-runner-governed-mcp-and-egress` (the governed MCP endpoint, run token and PDP this
builds on) and `hydra-console-agent-leaves` (the argument-scoped grant grammar this reuses).

## Requirements

### Requirement: Workspace and git capability is exposed only as a closed, named MCP tool surface
The system MUST expose workspace and git capability to an agent exclusively as named MCP tools with
typed arguments, and MUST NOT expose any tool that accepts a free-form command string, a
subcommand name, a git refspec, or a remote URL.

The surface MUST be closed: repository inspection (status, diff, log), workspace file access
(list, read, write, delete, apply patch), local history (create branch, checkout branch, commit),
workspace materialisation (open), and exactly one repo-effecting operation (push). Operations that
rewrite history the run did not create — merge, rebase, cherry-pick, reset, revert — and
operations that cannot be described by a grant — force push, ref deletion, tag push, remote
mutation — MUST NOT be part of the surface, so they remain unreachable even by a granted caller.

Forge operations other than push (pull-request creation, label writes, comments, merges) MUST NOT
be part of this surface; they remain with the flow and orchestrator layer.

All tools MUST be served through the existing governed MCP dispatch path, so that classification,
grant resolution, the approval gate and redaction apply to every call. The system MUST NOT
introduce a second tool-execution path or side channel for workspace access.

@e2e exclude the governed MCP tool surface of the llm-runner has no screen, a browser cannot call it; covered by PHPUnit in tests/Unit/Service/Workspace/WorkspaceToolsetReadTest.php, tests/Unit/Service/Workspace/ForgeLocatorTest.php and tests/Unit/Mcp/HermiqToolProviderWorkspaceRoutingTest.php

#### Scenario: A free-form command tool is not offered
@e2e exclude covered by tests/Unit/Mcp/WorkspaceToolSurfaceClosedTest.php (phpunit): no workspace tool takes a command, subcommand, refspec, remote, URL or force argument, and none is a force push, ref deletion or history rewrite; breaking the check by naming a commit argument `command` turns it red

- GIVEN an agent granted every tool in the workspace surface
- WHEN the agent enumerates its tools
- THEN no tool accepting a command string, a subcommand argument, a refspec or a remote URL is present
- AND there is no tool by which the agent can express a force push, a ref deletion or a history rewrite

#### Scenario: The repository is named by slug, never by URL
@e2e exclude covered by tests/Unit/Service/Workspace/ForgeLocatorTest.php::testAnythingButASlugIsRefused and ::testTheCloneUrlUsesTheConfiguredBase (phpunit): a URL, a path, a traversal or a .git suffix is refused as a repository, and the clone URL is built from the configured forge base plus the slug; with the pattern check disabled the first one fails

- GIVEN a tool that materialises or pushes a repository
- WHEN the agent supplies the repository argument
- THEN the argument MUST be a forge-relative repository slug
- AND the forge host MUST be resolved server-side from configuration, never from the argument

#### Scenario: Workspace tools dispatch through the single governed path
@e2e exclude agent tool dispatch inside the run, no screen; covered by tests/Unit/Service/Workspace/WorkspaceToolsGovernedDispatchTest.php::testAWorkspaceToolMeetsTheSameGatesAsAnyOtherTool (a workspace write tool is refused under the organisation's deny, held for approval under confirm, and dispatched to the facade only when neither gate applies) (phpunit). Redaction of the result is not asserted there
- GIVEN a workspace tool invocation arriving over the governed MCP endpoint
- WHEN the invocation is dispatched
- THEN it MUST pass through the same invoker used by every other governed tool
- AND classification, grant resolution, the approval gate and redaction MUST all apply
- AND no alternative route to the workspace MUST exist

### Requirement: The CLI built-in denylist is never relaxed to provide code-editing capability
The system MUST NOT remove any entry from the runner's disallowed built-in tool list in order to
grant filesystem, shell or network capability, and MUST NOT rely on the completeness of that list
as a security boundary.

The denylist is a denylist: a newly-shipped CLI built-in arrives un-denied. The boundary is
therefore the container itself — nothing worth reading inside it and no route out except the
policed proxy — and this capability MUST preserve that property rather than consume it.

Re-enabling a shell or a native file read MUST be treated as credential exfiltration, not merely
as a wider tool surface: the runner injects the resolved provider credential into the CLI child's
environment, and injects the per-run bearer token into the same environment inside the proxy URL's
userinfo, so any capability that can read that process's environment can read both secrets.

The tool-search built-in MUST remain un-denied. It is how the CLI loads deferred MCP tools;
denying it makes every governed tool silently unreachable, with the tool listing still serving
them and the model still reporting that it has none.

@e2e exclude the CLI child's disallowed built-in list lives in the llm-runner ExApp container, no page shows or edits it; covered by exapp/llm-runner/test/denylist-integrity.test.js

#### Scenario: The denylist is unchanged by this capability
@e2e exclude covered by exapp/llm-runner/test/denylist-integrity.test.js > 'every shell and filesystem built-in stays denied' (node): the test reads the denylist from the argv a governed turn builds, so an edited list or one no longer passed fails it

- GIVEN the runner's disallowed built-in tool list before this capability exists
- WHEN the capability is delivered
- THEN the list MUST contain the same entries, including the shell and filesystem built-ins
- AND no entry MUST be removed to let the model reach the workspace directly

#### Scenario: A shell built-in would expose both live secrets
@e2e exclude covered by exapp/llm-runner/test/denylist-integrity.test.js > 'every shell and filesystem built-in stays denied' (node): Bash, BashOutput, KillShell and the file and web built-ins must stay on the denylist, so re-enabling one fails the test and the proposer has to change it and give the grounds in review
@e2e exclude partly covered by exapp/llm-runner/test/denylist-integrity.test.js > 'every shell and filesystem built-in stays denied' (node): Bash, BashOutput, KillShell and the file and web built-ins stay on the denylist a governed turn builds, so re-enabling one fails the test. That the refusal is recorded with its grounds is not asserted.

- GIVEN a governed run whose CLI child holds the provider credential and the per-run proxy URL in its environment
- WHEN a shell or environment-reading built-in is proposed for re-enablement
- THEN the proposal MUST be refused
- AND the refusal MUST be recorded on the grounds that the model would gain the personal subscription credential and the run's bearer token

#### Scenario: Tool search stays available
@e2e exclude covered by exapp/llm-runner/test/denylist-integrity.test.js > 'tool search stays available, or the governed tools become unreachable' (node): the argv a governed turn builds does not deny ToolSearch; adding it to the denylist fails the test. The carve-out is documented in exapp/llm-runner/src/providers.js at the denylist
@e2e exclude covered by exapp/llm-runner/test/denylist-integrity.test.js > 'tool search stays available, or the governed tools become unreachable' (node): the denylist a governed turn builds does not contain ToolSearch; adding it turns the test red. That its carve-out is documented at the point of edit is not asserted.

- GIVEN the disallowed built-in tool list
- WHEN it is reviewed or edited for any reason
- THEN the tool-search built-in MUST remain absent from it
- AND its carve-out MUST be documented at the point of edit

### Requirement: Each run gets a bounded workspace on the governed side that the model cannot address by path
The system MUST materialise a workspace whose key is derived from the run token and never from a
caller-supplied argument, and MUST place that workspace outside the container in which the model's
CLI runs.

The runner's per-call scratch directory, and its `HOME` and `TMPDIR`, MUST continue to point at a
throwaway location that is removed on every exit path; the workspace MUST NOT be that location and
MUST NOT be reachable as it. The runner therefore remains stateless per call.

The system MUST NOT return a filesystem path to the model. Workspace materialisation MUST return
an opaque workspace identifier together with the resolved repository, ref and head commit, and all
subsequent tools MUST accept workspace-relative paths only.

The workspace MUST be bounded by a size and file-count budget, and its lifetime MUST be bound to
the run token. A tool other than workspace materialisation that is called before a workspace
exists for the run MUST be refused.

@e2e exclude a per-run server-side workspace addressed over the MCP endpoint, no screen; covered by PHPUnit in tests/Unit/Service/Workspace/ServerSideWorkspaceProviderTest.php, WorkspaceRunScopeTest.php and tests/Unit/Controller/McpRunControllerWorkspaceScopeTest.php

#### Scenario: One run cannot address another run's workspace
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetReadTest.php::testOneRunCannotAddressAnotherRunsWorkspace (phpunit): run a names run b's workspace id and is refused with workspace_mismatch, and its own open serves its own tree
@e2e exclude partly covered by tests/Unit/Service/Workspace/ServerSideWorkspaceProviderTest.php::testTwoRunsGetTwoWorkspacesAndTheIdIsNotTheRunId and tests/Unit/Controller/McpRunControllerWorkspaceScopeTest.php::testTheDispatchRunsInsideTheTokensRunAndLeavesItAfterwards (phpunit): two runs get two distinct workspace roots and the dispatch enters the scope of the caller's own token. A call that supplies the other run's workspace identifier and is refused is not tested.

- GIVEN two concurrent runs each holding their own run token
- WHEN one run supplies a workspace identifier belonging to the other
- THEN the invocation MUST be refused
- AND the workspace served MUST be the one derived from the caller's own token

#### Scenario: The model never learns a filesystem path
@e2e exclude covered by tests/Unit/Service/Workspace/ServerSideWorkspaceProviderTest.php::testOpenReturnsAnOpaqueIdRepositoryRefAndHeadButNoPath and ::testAFailedCloneLeavesNothingAndSaysNoPath (phpunit): a real clone answers exactly workspaceId, repository, ref, headSha and fileCount, the id is a uuid with no slash, and neither the result nor a failed clone's message contains the base directory
- GIVEN a successful workspace materialisation
- WHEN the result is returned to the model
- THEN the result MUST contain an opaque identifier, the repository, the ref and the head commit
- AND the result MUST NOT contain any filesystem path

#### Scenario: The runner stays stateless per call
@e2e exclude covered by exapp/llm-runner/test/runner.scratch-home.test.js > 'the scratch is removed after a turn that succeeds, one that fails and one that times out' (node): a stub CLI writes a file into its home on each path and no scratch directory survives the turn; with cleanup() a no-op it fails. The spawn-golden test covers the output-overflow, stderr and garbage exits
@e2e exclude covered by exapp/llm-runner/test/runner.env.test.js > 'the scratch directory is gone after a turn that succeeds and after one that fails' (node): the scratch directory the child ran in does not exist after a good turn or after a failing one. The timeout, overflow, spawn-failure and parse-failure exits are not each tested.

- GIVEN a governed turn that used the workspace
- WHEN the CLI child exits by any path, including timeout, output overflow, spawn failure or parse failure
- THEN the container-side scratch directory MUST be removed
- AND no part of the workspace MUST remain inside the container

#### Scenario: A tool call before materialisation is refused
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetAbsentTest.php::testAFileOrGitToolBeforeMaterialisationAnswersWorkspaceAbsent (phpunit): a status and a read call on a run with no workspace answer the stable code workspace_absent, and the git runner is never called; the test fails when the toolset stops passing the code on; the provider side is covered by ServerSideWorkspaceProviderTest::testAToolBeforeOpenIsRefusedAsAbsent, which also asserts no workspace directory was created
- GIVEN a run for which no workspace has been materialised
- WHEN the agent calls a file or git tool
- THEN the call MUST be refused with a stable error code indicating the workspace is absent
- AND no filesystem operation MUST be performed

### Requirement: Every path argument is confined to the workspace after symlink resolution
The system MUST reject any path argument that is absolute or that contains a parent-directory
traversal segment, and MUST additionally resolve every path argument through its symbolic links
before testing containment, rejecting any path whose resolved target lies outside the workspace
root.

Lexical containment checking alone MUST NOT be treated as sufficient: a workspace-relative path
that resolves through a symbolic link to a location outside the root MUST be refused.

A patch-application tool MUST validate every target path in the patch against these rules before
applying any part of it, and MUST refuse the patch in whole when any target fails. A partially
applied patch MUST NOT be a possible outcome.

@e2e exclude path confinement on MCP tool arguments, no screen takes a path; covered by PHPUnit in tests/Unit/Service/Workspace/WorkspacePathGuardTest.php

#### Scenario: A traversal path is refused
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testATraversalPathIsRefusedBeforeAnyFilesystemOperation (phpunit, one case per traversal form: the path-outside-workspace error code, before any filesystem operation)

- GIVEN an agent holding a file-write grant
- WHEN it supplies a path containing a parent-directory traversal segment
- THEN the call MUST be refused with a stable error code indicating the path is outside the workspace
- AND no file MUST be created, modified or read

#### Scenario: A symlink escape is refused
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testASymlinkEscapeIsRefusedAfterResolutionNotOnItsLexicalForm and ::testALinkInsideTheWorkspaceStillResolves (phpunit: refused after resolution, a link that stays inside still resolves)

- GIVEN a workspace containing a symbolic link whose target is outside the workspace root
- WHEN the agent supplies a workspace-relative path that resolves through that link
- THEN the call MUST be refused after symlink resolution
- AND the refusal MUST NOT depend on the lexical form of the supplied path

#### Scenario: A patch touching a refused path is rejected whole
@e2e exclude partly covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testAPatchTouchingARefusedPathIsRejectedWhole (phpunit: a patch with one good hunk and one .git/hooks target is rejected with the path-forbidden error code and the good target is unchanged). The scenario's refused target is one outside the workspace root; the test uses the metadata directory, and a patch with an outside target is not tested.

- GIVEN a patch whose hunks target several files, one of which resolves outside the workspace
- WHEN the patch is applied
- THEN the whole patch MUST be rejected
- AND no hunk from that patch MUST be present in the workspace afterwards

### Requirement: The repository metadata directory is never writable through a governed tool
The system MUST refuse any write-shaped operation whose target resolves under the repository
metadata directory, independently of and in addition to the workspace containment check.

This includes hooks, configuration, and any other file beneath that directory. A write there
converts a file-write capability into command execution, because the written content is executed
by the next git operation — which the model invokes through a governed tool, running with the tool
implementation's privileges and the resolved forge credential in scope.

The system MUST NOT implement this as an allowlist of permitted metadata files: the set of
configuration keys that cause a command to be executed grows with the version control system, so
an allowlist would reproduce the denylist weakness this capability exists to avoid.

@e2e exclude a refusal of a write to the repository metadata directory, no screen; covered per scenario below by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php

#### Scenario: A hook write is refused
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testAHookWriteIsRefusedAsForbidden (phpunit: the path-forbidden error code and no file created)

- GIVEN an agent holding a file-write grant over a materialised workspace
- WHEN it writes to a path resolving under the repository metadata directory's hooks location
- THEN the call MUST be refused with a stable error code indicating a forbidden path
- AND no file MUST be created

#### Scenario: A configuration write is refused
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testAConfigurationWriteIsRefusedThoughItLiesInsideTheRoot (phpunit: .git/config in three spellings, and a link into the metadata directory in ::testALinkThatLeadsIntoTheMetadataDirectoryIsRefusedForWrites). A patch that writes under .git is rejected whole by ::testAPatchTouchingARefusedPathIsRejectedWhole, which uses a hooks target; the configuration file goes through the same check, but no test names it in a patch.

- GIVEN the same agent
- WHEN it writes to the repository's own configuration file, whether directly or through a patch
- THEN the call MUST be refused
- AND the refusal MUST occur even though the path lies inside the workspace root

#### Scenario: The refusal is a blanket rule, not an allowlist
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspacePathGuardTest.php::testTheRefusalIsABlanketRuleNotAnAllowlist (phpunit: .git/description and .git itself are refused)

- GIVEN a write target under the repository metadata directory that no known configuration key makes executable
- WHEN the write is attempted
- THEN it MUST still be refused
- AND no permitted-file allowlist MUST be consulted

### Requirement: The forge credential and the model credential are separate, and neither reaches the model
The system MUST treat the forge credential and the model provider credential as distinct secrets
with distinct scopes and distinct holders.

The model provider credential MUST continue to be resolved through the credential broker and
injected only into the CLI child's environment, restricted to the provider adapter's own
allowlisted keys, exactly as it is today.

The forge credential MUST be resolved at the tool boundary on the governed side and MUST NOT enter
the container in which the model's CLI runs. It MUST NOT appear on any command line, MUST NOT be
persisted into repository configuration inside the workspace, MUST NOT be returned in any tool
result, and MUST NOT appear in any error, log line or transcript.

Version-control transport errors MUST be mapped to stable error codes and redacted before they
cross the boundary; raw transport output MUST NOT be forwarded to the model.

The workspace MUST NOT be reachable as the CLI child's home or temporary directory, so that a
credential file written by any tooling cannot land inside the workspace and be read back through a
file-read tool.

@e2e exclude credential placement inside the runner container and the push child process, not visible in a browser; covered by PHPUnit in tests/Unit/Service/Workspace/ForgeCredentialResolverTest.php and WorkspacePusherTest.php

#### Scenario: The forge credential is absent from the model's container
@e2e exclude covered by exapp/llm-runner/test/stage.push.test.js (node): 'the command child does NOT hold the credential when the stage may push' (environment), 'the credential never appears on argv during a push stage' (command line) and 'the credential is nowhere in the directory the child runs in, and the push still succeeds' (working directory, .git included; planting the token in a tracked file turns it red); the push reaching the remote is asserted at the bare repository
@e2e exclude partly covered by exapp/llm-runner/test/runner.env.test.js > "a forge credential in the runner's own environment never reaches the CLI child" (node: a forge token set in the runner's environment is absent from the child's environment) and by tests/Unit/Service/Workspace/WorkspacePusherTest.php (the push runs on the governed side). The child's command line and working directory are not searched for it.

- GIVEN a run whose agent holds the push grant
- WHEN the CLI child's environment, command line and working directory are inspected
- THEN the forge credential MUST NOT be present in any of them
- AND the push MUST nevertheless succeed, because it is performed on the governed side

#### Scenario: A failed push does not leak the credential
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testARefusedPushIsRedacted (phpunit: a rejected push answers a stable error code and no leaked credential, remote URL or transport output) and tests/Unit/Service/Workspace/WorkspacePusherTest.php::testARefusedPushCarriesNoTransportOutput

- GIVEN a push that the forge refuses
- WHEN the failure is returned to the model
- THEN the result MUST carry a stable error code and a redacted message
- AND the message MUST NOT contain the credential, a remote URL carrying credentials, or raw transport output

#### Scenario: The workspace is not the CLI child's home
@e2e exclude covered by exapp/llm-runner/test/runner.scratch-home.test.js > 'the child home, temp directory and working directory are one scratch, apart from any workspace' (node): the child's HOME, TMPDIR and working directory are one per-call llm-runner-* directory that is neither the host home nor the runner's tree; with HOME left to the host it fails
@e2e exclude covered by exapp/llm-runner/test/runner.env.test.js > "the CLI child's home and temp directory are its throwaway scratch" (node): HOME, TMPDIR and the working directory are one per-call llm-runner scratch directory

- GIVEN a governed turn with a materialised workspace
- WHEN the CLI child's home and temporary directory settings are inspected
- THEN they MUST point at the per-call throwaway scratch
- AND they MUST NOT point at, or contain, the workspace

### Requirement: Commits are authored, and pushes authorised, as the resolved run owner
The system MUST derive the commit author and committer identity server-side from the resolved run
owner, and MUST NOT accept an author, committer, name or email argument on any tool. Repository-local
configuration inside the workspace MUST NOT determine the identity of a commit.

The identity namespace MUST be the Nextcloud user id, matching the run-owner namespace used by the
Hydra execution plane, so that attribution joins across both systems.

The forge credential used for a push MUST be personal-scope and owned by the same user as the
model provider credential the turn ran on. A run assembling two personal credentials belonging to
two different people MUST be refused, not warned about.

A run with no resolvable owner MUST NOT author a commit and MUST NOT push, even when it is
permitted to run inference on an organisation-owned credential. An organisation-owned run MAY push
as an explicitly declared machine identity, which MUST be recorded as such, and MUST NOT fall back
to any person's credential.

@e2e exclude commit authorship and push owner resolution happen server-side during a run with a live forge, no screen; covered by PHPUnit in tests/Unit/Service/Workspace/ForgeCredentialResolverTest.php

#### Scenario: Commit identity comes from the owner, not the model
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testTheCommitToolTakesNoIdentityArgument (phpunit: the commit tool accepts no identity argument) and ::testAnApprovedRunEditsAndCommitsAsTheOwnerWhateverTheRepositorySays (the commit is authored as the run owner)

- GIVEN an agent invoking the commit tool
- WHEN it attempts to supply an author or committer value
- THEN the tool schema MUST NOT accept such an argument
- AND the resulting commit MUST be authored as the resolved run owner

#### Scenario: Mismatched credential owners are refused
@e2e exclude covered by tests/Unit/Service/Workspace/ForgeCredentialResolverTest.php::testMismatchedCredentialOwnersAreRefused (phpunit)

- GIVEN a run whose model provider credential is owned by one user and whose forge credential is owned by another
- WHEN a push is attempted
- THEN the push MUST be refused with a stable error code indicating credential scope refusal
- AND the refusal MUST NOT be downgraded to a warning

#### Scenario: An unowned run cannot author or push
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAnUnownedRunCannotCommitButStillReads (phpunit: an unowned run cannot commit but still reads) and tests/Unit/Service/Workspace/ForgeCredentialResolverTest.php::testAnUnownedRunCannotPush. That inference stays permitted for such a run is not asserted here.

- GIVEN a run with no resolvable owner, executing on an organisation-owned model credential
- WHEN the agent calls the commit or push tool
- THEN the call MUST be refused with a stable error code indicating the owner is unresolvable
- AND inference for that run MUST remain permitted

#### Scenario: Repository-local configuration cannot redirect attribution
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAnApprovedRunEditsAndCommitsAsTheOwnerWhateverTheRepositorySays (phpunit: the commit keeps the run owner's name and email whatever identity the repository's own configuration holds)

- GIVEN a workspace whose repository-local configuration names a different identity
- WHEN a commit is made through the governed tool
- THEN the commit MUST still be attributed to the resolved run owner

### Requirement: Repo-effecting tools resolve only from an argument-scoped grant
The system MUST classify every tool in this surface that produces an effect on the remote
repository as repo-effecting, and MUST refuse to resolve such a tool from a bare exact-identifier
grant.

A repo-effecting tool MUST resolve only when the grant is argument-scoped — pinning the repository
and constraining the branch to a single value, a closed set, or a pattern. A grant that does not
resolve MUST NOT cause the tool to be advertised in the tool listing, so that an over-broad or
under-specified configuration fails visibly at configuration time rather than during an unattended
run.

Argument constraints carried by the grant MUST be enforced at invocation, before any side effect.
Narrowing a grant MUST NOT change the classification of the tool it narrows: every write-shaped and
destructive tool in this surface remains write-shaped or destructive however narrowly it is
granted.

Every other tool in the surface MUST remain individually grantable, so that read-only inspection,
in-workspace editing and pushing are three separately-conferrable capabilities.

#### Scenario: A bare push grant does not resolve
- GIVEN an agent whose tool list contains the push tool as a bare exact identifier
- WHEN the agent's grants are resolved
- THEN the push tool MUST NOT resolve
- AND it MUST NOT appear in the agent's tool listing
- @e2e exclude grant resolution with no page; covered by ToolLoopTest::testABarePushGrantIsNotOfferedAndAScopedOneIs and ::testAnAgentWithOnlyABarePushGrantFailsVisibly (phpunit)

#### Scenario: An argument-scoped push grant resolves and is enforced
- @e2e exclude a refusal of an MCP push call inside a run, no screen issues it; covered by PHPUnit in tests/Unit/Service/Workspace/RepoEffectingGrantsTest.php
- GIVEN an agent holding a push grant pinning one repository and constraining the branch
- WHEN the agent pushes a branch outside the constraint
- THEN the invocation MUST be refused with a stable error code indicating the argument is not permitted
- AND the refusal MUST occur before any network operation

#### Scenario: Narrowing does not downgrade classification
- @e2e exclude tool classification resolved server-side, no screen shows it; covered by PHPUnit in tests/Unit/Service/Workspace/RepoEffectingGrantsTest.php
- GIVEN an argument-scoped grant over a destructive tool in this surface
- WHEN the tool's classification is resolved
- THEN it MUST remain destructive
- AND the approval requirement for destructive tools MUST still apply

#### Scenario: Read, edit and push are separately grantable
- @e2e exclude refusals of MCP tool calls inside a run, no screen issues them; covered by PHPUnit in tests/Unit/Service/Workspace/RepoEffectingGrantsTest.php
- GIVEN an agent granted only the inspection and file-read tools
- WHEN it attempts a file write or a push
- THEN the attempt MUST be refused for want of a resolving grant
- AND the inspection tools MUST continue to work

### Requirement: Write-shaped tools route through the approval gate, with a run-scoped pre-authorisation form
The system MUST route every write-shaped and destructive tool in this surface through the existing
human-approval gate before any side effect occurs.

The system MUST additionally support a **run-scoped pre-authorisation**: a recorded human decision,
taken before dispatch, that authorises the write-shaped capability for one run within the bounds of
the grant's pinned arguments. A run-scoped pre-authorisation MUST expire with the run token, MUST
NOT extend to any other run, and MUST NOT widen the grant it is bounded by.

A run-scoped pre-authorisation MUST be a real approval record with a named human decision-maker. It
MUST NOT be implemented as a configuration flag that disables the gate, and the system MUST NOT
provide any other means of bypassing the gate for these tools.

Where the dispatching system already records an accountable human decision to start an unattended
run, that decision MAY serve as the pre-authorisation, provided it names the owner and is recorded
in the same auditable form.

@e2e exclude refusals of MCP tool calls inside a run, no screen issues the call; covered by PHPUnit in tests/Unit/Service/ApprovalServiceRunScopedTest.php, tests/Unit/Service/Workspace/WorkspaceWriteAuthoriserTest.php and WorkspaceToolsetWriteTest.php

#### Scenario: An unapproved write is refused before it happens
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAnUnapprovedWriteIsRefusedBeforeItHappensAndAsksOnce (phpunit)

- GIVEN an agent holding a resolving write grant but no valid approval or pre-authorisation
- WHEN it calls a write-shaped tool
- THEN the call MUST be refused with a stable error code indicating approval is required
- AND no file MUST be written and no commit MUST be created

#### Scenario: A run-scoped pre-authorisation covers the run and nothing else
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAPreAuthorisationCoversItsRunAndNoOther and tests/Unit/Service/ApprovalServiceRunScopedTest.php::testAnotherRunIsNotCovered (phpunit)

- GIVEN a run-scoped pre-authorisation bounded by a grant pinning one repository and one branch pattern
- WHEN the same agent starts a different run
- THEN the earlier pre-authorisation MUST NOT apply to it
- AND the new run MUST require its own approval or pre-authorisation

#### Scenario: The gate cannot be disabled by configuration
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testNoSettingLetsAWriteSkipTheApproval (phpunit): with every boolean and string setting answering on, a file write and a commit are still refused with the approval-required code and nothing is written

- GIVEN any configuration of the system
- WHEN a write-shaped tool in this surface is invoked
- THEN an approval or a valid run-scoped pre-authorisation MUST be present
- AND no setting MUST exist that permits the invocation without one

### Requirement: Every governed workspace write is audited with owner, credential and approval
The system MUST write an audit record for every write-shaped and destructive workspace tool call,
on the existing run-audit path, so that a version-control write is auditable by the same mechanism
as any other tool call.

Each record MUST name the run, the agent, the tool, its classification, the resolved owner, the
credential used, the approval or pre-authorisation that permitted it, the invocation arguments, and
the outcome. A refused call MUST be recorded with its refusal reason as faithfully as a successful
one.

Audit records MUST pass through redaction before persistence, and MUST NOT contain any credential,
any filesystem path, or any internal host name. The workspace itself MUST NOT be attached to an
audit record.

@e2e exclude audit records written by the toolset during a live push, no screen triggers it; covered by PHPUnit in tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php

#### Scenario: A push produces a complete attribution record
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAPushLeavesACompleteAttributionRecord (phpunit)

- GIVEN a successful push through a governed tool
- WHEN the run's audit trail is read
- THEN a record naming the run, the agent, the tool, the owner, the credential and the approval MUST be present
- AND its arguments and outcome MUST be recorded

#### Scenario: A refused write is audited too
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testARefusedWriteIsAuditedToo (phpunit)

- GIVEN a write refused for a confinement, grant or approval reason
- WHEN the run's audit trail is read
- THEN the refusal MUST be recorded with its reason
- AND the record MUST NOT be omitted merely because no side effect occurred

#### Scenario: Audit records carry no secrets or paths
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetWriteTest.php::testAuditRecordsCarryNoSecretOrPath (phpunit)

- GIVEN any workspace audit record
- WHEN it is read
- THEN it MUST NOT contain a credential, a filesystem path or an internal host name

### Requirement: Forge egress is authorised per run by the single policy source
The system MUST authorise egress to the forge host through the same per-request policy decision
point that governs all other agent egress, keyed on the run's token binding, and MUST NOT
introduce a second, static allowlist inside the workspace tooling.

The forge host MUST be reachable only for a run whose agent holds a resolving grant for a tool that
needs it. A policy denial MUST fail fast and MUST be surfaced as a distinct, stable error code, so
that a policy decision is never indistinguishable from the forge being unreachable.

@e2e exclude a proxy CONNECT decision inside the runner, no screen; covered by PHPUnit in tests/Unit/Service/Workspace/ForgeEgressPolicyTest.php and tests/Unit/Controller/EgressAuthorizeControllerTest.php

#### Scenario: The forge host is denied without the grant
@e2e exclude covered by tests/Unit/Service/Workspace/ForgeEgressPolicyTest.php::testOnlyAResolvingForgeGrantOpensTheForge and ::testNoAgentOrMalformedToolsNeverOpenTheForge (phpunit): the forge host is opened only for an agent holding a resolving grant, and the policy reads the agent's grants, not a list held in the workspace tooling

- GIVEN a run whose agent holds no resolving grant for a repo-effecting or materialising tool
- WHEN egress to the forge host is attempted for that run
- THEN the policy decision point MUST deny it
- AND the denial MUST NOT depend on any list held inside the workspace tooling

#### Scenario: A policy denial is distinguishable from an outage
@e2e exclude covered by tests/Unit/Service/Workspace/WorkspaceToolsetReadTest.php::testAPolicyDenialIsEgressDeniedNotATransportFailure and tests/Unit/Service/Workspace/ForgeLocatorTest.php::testAnEgressDenialIsRefused (phpunit): a denied forge host answers the egress_denied code with no host in the message
@e2e exclude covered by tests/Unit/Service/Workspace/ForgeLocatorTest.php::testAnEgressDenialIsRefused and tests/Unit/Service/Workspace/WorkspacePusherTest.php::testAnEgressDenialStopsThePush (phpunit): a denied forge answers the egress_denied code with a fixed message and no host, before any network call

- GIVEN a run for which the policy decision point denies the forge host
- WHEN the tool result is returned
- THEN it MUST carry the egress-denied error code
- AND it MUST NOT present as a network timeout or a generic transport failure

### Requirement: The toolset is a contract with two consumers, and its runtime is not required to be shared
The system MUST specify the tool surface, argument and result shapes, error codes, confinement
rules, grant and classification model, credential separation, attribution rule and audit record
shape as a **contract**, normative for every consumer.

The transport by which a consumer reaches the tools MUST NOT be part of that contract. A consumer
that implements the contract against its own workspace provider, without a dependency on the
Nextcloud instance being reachable, MUST be conformant.

The system MUST express the workspace as a provider seam, so that a governed-side workspace and an
existing in-container checkout are two implementations of one contract rather than two designs.

No requirement in this capability MAY be satisfiable only by calling the Hermiq endpoint. A
requirement that cannot be met by a conformant consumer with its own provider is defective and MUST
be rewritten.

Divergences between consumers MUST be stated rather than absorbed. The multi-turn iteration cap and
the per-turn wall clock are security parameters and MUST NOT be raised by this capability; a
build-shaped workload requiring a repository toolchain, a database and hundreds of turns remains
outside this capability's execution model.

@e2e exclude a conformance rule for the specification and its consumers (the llm-runner and Hydra's builder), nothing renders it

#### Scenario: A consumer with its own provider is conformant
- GIVEN a consumer implementing the contract against an in-container checkout, with no Nextcloud dependency
- WHEN its implementation is assessed against this capability
- THEN it MUST be able to satisfy every requirement
- AND any requirement it cannot satisfy for want of the Hermiq endpoint MUST be treated as a defect in this specification

#### Scenario: The iteration cap is not raised
@e2e exclude two constants and a runner default, nothing renders them; covered by tests/Unit/Service/Workspace/WorkspaceLoopLimitsTest.php (phpunit): the tool-call cap stays 10 a turn by default and 100 at most (a request for 1000 is clamped to 100), and the llm-runner's per-turn wall clock stays 120000 ms in runner.js and pool.js. Not asserted: that no requirement depends on raising them, which is a review rule for the spec
- GIVEN this capability as delivered
- WHEN the governed tool loop's iteration cap and the per-turn wall clock are inspected
- THEN they MUST be unchanged
- AND no requirement here MUST depend on either being raised

#### Scenario: Divergence is recorded rather than papered over
- GIVEN two consumers whose workspace location, turn budget, quality-gate loop and approval shape differ
- WHEN the contract is documented
- THEN each divergence MUST be named explicitly
- AND the shared part MUST be limited to what both consumers can genuinely uphold
