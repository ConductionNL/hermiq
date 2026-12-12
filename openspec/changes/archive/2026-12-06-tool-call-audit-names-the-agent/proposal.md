## Why

OpenRegister writes one hash-chained audit row per MCP tool call, under the signed-in user. When a Hermiq agent made the call, the row could not say which agent acted: hermiq passed no agent and OpenRegister had no way to take one. OpenRegister now offers a request-scoped acting-agent frame (openregister#13523, change `tool-invocation-names-the-acting-agent`, coordinator decision 2026-12-06T20:27:19Z). This change is hermiq's half.

## What Changes

- `FacadeToolInvoker`, the single place `invokeTool()` is called, runs each governed call inside `ActingAgentContext::run(<this run's agent id>, ...)`. Every audit row the call writes (the `mcp.*` row and the object writes it causes) then carries `resultSummary.agentId`.
- No agent (agent-less chat), or an OpenRegister without the frame: the call runs exactly as before.

## Impact

- Code: `lib/Service/Engine/FacadeToolInvoker.php` (one private method, one call site).
- Unblocks the live checks waiting on agent attribution: opencatalogi `hermiq-ai-tooling` "Test", shillinq `mcp-action-tool-surface` chat scenario 2.
