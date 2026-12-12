# Tasks: tool-call-audit-names-the-agent

## 1. Build

- [x] 1.1 `FacadeToolInvoker::asActingAgent()` wraps the `invokeTool()` call in OpenRegister's acting-agent frame when the run has an agent and OpenRegister offers the frame. Verify: `tests/Unit/Service/Engine/FacadeToolInvokerActingAgentTest.php` (agent seen during the call only, none for agent-less chat, frame closed when the tool throws).

## 2. Live

- [x] 2.1 On a live stack, an agent chat tool call writes an `mcp.*` audit row whose `resultSummary.agentId` is the agent's uuid while `user` is the signed-in user. Verify: the row read back from `openregister_audit_trails`.
  - Live 6 Dec 2026 (live-7, NC 34.0.6 + PostgreSQL 16, OpenRegister main 48f7973d, hermiq development f0202251, opencatalogi development 3d22a619): FacadeToolInvoker with agent a7e1c0de-0000-4000-8000-00000000live called opencatalogi.createDraftPublication as admin; read back from oc_openregister_audit_trails: the object's create row and both mcp.createDraftPublication rows carry resultSummary.agentId = that agent, user admin, tool_id opencatalogi.createDraftPublication, id = the draft uuid. Control, the same call without an agent: no agentId on any of its rows.
