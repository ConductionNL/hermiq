## ADDED Requirements

### Requirement: An answer names where each source came from (REQ-PUBCHAT-005)

Every source of a public answer MUST name the `register` and `schema` it was read from, next to its `title` and
`url`, so a sibling app can admit and label a source by its kind without guessing from its address.

#### Scenario: A portal labels a source by its kind
- GIVEN an app channel whose scope holds the portal's published pages
- WHEN a visitor's question is answered from the page "Bulky waste"
- THEN the answer's source is `{title: "Bulky waste", url: …, register: "portaliq", schema: "page"}`
- AND the kept conversation turn names the same source the same way
- @e2e exclude in-process PHP contract, covered by PHPUnit
