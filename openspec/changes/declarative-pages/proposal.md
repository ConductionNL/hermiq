# Declarative pages: MCP tools and Guardrail policy

## Why
Ruben decided on 29 Dec 2026 that every page in every Conduction app becomes manifest config over the shared nc-vue page types and widgets. A fleet audit found two Hermiq pages that the shared types can express, or nearly: `McpTools` on `/mcp-tools` and `GuardrailPolicy` on `/guardrail-policy`. Both are routed `type: "custom"` pages today.

## What changes
- `McpTools` becomes a `type: "index"` page over the endpoint source: rows from `GET /api/agents/tools`, columns Tool, Description and Provided by, and a header action that opens the custom tools page. `src/views/McpTools.vue` is deleted.
- `GuardrailPolicy` stays custom for now. The shared form page cannot read the record it edits from an app endpoint and save it back, so the conversion waits on ConductionNL/nextcloud-vue#3792.

## Impact
- `src/manifest.json`, `src/customComponents.js`, `src/views/McpTools.vue` (removed).
- Tests: `tests/vitest/mcp-tools-manifest-page.spec.js` (new); the old component tests are removed from two specs.
- No backend change; `AgentsController::tools` keeps its rights check and answer.
