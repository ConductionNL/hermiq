## Tasks

- [ ] Check that `@conduction/nextcloud-vue` in `package.json` carries ConductionNL/nextcloud-vue#3739, #3767 and #3775; bump it if not.
- [ ] Extract `TenantOpsBudgetsWidget` (cost guardrails) from `TenantOps.vue`, with its specs.
- [ ] Extract `TenantOpsModelPolicyWidget` (model policy) from `TenantOps.vue`, with its specs.
- [x] Extract `TenantOpsAccessReviewWidget` (access review, Mark reviewed, Reassign) from `TenantOps.vue`, with its specs.
- [ ] Declare `TenantOps` as a dashboard page mounting the three widgets, behind the same capability check.
- [ ] Delete `TenantOps.vue`, its `type: "custom"` entry and the CSS that is no longer used.
- [ ] Manifest assertions: page type, widget order, registry entries, capability gate.
