---
kind: code
---

## Why

Portaliq's "Ask a question" widget (portaliq change `search-assistant-from-public-content`) asks hermiq through
the in-process entry point `OCA\Hermiq\PublicChat\PublicChatEntryPoint::ask()` (REQ-PUBCHAT-004). Portaliq shows a
source only when it can tell what kind of content it is (a published page, a glossary term or a publication) and
labels it by that kind. The answer's sources carry only `title` and `url` today, although the retrieval already
knows the register and schema of every source it found. So a sibling app cannot admit or label a source without
guessing from its URL.

## What changes

- Every source of a public answer (the in-process entry point, the website endpoint and the kept conversation turn)
  names `register` and `schema` next to `title` and `url`. Additive: no key changes meaning.

## Impact

- `lib/Service/PublicChat/PublicChatService.php` (`answer()`).
- No schema change, no migration. Turns kept before this change keep their two-key sources.
