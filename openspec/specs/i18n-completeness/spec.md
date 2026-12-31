# i18n-completeness Specification

## Purpose
Hermiq ships every user-facing string in Dutch as well as English: the Dutch locale file covers every English key and carries nothing else, so a Dutch-speaking user never meets an untranslated screen.

## Requirements

### Requirement: Every English translation key MUST have a non-empty Dutch translation
The system's `l10n/nl.json` MUST contain a non-empty translation for every key present in
`l10n/en.json`.

#### Scenario: A user sets their Nextcloud language to Dutch
@e2e exclude covered in part by DutchCatalogueParityTest::testEveryEnglishKeyHasADutchValue (phpunit, seen failing once with a Dutch value emptied): every key of l10n/en.json has a non-empty value in l10n/nl.json, so no string can fall back to English; the rendering in a signed-in Dutch session is not asserted
- **GIVEN** a user with language preference `nl`
- **WHEN** the user views any Hermiq page whose strings are declared in `l10n/en.json`
- **THEN** every one of those strings MUST render in Dutch, not silently fall back to
  English
- @e2e exclude every string of every page is too wide for a browser test; the data it renders from is covered by DutchCatalogueParityTest::testEveryEnglishKeyHasADutchValue (every English key has a non-empty Dutch value, phpunit), `npm run test:l10n` (every `t()` call in src has an English key) and `npm run check:l10n-js` (the browser catalogue matches its source). Not covered: a live page in a Dutch session

#### Scenario: An auditor diffs the two locale files
- **GIVEN** `l10n/en.json` and `l10n/nl.json`
- **WHEN** the set of keys in `en.json` is compared against `nl.json`
- **THEN** there MUST be zero keys present (non-empty) in `en.json` and missing/empty in
  `nl.json`
- @e2e exclude covered by DutchCatalogueParityTest::testEveryEnglishKeyHasADutchValue (phpunit)

### Requirement: The Dutch locale file MUST NOT carry keys unrelated to shipped product strings
`l10n/nl.json` MUST NOT contain translation keys that have no corresponding key in
`l10n/en.json` (e.g. leftover app-template scaffold strings).

#### Scenario: An auditor inspects `l10n/nl.json` for orphan keys
- **GIVEN** `l10n/nl.json`
- **WHEN** each of its keys is checked against `l10n/en.json`
- **THEN** every key MUST have a matching key in `l10n/en.json`
- @e2e exclude covered by DutchCatalogueParityTest::testNoDutchKeyIsOrphaned (phpunit)
