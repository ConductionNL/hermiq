# tool-discovery-and-access-requests Specification

**Status**: implemented (partly; see Not built)
**Scope**: hermiq
**OpenSpec changes**:
- `2026-11-12-tool-discovery-and-access-requests` (archived, superseded by the decided-no on row `tl-request-access`; the built half stays in code)

## Purpose

An agent can see tools it does not hold, and ask its owner for one, without ever being able to grant
itself anything. `searchTools` only knows the run's resolved, grant-filtered set, so without this an
agent cannot tell "no such tool exists" from "such a tool exists and I may not use it".

Code: `lib/Service/ToolAccessRequestService.php` (`listAvailable`, `request`, `notifyOwner`),
`lib/Mcp/HermiqToolProvider.php` (`hermiq.listAvailableTools`, `hermiq.requestToolAccess`),
`lib/Controller/ToolOversightController.php` (`resolveToolAccessRequest`,
`POST /api/agents/{agentId}/tool-access-requests/{requestId}` with `{"decision":"granted"|"refused"}`),
`lib/Service/ToolOversight/ToolGrantWrites.php` (grant written to `Agent.tools`).

## Not built

The archived change's two open tasks were decided no and are not part of this spec: an alert on the
agent when its capability changes, and an approval surface showing the request's facts beside the
agent-authored justification. A per-interval bound on requests per agent was not built either; only
the per (agent, tool) bound below is.

## Requirements

### Requirement: An agent MUST be able to discover tools it does not hold

A meta-tool (`hermiq.listAvailableTools`) MUST list tools beyond the agent's resolved grants,
returning for each an id, a description, the owning app, whether its reach is read or write, and
whether the agent holds it.

#### Scenario: A capability in another app is discoverable

- **GIVEN** a client tool provided by another installed app
- **AND** an agent whose grants do not include it
- **WHEN** the agent searches for a client capability
- **THEN** the tool MUST be listed
- **AND** the result MUST name the app that provides it
- @e2e exclude covered by ToolAccessRequestServiceTest::testListAvailableShowsUnheldToolsAndMarksHeldOnes (phpunit)

#### Scenario: Discovery does not distinguish held from unheld by omission

- **GIVEN** an agent with some granted and some ungranted tools
- **WHEN** it lists available tools
- **THEN** each entry MUST state whether the agent currently holds it
- @e2e exclude covered by ToolAccessRequestServiceTest::testListAvailableShowsUnheldToolsAndMarksHeldOnes (phpunit)

### Requirement: Discovery MUST NOT be a route to invocation

The discovery result MUST NOT carry anything dispatchable. Invoking a discovered but ungranted tool
MUST fail exactly as invoking an unknown tool fails; enforcement stays with `ToolGrantResolver`.

#### Scenario: A discovered tool is still refused

- **GIVEN** an agent that has discovered an ungranted tool
- **WHEN** it attempts to call that tool in the same run
- **THEN** the call MUST be refused
- **AND** the refusal MUST be the same as for an unknown tool
- @e2e exclude needs a model that calls a listed but ungranted tool; covered by ToolLoopTest::testADiscoveredButUngrantedToolIsNeitherOfferedNorGranted (not offered, not granted) and UnofferedToolCallTest::testTheTurnRefusesTheCallAndAnswers (the refusal for any tool not offered) (phpunit)

### Requirement: Discovery MUST be scoped to what the acting user may see

The listing MUST be limited to tools from apps enabled for the acting user, and MUST NOT be the
unfiltered instance catalogue. It is scoped to the USER, not to the agent's grants. An app whose
access cannot be resolved is not disclosed (fail closed).

#### Scenario: Tools from an inaccessible app are not listed

- **GIVEN** an app the acting user has no access to
- **WHEN** the agent lists available tools
- **THEN** that app's tools MUST NOT appear
- @e2e exclude covered by ToolAccessRequestServiceTest::testListAvailableHidesToolsFromAppsTheUserCannotSee (phpunit)

### Requirement: An agent MUST be able to request access, and MUST NOT be able to grant it

A meta-tool (`hermiq.requestToolAccess`) MUST let an agent raise an access request naming a tool
and a reason. Raising it MUST create a `pending` request and MUST NOT change the agent's grants.

#### Scenario: A request does not confer access

- **GIVEN** an agent that has requested a tool
- **WHEN** it attempts to call that tool before any decision
- **THEN** the call MUST be refused
- **AND** the agent's grants MUST be unchanged
- @e2e exclude covered by ToolAccessRequestServiceTest::testRequestWritesARequestAndNeverTheAgentsGrants (phpunit)

#### Scenario: The agent reports honestly that it has asked

- **GIVEN** a raised request
- **WHEN** the agent replies to the user
- **THEN** it MUST be able to state that access was requested and is pending
- @e2e exclude covered by ToolAccessRequestServiceTest::testRequestWritesARequestAndNeverTheAgentsGrants (phpunit)

### Requirement: Only the agent's owner MUST be able to grant a request

A pending request MUST be resolvable only by the user recorded as the agent's owner. Any other
caller MUST be refused with the same 404 as a missing request, so the refusal does not reveal
whether the request exists. A grant appends the tool to `Agent.tools`. This constrains this surface
only: an administrator can still edit `Agent.tools` directly.

#### Scenario: A non-owner cannot grant

- **GIVEN** a pending request on an agent owned by another user
- **WHEN** a non-owner attempts to grant it
- **THEN** it MUST be refused
- **AND** the agent's grants MUST be unchanged
- @e2e exclude covered by ToolOversightControllerTest::testResolveToolAccessRequestRefusesNonOwnerWithoutWriting (phpunit)

### Requirement: The owner MUST be notified when a request is raised and when access is granted

Raising a request and granting it MUST each send the agent's owner a Nextcloud notification naming
the agent and the tool id. An agent without an owner is logged; nobody is notified.

#### Scenario: A raised request reaches the owner

- **GIVEN** an agent with an owner
- **WHEN** the agent requests a tool
- **THEN** the owner MUST receive a notification naming the agent and the tool
- @e2e exclude covered by ToolAccessRequestServiceTest::testNotifyOwnerOfARaisedRequestNamesTheAgentAndTheTool (phpunit)

#### Scenario: A grant is announced

- **GIVEN** an owner grants a pending request
- **WHEN** the decision is written
- **THEN** the owner MUST receive a notification naming the agent and the tool
- @e2e exclude covered by ToolAccessRequestServiceTest::testNotifyOwnerTellsTheOwnerWhichToolWasGranted (phpunit)

### Requirement: Requests MUST NOT be duplicated and a refusal MUST persist

A request for an agent and tool that already has one MUST NOT create another. A refused request
MUST NOT be re-raisable by the agent for that tool unless the owner re-opens it.

#### Scenario: A refused request is not re-raisable

- **GIVEN** a request the owner refused
- **WHEN** the agent requests the same tool again
- **THEN** no new request MUST be created
- **AND** the owner MUST NOT be notified again
- @e2e exclude covered by ToolAccessRequestServiceTest::testARefusedRequestIsNotReRaisable (phpunit)
