# Run compare as a declared page

## Why

`RunCompare` on `/runs/compare` is a routed `type: "custom"` page (`RunCompare.vue`, about 320 lines). It reads `GET /api/runs/compare?left=&right=` and hand-draws two run summaries side by side and a table of the tool steps lined up, with a mark per row. The shared chrome (header, actions, tabs) is not used. The story is hermiq#3281, split from hermiq#3010.

## What the library offers

`@conduction/nextcloud-vue` 2.313.0-dev.97 carries `CnCompareWidget`, registered as the `compare` widget type: two records or two endpoint answers in a field table, with what differs marked. A side can be `{ endpoint }`, with `{name}` placeholders filled from the route params and then its query, so `?left=` and `?right=` on the page address reach it. With `pick: true` each side offers options to load another record. The app pins dev.96 today; the bump is the first task.

## Where the widget and the page differ

- The widget compares **fields** of two answers. The page also lines up the **tool steps** of the two runs and marks each row `same`, `only-left`, `only-right` or `different-outcome`. That alignment is computed on the server in `RunCompareService`, and the widget's per-item list comparison does not give the same marks.
- The widget loads each side from its own endpoint. `GET /api/runs/compare` answers both sides in one body, with the comparison. A per-side read needs a single-run endpoint (now on this branch) with the same visibility rule as `compare` (`RunCompareService::visibleRun`: a run the caller may not see, or a dry run, answers 404).
- The summary line and the "these runs are of different agents" note have no widget slot.

## What changes

- Bump `@conduction/nextcloud-vue` to a release with `CnCompareWidget` (dev.97 or newer).
- `GET /api/runs/{id}` (done on this branch) answers one run through `RunCompareService::visibleRun`, so each side of the widget is an endpoint side and the rights check is the one `compare` has.
- `RunCompare` becomes a `type: "dashboard"` page whose widgets are a `compare` widget over the fields (agent, started, duration, status, trigger, agent version, provider and model) and a table widget over the lined-up steps from `GET /api/runs/compare`. The page keeps the `?left=&right=` address and its back link to `/runs`.
- `RunCompare.vue`, its styles and its specs go, or the view shrinks to the registered widget that draws the step table if no shared widget does it (decided when the first task lands).

## Impact

`src/manifest.json`, `src/customComponents.js`, `package.json`, `lib/Controller/AnalyticsController.php` and `appinfo/routes.php` (one read route), `tests/vitest/run-compare-views-render.spec.js`, `tests/run-compare.spec.js`. Spec `run-replay-and-dry-run`: the compare requirement names the declared page.

## As built

The page is one `compare` widget. The tool steps are a field of the two run reads, so the widget marks a differing step item by item; the server-side alignment (`same`, `only-left`, `only-right`, `different-outcome`), the summary line and the different-agents note are not carried over. If a reviewer wants the lined-up table back, it is a gap story in nextcloud-vue (a table widget over an endpoint that answers rows) rather than a hand-written view.
