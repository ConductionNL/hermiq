---
kind: code
---

## Why

On a fresh instance the AI companion in every app starts on the seeded "Agent builder".
nextcloud-vue's `CnAiChatPanel.fetchAgents` takes its `defaultAgent` prop, else the first
agent hermiq's `GET /api/agents` returns, and hermiq seeds no plain assistant, so the
builder comes first. An ordinary question then gets a `hermiq-agent-draft` block back
(found live by helper-filinq-1 and live-7, 6 Dec 2026).

Decision (coordinator, delegated by Ruben, 7 Dec 2026 13:01Z, FINISH-ORDER.md DECISIONS):
option (a). hermiq seeds a plain organisation-shared "Assistant" agent, and the agent list
puts the caller's own "Standaardagent in de chat" first, then that assistant, the Agent
builder last.

## What Changes

- A repair step seeds one agent named "Assistant": shared with the organisation, no tools,
  no skills, no RAG. Idempotent by name like the Agent builder seed: an existing agent with
  that name, edited or switched off by an admin, is left as it is.
- `GET /api/agents` orders each page (`PreferredAgentsFirst`, bound to `AgentCatalogInterface` around `AgentCatalog`): the caller's preferred default agent
  (`pref_default-agent`, REQ-PREF-002) first, then agents named "Assistant", then every
  other agent in the order the store returned them, the Agent builder last. Which agents
  are on a page and the total are unchanged.

## Impact

- Every app's companion opens on the person's own default, or else the plain assistant.
- Reversible: the seed is one agent an admin can edit or delete; it is not re-created
  while an agent with that name exists. Deleting it re-seeds it on the next upgrade.
- No schema change, no new route.
