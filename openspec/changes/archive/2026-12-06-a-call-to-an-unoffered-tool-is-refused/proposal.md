## Why

LLPhant looks a called function up among the tools the turn offered and throws a plain Exception when the name is not one of them ("OpenAI tried to call shillinq.vat_return.submit which doesn't exist"). A small model does that readily when its agent holds no grant for what the user asks. The whole chat turn then ended in HTTP 500 ("Failed to process message"), the person saw an error instead of an answer, and nothing showed that the agent had reached for a tool it does not hold. Seen live 6 Dec 2026 on a local Qwen2.5-7B (shillinq `mcp-action-tool-surface` chat scenario 3, 'without a grant').

## What Changes

- `UnofferedToolCall` (new) recognises LLPhant's unknown-function failure in every client's wording and cuts the model-chosen name to tool-id characters.
- `LlphantChatCall::invokeChat()` records such a call as a refused `tool` step, adds one note to the history that the tool is not available, and returns the model's next answer; a second unoffered call answers "I cannot do that here". Any other failure fails the turn as before.

Nothing is invoked; no grant, gate or approval changes.
