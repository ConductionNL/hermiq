# Tasks: tool-call-audit-names-the-agent

## 1. Build

- [x] 1.1 `FacadeToolInvoker::asActingAgent()` wraps the `invokeTool()` call in OpenRegister's acting-agent frame when the run has an agent and OpenRegister offers the frame. Verify: `tests/Unit/Service/Engine/FacadeToolInvokerActingAgentTest.php` (agent seen during the call only, none for agent-less chat, frame closed when the tool throws).

## 2. Live

- [ ] 2.1 On a live stack, an agent chat tool call writes an `mcp.*` audit row whose `resultSummary.agentId` is the agent's uuid while `user` is the signed-in user. Verify: the row read back from `openregister_audit_trails`.
