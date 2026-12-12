## ADDED Requirements

### Requirement: A governed tool call names its agent on OpenRegister's audit row

When a run has an agent, `FacadeToolInvoker` MUST run each governed `invokeTool()` call inside OpenRegister's acting-agent frame (`ActingAgentContext::run`) with that agent's id, so every audit row the call writes carries `resultSummary.agentId`. A run without an agent, or an OpenRegister that does not offer the frame, MUST call the tool exactly as before. The frame MUST close when the call returns or throws.

#### Scenario: an agent's tool call

- **GIVEN** a run of agent `agent-uuid-7`
- **WHEN** it calls a tool through the facade
- **THEN** OpenRegister sees `agent-uuid-7` as the acting agent for that call
- **AND** sees no acting agent once the call returned

#### Scenario: agent-less chat

- **GIVEN** a chat without an agent
- **WHEN** it calls a tool
- **THEN** no acting-agent frame is opened
