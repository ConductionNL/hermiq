# Delta for manifest-driven-pages

## ADDED Requirements

### Requirement: The Runs page is manifest config over the shared index type

The cross-agent run list SHALL be declared in `src/manifest.json` as an index page over the runs endpoint, not as a `type: "custom"` page.

#### Scenario: The run list loads from the runs endpoint

- GIVEN the page `Runs` on `/runs`
- WHEN it loads
- THEN the manifest declares it as `type: "index"` over `entitySource: "endpoint"` at the runs endpoint, and `Runs` is no longer a routed custom page

#### Scenario: Every function of the old page is still reachable

- GIVEN any function the Runs page offers today (filter by agent or status, narrow to one schedule, compare two runs, compare flow runs)
- WHEN the new page is live
- THEN it is reachable from the page, with the same rights check
