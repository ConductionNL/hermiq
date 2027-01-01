# Runs as a declared index page

## Why

`Runs` on `/runs` is a routed `type: "custom"` page (`Runs.vue`, about 1,000 lines) that lists agent runs from `GET /api/runs` and hand-draws the filters, the table, the expandable row and the two-run compare selection (hermiq#3280). Runs are audit-trail entries, not OpenRegister objects, so the page cannot be an index over a register and schema. nextcloud-vue's index page takes `entitySource: "endpoint"` with a `sourceConfig.url`, and `/api/runs` already answers `{ results, total, limit, offset }` and takes `agentId`, `status`, `limit` and `offset`.

## What changes

- `Runs` becomes a `type: "index"` page over `entitySource: "endpoint"` at `/apps/hermiq/api/runs`, with the agent and status filters as declared endpoint filters, and the columns When, Agent, Status, Trigger, Duration, AI provider and Summary.
- Compare two runs stays reachable as a selection action that opens `RunCompare` with `?left=&right=`; "Compare flow runs" stays as a header action to `FlowRunCompare`; `?schedule=` keeps narrowing the list.
- What the table cell cannot show (provider attempts, cache share, code-run outcome) moves into the row's detail dialog or a registered widget the page mounts.
- `Runs.vue` is removed, or reduced to that widget.

## Impact

- `src/manifest.json`, `src/registry.js`, `package.json` (nextcloud-vue 2.313.0-dev.18 to a release carrying nextcloud-vue#3739, #3767 and #3775), the specs of the old page.
- Spec `run-analytics`: the run list requirement names the declared page.
