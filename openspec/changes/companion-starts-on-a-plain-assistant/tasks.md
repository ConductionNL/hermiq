## Tasks

### 1. Seed a plain assistant

- [x] 1.1 Repair step `SeedPlainAssistant`: one agent "Assistant", organisation-shared, no tools, no skills, idempotent by name; registered beside SeedAgentBuilder in install and post-migration
- [x] 1.2 Unit test: two runs seed one agent, an existing one is left alone, the seed passes the real Agent schema fragment

### 2. The companion starts on the right agent

- [x] 2.1 `PreferredAgentsFirst` (bound to AgentCatalogInterface around AgentCatalog) orders each page: the caller's default agent, then "Assistant", then the rest in store order, the Agent builder last; membership and total unchanged
- [x] 2.2 Unit tests: the order with and without a stored default, and a default that is not on the page

### 3. Archive

- [ ] 3.1 Sync the delta into openspec/specs/agent-management-ui and archive the change
