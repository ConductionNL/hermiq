# Delta for manifest-driven-pages

## ADDED Requirements

### Requirement: The RunCompare page is manifest config over the shared compare widget

The two-run comparison SHALL be declared in `src/manifest.json` as a dashboard page with a two-record compare widget, not as a `type: "custom"` page.

#### Scenario: The compare page is declared, not routed to a custom view

- GIVEN the page `RunCompare` on `/runs/compare`
- WHEN it loads
- THEN the manifest declares it with a compare widget over the two runs named by `?left=` and `?right=`, and `RunCompare` is no longer a routed custom page

#### Scenario: Every function of the old page is still reachable

- GIVEN any function the page offers today (the two runs' details, the lined-up tool steps with their difference marks, the different-agents note, the back link to the run list)
- WHEN the new page is live
- THEN it is reachable from the page, and a run the caller may not see still reads as not found, with the same rights check as `GET /api/runs/compare`
