---
kind: code
---

## Why

A granted tool that writes to a system outside this Nextcloud (send a mail, post to an outside API, write into another organisation's service) runs today without anyone confirming it, unless the organisation's guardrail policy names that tool `confirm`. Nobody can take such a write back, and a third party sees it at once. Granting the tool says the agent MAY do it, not that every single call is fine without a look.

Decided 30 Nov 2026 (FINISH-ORDER.md DECISIONS, coordinator delegated by Ruben, from live-filinq-1 06:43Z, option (a)): in Hermiq a granted tool with write scope AND external reach defaults to `confirm` unless its grant carries `#noapproval`; this applies to every app's external writes. filinq hermiq-ai-tooling 3.2 is ticked once this is on hermiq development.

## What Changes

- When the organisation's guardrail policy does not classify a tool, a tool the agent is granted that OpenRegister's classifiers call write/destructive (`ToolGrantResolver::isWriteOrDestructive`) AND whose resolved reach is `external` (`ToolReachResolver::resolve`) is classified `confirm`. Every other unclassified tool stays `auto`.
- The existing `#noapproval` waiver on the grant entry suppresses that confirmation exactly as it suppresses a policy `confirm` (read after `deny`, after the argument-constraint check, after the owner check). A computer action is never waived, as before.
- An explicit organisation classification (`auto`, `confirm` or `deny`) wins over the default.
- Un-granted tools keep meeting the approval gate unchanged. A turn without an approval service, agent or resolved tool set (dry-run, outside callers) has nobody to confirm with and keeps `auto`.

## Impact

- `lib/Service/Engine/FacadeToolInvoker.php` (`classifyTool()` / new `defaultClassification()`).
- Spec `human-approval-gate`: one ADDED requirement.
- No schema, no data, no request-time call: both classifiers are pure functions over the descriptor the turn already holds.
