# Tasks: literacy-report-on-engine

- [x] Write the OpenSpec change (proposal, design, spec delta, tasks)
- [x] Settle the current-version difference (design, difference 1) and ship it: `current` flag, its writer and the lesson-save clearing (`LiteracyLessonVersionListener`)
- [x] Define the template `ai-literacy` as a seed object in hermiq's register configuration (`components.objects`; engine has no distinct count, see design)
- [x] Parity test: the former `LiteracyReport` figures against the template on a fixture (`EngineFiguresTest`, the engine replaced by a counting stand-in; a render on a live stack is still to be compared)
- [x] Point the screen, the route, the exports and the schedules at the engine (`EngineFigures` renders the template; the CSV is the engine's)
- [x] Remove `LiteracyReport` and its tests (the contract `LiteracyReportInterface` stays as the seam the controller and the compliance evidence call; its routes answer from the engine)
- [x] Backfill `current` on completions stored before the flag (`BackfillLiteracyCompletionCurrent`, registered in info.xml, hermiq#2914)
