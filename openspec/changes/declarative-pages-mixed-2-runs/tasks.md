# Tasks

- [x] Bump `@conduction/nextcloud-vue` to a release carrying ConductionNL/nextcloud-vue#3739, #3767 and #3775.
- [x] `Runs`: declare as `type: "index"` over `entitySource: "endpoint"` (`/apps/hermiq/api/runs`), with the agent and status filters, the seven columns and `?schedule=`.
- [x] Keep Compare (two selected runs) and Compare flow runs reachable.
- [x] Move provider attempts, cache share and code-run outcome into the row detail (column slots `column-providerDisclosure` and `column-summary`).
- [ ] Delete `Runs.vue` and any CSS that is no longer used, and update or remove its specs (a follow-up PR: it is no longer registered or routed, and its table tests are already ported to the cell specs).
- [x] Spec delta scenarios, then a test or manifest assertion for each.
