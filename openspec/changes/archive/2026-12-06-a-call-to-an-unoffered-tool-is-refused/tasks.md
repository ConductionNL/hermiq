# Tasks: a-call-to-an-unoffered-tool-is-refused

- [x] 1.1 `UnofferedToolCall::nameIn()` recognises the failure (direct and wrapped, any client wording) and cleans the name. Verify: PHPUnit `UnofferedToolCallTest::testTheFailureIsRecognisedAndTheNameCleaned`.
- [x] 1.2 `LlphantChatCall` refuses the call (refused `tool` step), notes it once and answers; a second unoffered call answers plainly; other failures still fail. Verify: PHPUnit `UnofferedToolCallTest`, `LlphantChatCallTest`.
- [x] 2.1 Live (6 Dec 2026, sandbox Nextcloud 34.0.6 + PostgreSQL 16 + Redis, OpenRegister main, shillinq development, local Qwen2.5-7B-Instruct): an agent granted only `shillinq.VatReturn.get`, asked to submit a BTW return, called `shillinq.vat_return.submit`; the turn answered (HTTP 200) with a refused step for it and the return stayed a draft (shillinq `mcp-action-tool-surface.spec.ts` 'without a grant ...' passed). Before: HTTP 500.
- [x] 3.1 Archived with the requirement synced into `openspec/specs/agent-tool-governance`.
