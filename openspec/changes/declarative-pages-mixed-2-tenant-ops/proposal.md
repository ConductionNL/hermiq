# The Tenant ops page is manifest config

`TenantOps` on `/tenant-ops` is a routed `type: "custom"` page (`src/views/TenantOps.vue`, 1,120 lines). It has three sections, which are the units of this change:

1. **Cost guardrails**: the organisation's budgets, with an Add budget dialog and edit and delete per budget.
2. **Model policy**: the models an organisation's agents may use, with the instance default, and the refusals the server answers with.
3. **Access review**: a table of every agent with its owner, acting user, last run and capability summary, a Mark reviewed attestation and a Reassign action for agents flagged after offboarding.

The whole page is shown only to organisation owners and instance admins, through the backend `can_manage_killswitch` capability read with loadState.

## Approach

Each section becomes a registered widget (`TenantOpsBudgetsWidget`, `TenantOpsModelPolicyWidget`, `TenantOpsAccessReviewWidget`) that keeps its own calls and refusals. The page becomes a manifest `type: "dashboard"` page that mounts the three widgets in that order, with the capability check as the page's rights check. `TenantOps.vue` and its `type: "custom"` entry are removed. Each function of the old page gets a test or a manifest assertion.

## Out of scope

Incidents, the per-tenant audit export and Retention already live on the Compliance page; guardrail policy administration is on the Settings page. This change does not move them.
