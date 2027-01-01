# Proposal: the FlowRunCompare page is manifest config

## Why
`FlowRunCompare` (`/flow-runs/compare`) is a hand-written `type: "custom"` page. The fleet declares pages as manifest config over shared widgets, so the page shares the header, actions and cards of every other page.

## What changes
- The page is declared in `src/manifest.json` with the shared `compare` widget (`CnCompareWidget`) over the `flowRuns` source, with `pick` on so each side offers a run to load.
- `src/views/FlowRunCompare.vue` and its registry entry are removed once every function it offers is reachable from the declared page.
- `@conduction/nextcloud-vue` is bumped to a release that carries the compare widget.

## Open points found while reading the code
- The old view compares two runs node by node; `CnCompareWidget` compares `fields` of two records. The declared page needs the node-level fields (status, duration, output per node) named in `content.fields`, or a flattened read model from the existing `flowRuns` source.
- The old view picks a flow first (`?flow=<uuid>`), then two runs of it. The widget's `options` must be filtered by the chosen flow.
- Runs.vue links to this route with `?left=&right=`; the link keeps working through `idParam`.
