# remote-agents Specification

## Purpose
TBD - created by archiving change flows-hand-off-and-wait. Update Purpose after archive.
## Requirements
### Requirement: An admin registers a remote agent through an integriq source (REQ-A2A-001)

Hermiq MUST let an admin register a `RemoteAgent` with a name, a description and an integriq source. Hermiq MUST fetch the remote agent card once through that source, keep it as a snapshot, and MUST NOT store the remote server's credential.

#### Scenario: An admin adds the KvK agent
@e2e tests/e2e/spec-coverage/hand-off-and-wait.spec.ts
- GIVEN an admin on Admin settings, Remote agents, and an integriq source "kvk-a2a"
- WHEN they add "KvK-assistent" with that source and save
- THEN the list shows the agent with the skill "Bedrijfsgegevens opzoeken op KvK-nummer" read from its card, and switched off until they turn it on
- @e2e exclude covered in part by tests/Unit/Service/RemoteAgent/RemoteAgentTest.php::testRegisteringFetchesTheCardThroughTheSource (phpunit): registering fetches the card once through the integriq source, keeps the skill name read from it, stores no security scheme and saves the agent switched off. Not covered: the Admin settings list showing it

### Requirement: Asking a remote agent is a default-denied external tool (REQ-A2A-002)

Hermiq MUST expose `hermiq.askRemoteAgent` with reach `external`, `destructiveHint: true` and `scope: create`, so an agent can use it only when granted, and so the approval gate applies when the organisation's policy classifies it `confirm`. A grant MAY name one remote agent, and a call to another MUST be refused.

#### Scenario: A grant for one remote agent only
- GIVEN an agent granted `hermiq.askRemoteAgent?remoteAgent=kvk-assistent`
- WHEN the model asks another remote agent
- THEN the call is refused with `grant_constraint_violated`, and nothing leaves the instance
- @e2e exclude needs a remote agent behind integriq; covered by FlowHandoffsTest::testAskRemoteAgentIsExternalAndHonoursAGrantForOneAgent (another agent is refused with grant_constraint_violated) (phpunit)

#### Scenario: An approval before the task leaves
- GIVEN an organisation whose guardrail policy classifies `hermiq.askRemoteAgent` as `confirm`
- WHEN an agent asks "KvK-assistent" for the details of KvK-nummer 12345678
- THEN an approval is created, and the task is sent only after a reviewer approves it
- @e2e exclude needs a remote agent behind integriq and a reviewer session; the approval half is covered by tests/Unit/Service/Engine/FacadeToolInvokerRemoteAgentApprovalTest.php::testAConfirmClassifiedTaskWaitsForAnApproval (phpunit): a confirm classification of hermiq.askRemoteAgent returns approval_required with the approval id and sends nothing, while testAnUnclassifiedTaskIsSentAtOnce shows the same call goes out without the classification

### Requirement: A remote task travels through integriq and may finish later (REQ-A2A-003)

Hermiq MUST send the A2A request through integriq's `CallService` on the remote agent's source, and MUST NOT open an HTTP connection to the remote server itself. A task that is still working MUST become an `a2a` handoff that hermiq checks through the same source until it ends or its deadline passes.

#### Scenario: A remote task that takes a while
- GIVEN the remote agent answers `message/send` with a task in state `working`
- WHEN the task completes twenty minutes later
- THEN the handoff closes as `done` and the answer arrives as a new turn in the conversation
- @e2e exclude needs a live A2A peer; covered in part by tests/Unit/Service/RemoteAgent/RemoteAgentTest.php::testAWorkingTaskBecomesAHandoffThatThePollCloses (phpunit, stubbed CallService): a working task opens an a2a handoff, the sweep asks tasks/get through the same source and closes the handoff as done with the answer. Not covered: the answer arriving as a new turn, and a live peer

