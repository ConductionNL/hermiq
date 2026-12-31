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

### Requirement: The Guardrail policy page is manifest config

The system MUST render the Guardrail policy pages as manifest pages over hermiq's guardrail-policy endpoints: an index page over `GET /apps/hermiq/api/guardrail-policies` (rows at `policies`) with the organisation (or "Instance default") and whether the policy is enabled, and a form page per policy that loads it from `GET /apps/hermiq/api/guardrail-policies/{id}` (record at `policy`) and saves it with `PUT` to the same address. Reading one policy is checked like writing it: only an organisation owner or an instance admin who may administer the policy's organisation reads it; anyone else reads the refusal's message. A page reached from "Add a policy" on the index page creates a policy with `POST /apps/hermiq/api/guardrail-policies`; its organisation choice lists the organisations the caller governs that have no policy yet, read from `GET /apps/hermiq/api/guardrail-policies/organisations`. No routed custom component renders these pages.

#### Scenario: An administrator opens one policy
- GIVEN an instance admin and a stored policy for an organisation
- WHEN the admin opens that policy's page
- THEN the form shows the policy's own filters, tool policy and enabled state, also when the policy is disabled
@e2e exclude covered by tests/Unit/Controller/GuardrailPolicyControllerShowTest.php 'testAnAdminReadsThePolicyAsTheListShapesIt' and tests/Unit/Service/GuardrailPolicyServiceTest.php 'testDescribeAnswersThePolicysOwnValues'.

#### Scenario: Someone who may not administer the policy
- GIVEN a signed-in user who neither owns the policy's organisation nor is an instance admin
- WHEN they open that policy's page
- THEN the page shows "Guardrail policy administration is available to organisation owners and instance admins." and no form
@e2e exclude covered by tests/Unit/Controller/GuardrailPolicyControllerShowTest.php 'testSomeoneWhoMayNotAdministerItReadsTheRefusal'.

#### Scenario: A policy that does not exist
- GIVEN a policy id that matches no stored policy
- WHEN its page loads
- THEN the page says the record could not be loaded
@e2e exclude covered by tests/Unit/Controller/GuardrailPolicyControllerShowTest.php 'testAnUnknownPolicyIsNotFound'.

#### Scenario: An organisation owner creates their organisation's policy
- GIVEN a signed-in user who owns two organisations, one of which already has a policy
- WHEN they choose "Add a policy" on the Guardrail policy page
- THEN the new policy page offers only the organisation without a policy, and saving creates its policy
@e2e exclude covered by tests/Unit/Controller/GuardrailPolicyControllerOrganisationsTest.php 'testOffersTheGovernedOrganisationsWithoutAPolicy' and tests/vitest/guardrail-policy-manifest-page.spec.js 'create a policy for an organisation the caller governs that has none yet'; the field reads its options through nextcloud-vue's optionsEndpoint (ConductionNL/nextcloud-vue#3890).
