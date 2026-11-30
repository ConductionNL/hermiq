## ADDED Requirements

### Requirement: A granted external write asks for confirmation by default (REQ-APEXT-001)

The system MUST classify a tool `confirm` when the organisation's guardrail policy has no classification for it, the agent is granted the tool, the tool is classified write/destructive, AND its resolved `reach` is `external`. The system MUST use OpenRegister's write/destructive and reach classifiers for this, so the default agrees with default-deny and the approval gate for the same id and descriptor.

The system MUST suppress that confirmation for an invocation whose matching grant entry carries the `#noapproval` waiver, under the same ordering and limits as every other waiver (after `deny`, after argument-constraint enforcement, after the owner check; never for a computer action). An explicit organisation classification MUST win over the default. A tool the agent is not granted MUST keep routing through the approval gate unchanged.

#### Scenario: A granted external write meets a person

- **GIVEN** an agent granted a tool whose scope is a write and whose reach is `external`, and no policy classification for it
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST create a pending tool-call `Approval` and MUST NOT invoke the tool
@e2e exclude Requires driving a model turn against an external write tool; asserted by unit test on the invoker.

#### Scenario: A waived grant runs the external write

- **GIVEN** the same agent with the grant entry `{toolId}#noapproval`
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST invoke the tool without creating an `Approval`
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.

#### Scenario: The organisation's own classification wins

- **GIVEN** a granted external write the organisation's policy classifies `auto`
- **WHEN** the agent's run invokes that tool
- **THEN** the system MUST invoke the tool without creating an `Approval`
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.

#### Scenario: A read or an in-instance write is not asked

- **GIVEN** a granted read tool with reach `external`, or a granted write tool with reach `instance`
- **WHEN** the agent's run invokes it
- **THEN** the system MUST NOT create an `Approval` because of this requirement
@e2e exclude Requires driving a model turn; asserted by unit test on the invoker.
