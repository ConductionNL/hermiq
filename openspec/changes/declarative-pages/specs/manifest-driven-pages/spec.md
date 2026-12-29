## ADDED Requirements

### Requirement: McpTools renders as an index page over the tools endpoint

The system MUST render `/mcp-tools` as a `type:"index"` manifest page with
`entitySource:"endpoint"` reading `/apps/hermiq/api/agents/tools` (rows at
`results`), with the columns `name` (Tool), `description` and `app` (Provided by),
no add button and no row selection, and a header action "Add a custom tool" that
navigates to `CustomTools`. No routed custom component renders the page.

#### Scenario: Listing the MCP tools
- GIVEN apps that register MCP tools are installed
- WHEN a user opens `/mcp-tools`
- THEN the page lists one row per tool with its name, description and the app that provides it
@e2e exclude covered by tests/vitest/mcp-tools-manifest-page.spec.js 'reads its rows from the agents tools endpoint the route table serves' and 'lists each tool by name with its description and providing app, read-only' (vitest over the manifest; the rows come from CnIndexPage's endpoint source, tested in nextcloud-vue).

#### Scenario: No tools available
- GIVEN no app registers an MCP tool
- WHEN a user opens `/mcp-tools`
- THEN the page shows "No MCP tools available"
@e2e exclude covered by tests/vitest/mcp-tools-manifest-page.spec.js 'lists each tool by name with its description and providing app, read-only' (vitest over the manifest).

#### Scenario: Going to the custom tools
- GIVEN the MCP tools page is open
- WHEN the user triggers "Add a custom tool"
- THEN the browser navigates to the custom tools page
@e2e exclude covered by tests/vitest/mcp-tools-manifest-page.spec.js 'still links to the custom tools page, which is a manifest page' (vitest over the manifest).
