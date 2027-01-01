# Tasks

- [ ] Bump `@conduction/nextcloud-vue` to a release carrying `CnCompareWidget` (2.313.0-dev.97 or newer) and ConductionNL/nextcloud-vue#3739, #3767 and #3775.
- [x] `GET /api/runs/{id}`: one run through `RunCompareService::visibleRun` (404 for an unseen run or a dry run), with a route, a controller method and a unit test.
- [ ] `RunCompare`: declare as a dashboard page with a `compare` widget (endpoint sides from `?left=` and `?right=`) and the lined-up steps.
- [ ] Delete `RunCompare.vue` and any CSS that is no longer used, and update or remove its specs.
- [ ] Spec delta scenarios, then a test or manifest assertion for each.
