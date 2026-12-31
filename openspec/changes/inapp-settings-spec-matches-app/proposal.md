# Proposal: the settings pages and the inapp-settings-section spec agree

## Why
The spec described a tabbed Settings page and an Algorithm register with Publish and Withdraw
actions. The app has a settings foldout in the navigation, a read-only Algorithm register index
over `agentaifeature` with no risk filter, and an MCP tools entry at the top level. The scenarios
could not be tested because the code did not do what they said.

## What changes
- The spec describes the settings foldout (`section: settings`, ADR-044) instead of tabs.
- The `McpTools` menu entry moves into the settings foldout (route `/mcp-tools` unchanged).
- The Algorithm register page filters on `riskCategory: high`.
- The spec names the AI feature register rows as the home of Publish and Withdraw; the Algorithm
  register stays a read-only index.

## Out of scope
Publish and withdraw behaviour, the Guardrail policy and Tenant ops requirements.
