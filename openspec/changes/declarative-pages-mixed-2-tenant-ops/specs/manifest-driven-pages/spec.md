## ADDED Requirements

### Requirement: The Tenant ops page is a declared dashboard page

The `TenantOps` page on `/tenant-ops` SHALL be a manifest `type: "dashboard"` page whose widgets are the cost guardrails, the model policy and the access review, and SHALL NOT be a routed `type: "custom"` page. It SHALL stay visible to organisation owners and instance admins only.

#### Scenario: The Tenant ops page is a declared dashboard page

- GIVEN the page `TenantOps` on `/tenant-ops`
- WHEN the manifest is read
- THEN it is `type: "dashboard"` and mounts the budgets, model policy and access review widgets in that order
- AND `TenantOps` is no longer registered as a page component

#### Scenario: Every function of the old page is still reachable

- GIVEN an organisation owner
- WHEN they open Tenant ops
- THEN they can add, edit and delete a budget, read and change the model policy, and review, mark reviewed and reassign agents
- AND a member who is not an owner or admin sees the "Organisation admins only" message
