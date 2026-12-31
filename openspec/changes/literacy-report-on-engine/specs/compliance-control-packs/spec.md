## MODIFIED Requirements

### Requirement: An organisation admin sees completion and may require the course (REQ-AILIT-002)

The system MUST show an organisation admin completion per person and group with a CSV export. The figures and every export format MUST come from the report engine's template `ai-literacy`, rendered with the reader's own rights; the app MUST NOT carry report code of its own. When the organisation requires the course, the system MUST refuse to start a chat, a run by hand or a Talk session with an agent for a person who has not completed the current lessons, with a link to the course. Scheduled and flow runs MUST NOT be blocked by it.

#### Scenario: The template gives the same figures
- GIVEN a fixture of lessons, completions and sessions, and the figures the former literacy report produced for it
- WHEN the template `ai-literacy` renders through the engine for the same organisation
- THEN every figure equals the former output, or the design names the deliberate difference
- @e2e exclude an engine render with no screen of its own; asserted by a PHPUnit parity test on the fixture

#### Scenario: The screen and the route read the engine
- GIVEN the literacy report in hermiq
- WHEN an organisation admin opens it or asks for its figures or an export
- THEN the figures come from the engine's render, and the exports and schedules are the engine's
- @e2e exclude the figures and exports are the engine's; hermiq adds only the screen over them

#### Scenario: The app's own report code is gone
- GIVEN hermiq main after this change
- WHEN the tree is searched for `LiteracyReport` and `LiteracyReportInterface`
- THEN neither exists and the former report routes answer from the engine render
- @e2e exclude a source-tree assertion with no screen
