# Design: literacy report on the engine

## The figures today

`LiteracyReport::overview()` returns, per person with at least one completion in the
organisation, `done` (distinct lessons finished at the current version, in either language),
`total` (the number of lessons) and `complete` (`done === total`, total above 0).
`csv()` writes the same rows. `evidence()` counts the people with an `agentsession` updated in
the last 90 days who are complete.

## Mapping onto the template

| Today | Template section |
| --- | --- |
| rows per person | `completionPerPerson`: grouped by `userId` on `literacycompletion`, metric `count_distinct` of `lessonSlug` |
| `total` | `lessons`: total, `count_distinct` of `slug` on `literacylesson`, filter `locale: en` |
| organisation scope | the template's `dataSource.filters` carries the `organisation` parameter |
| CSV | the engine's csv writer, no own CSV code (the engine already quotes formula leads) |
| recent agent users | `recentAgentUsers`: total, `count_distinct` of `userId` on `agentsession`, `dateField` `_updated`, period the last 90 days |

## Deliberate differences, to settle before the old code is removed

1. **Current version only.** `done` counts a completion only when `lessonVersion` is at least the
   lesson's current version. A filter cannot compare against another schema's value. Options:
   (a) the completion object carries `current: true`, cleared by the lesson save when the lesson's
   version rises (a lifecycle on the lesson schema, no service code); (b) the template counts all
   versions and the difference is named here. Recommendation: (a), because REQ-AILIT-001 says a new
   lesson version shows as not done.
2. **Two languages.** A person may finish a lesson in `en` and another in `nl`; `done` counts
   distinct `lessonSlug` across both. `count_distinct` over `lessonSlug` gives the same.
3. **Evidence status.** `satisfied`, `partial` and `unevidenced` are a rule over two engine figures
   (recent users, and recent users who are complete). The status keeps being computed at read time
   in the compliance seam from the engine's figures, never stored: a template is a counting tool and
   holds no thresholds.
4. **Rights.** The old code reads with `_rbac: false`; the organisation admin check sits in the
   controller. The engine reads with the caller's rights, so an organisation admin needs read
   rights on the completion schema; the register's authorisation grants them.

## Parity test

A fixture of lessons, completions and sessions with the figures `LiteracyReport` produces (kept as
JSON in `tests/Fixtures/`) is rendered through the template and compared figure by figure. The test
is written before the old class is deleted and keeps the fixture after.

## Engine limits found while writing the template (27 Dec 2026)

The report engine's metrics are count, sum, avg, min, max and, since openregister#17265, `count_distinct`. The template counts distinct `lessonSlug` per person and distinct `slug` for the lesson total, so a person who answers one lesson in both languages, or twice, is counted once. There is no relative period: the 90-day window is a render-time period on `_updated`, not a template property.

## Difference settled in the adapter (27 Dec 2026)

5. **CSV.** The CSV is the engine's csv writer over all three sections of the template. It no longer has the single table `userId,done,total,complete`; the people per lesson count come as the section `Lessons completed per person` with the lesson total as its own section. The JSON rows of the overview keep their shape, so the screen is unchanged.
6. **Retired lessons.** The engine counts every distinct `lessonSlug` of a person's current completions, also one whose lesson has since been removed; the former code counted only lessons that exist. The seeded course has no removed lesson, and the template cannot join another schema.
7. **Filter on `_organisation`.** Rendered on a live stack the template found nothing with a filter on `organisation`: the engine reads the object's `_organisation` column. The template filters on that column, and needs OpenRegister's report-templates schema 1.0.2 (ConductionNL/openregister#19329), which accepts `count_distinct` and stores `parameters`. Live render for a fixture of two organisations: alice 5 of 6 (a lesson done in both languages counts once), bob 1 of 6, the other organisation and an outdated completion left out, 3 recent agent users counted.
