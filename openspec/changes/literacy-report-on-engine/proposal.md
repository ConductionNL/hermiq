# Literacy report on the engine

## Why

Hermiq computes the "Working with AI" report itself: `Service/Literacy/LiteracyReport`
(224 lines) reads completions, groups them per person, writes the CSV and computes the
article 4 evidence. OpenRegister's report engine already counts, groups, exports
(csv, xlsx, ods, html, pdf) and schedules reports under the reader's own rights. Keeping
a second implementation here means two places to fix and no schedule or export formats
for this report.

## What changes

- The report becomes the template `ai-literacy`, shipped by hermiq as a seed object in
  OpenRegister's `report-templates` register.
- The screen, the route and the exports read the engine's render.
- `LiteracyReport`, `LiteracyReportInterface`, their routes and tests are removed.

## Out of scope

- The article 4 control status (`satisfied`, `partial`, `unevidenced`). It stays computed,
  never set by hand (REQ-AILIT-003); see design.md for where it is computed after this change.

## Story

ConductionNL/hermiq#2657 (epic ConductionNL/.github#1208, HE-3).
