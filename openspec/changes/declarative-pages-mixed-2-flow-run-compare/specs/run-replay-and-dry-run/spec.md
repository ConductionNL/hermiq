## MODIFIED Requirements

### Requirement: A person can compare two runs of a flow node by node (REQ-RCMP-003)
The comparison page is declared in the manifest as a compare widget over the `flowRuns` source, not a hand-written view.

#### Scenario: The page is declared, not hand-written
- **GIVEN** the page `FlowRunCompare` on `/flow-runs/compare`
- **WHEN** it loads
- **THEN** the manifest declares it as a compare widget over the flowRuns source
- **AND** `FlowRunCompare` is no longer a routed `type: "custom"` page

#### Scenario: Every function stays reachable with the same rights
- **GIVEN** any function `FlowRunCompare` offers today
- **WHEN** the new page is live
- **THEN** it is still reachable from the page, with the same rights check
