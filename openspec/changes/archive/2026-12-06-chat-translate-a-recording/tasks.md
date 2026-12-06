# Tasks: chat-translate-a-recording

Kind: code. Size M. Row `hermiq:dm-speech-translate`.

## Implementation tasks

### Task 1: The translation chain and its record
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-the-languages-and-engines-used-are-recorded-req-strn-002`
- **files**: `lib/Service/Speech/TranslationChain.php`, `lib/Service/Speech/SpeechClient.php`, `lib/Service/Llm/ProviderFactory.php`
- **acceptance_criteria**:
  - GIVEN an Arabic recording and target `nl` WHEN the chain runs THEN it returns transcript, translation, audio and a record naming both languages and all three engines
  - GIVEN no voice for the target WHEN the chain runs THEN it stops after the translation and says so
- [x] Implement
- [x] Test (PHPUnit with a fake sidecar and a fake provider)

### Task 2: The feature, its residency and the pre-start notice
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-the-translation-step-follows-the-features-provider-rules-req-strn-003`
- **files**: `lib/Repair/SeedAiFeatures.php`, `lib/Service/Llm/ProviderFactory.php`, `lib/Controller/SpeechController.php`
- **acceptance_criteria**:
  - GIVEN `speech-translation` requires `on-premise` and binds a hosted provider WHEN a translation starts THEN it is refused before any text is sent
  - GIVEN the feature is not acknowledged WHEN a translation starts THEN it is refused with the feature named
- [x] Implement
- [x] Test (PHPUnit on `generateText()` with an AI feature, and on the refusal order)

### Task 3: The route, the saved file and its mark
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-a-person-can-translate-a-recording-and-hear-the-result-req-strn-001`
- **files**: `appinfo/routes.php`, `lib/Controller/SpeechController.php`, `lib/Settings/hermiq_register.json`
- **acceptance_criteria**:
  - GIVEN a `fileId` the caller can read WHEN posted with a target THEN a WAV tagged "Agent authored" is saved under `Hermiq/Translations`
  - GIVEN a `fileId` the caller cannot read WHEN posted THEN the answer is 404
- [x] Implement
- [x] Test (PHPUnit; Newman with an upload and with a Files id)
  - 2026-11-24: PHPUnit `SpeechTranslationControllerTest` in; Newman folder "Translate a recording" in `tests/integration/hermiq.postman_collection.json` (fixture `tests/integration/fixtures/opname-newman.wav`) written, runs in nightly (UNBLOCK rule 3): no recording answers 400, a Files id the caller cannot read 404; an upload and a Files id are taken, and with the speech sidecar a spoken result lands under `Hermiq/Translations` (without it the service's 409/422/502 refusal is accepted). Not verified against a live instance here.

### Task 4: The voice map in admin settings
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-a-person-can-translate-a-recording-and-hear-the-result-req-strn-001`
- **files**: `lib/Controller/Settings/SpeechVoiceSettingsController.php`, `appinfo/routes.php`, `src/views/AdminRoot.vue`, `src/modals/SpeechVoiceMapModal.vue`
- **acceptance_criteria**:
  - GIVEN an administrator WHEN they map `fr` to a voice THEN `speech_voices` holds it, and a non-admin gets 403 on the route
- [x] Implement
- [x] Test (PHPUnit on the controller auth; Playwright on the modal)
  - 2026-11-24: PHPUnit `tests/Unit/Controller/Settings/SpeechVoiceSettingsControllerTest.php` in; Playwright `tests/e2e/spec-coverage/speech-voice-map.spec.ts` written, runs in nightly (UNBLOCK rule 3): the administrator maps `fr` to `ff_siwis` in the modal and the stored map and the section show it; removing it drops it; the map found before the run is put back. Not verified against a live instance here.

### Task 5: The chat action and the result turn
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-a-person-can-translate-a-recording-and-hear-the-result-req-strn-001`
- **files**: `src/modals/TranslateRecordingModal.vue`, `src/views/Chat.vue`, `src/api/speech.js`, `l10n/en.json`, `l10n/nl.json`
- **acceptance_criteria**:
  - GIVEN a session on `/chat` WHEN a person translates a file from Files THEN two turns appear with transcript, translation, player and the languages line
- [x] Implement
- [x] Test (Playwright under `tests/e2e/spec-coverage/speech-translate.spec.ts` with the sidecar stubbed)
  - 2026-11-21: `tests/e2e/spec-coverage/speech-translate.spec.ts` written from the scenarios (seeded objects and `page.route` stubs where a model, sidecar or Talk is needed); not run here, it needs a running Nextcloud.
  - 2026-11-24: written, runs in nightly (UNBLOCK rule 3); not verified against a live instance here.

### Task 6: The TaskProcessing provider behind a class check
- **spec_ref**: `openspec/specs/speech-services/spec.md#requirement-other-apps-can-use-the-chain-through-taskprocessing-where-nextcloud-defines-it-req-strn-004`
- **files**: `lib/TaskProcessing/AudioToAudioTranslateProvider.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN the task type class is absent WHEN the app registers THEN no provider is registered and nothing throws
  - GIVEN it is present WHEN a task runs with a `File` input THEN `audio_output` holds the spoken translation
- [x] Implement
- [x] Test (PHPUnit with the class present and absent)

## Verification
- [x] `openspec validate chat-translate-a-recording --type change --strict` passes
  - 2026-11-21: valid under `@fission-ai/openspec@1.2.0`, the version hydra's apply loop pins.
- [x] PHPUnit, Newman and the Playwright file run, exit codes read
  - 2026-11-29, sandbox Nextcloud 34 on PostgreSQL 16, OpenRegister main (2.2.0-dev.66), hermiq development, no speech sidecar: PHPUnit on the change's six test classes (`TranslatedAudioFilesTest`, `TranslationChainTest`, `SpeechVoiceMapTest`, `SpeechVoiceSettingsControllerTest`, `SpeechTranslationControllerTest`, `AudioToAudioTranslateProviderTest`) 38/38, exit 0; Newman folder "Translate a recording" 8 requests, 11/11 assertions, exit 0 (both translate calls answer 409 with a code, the speech service being absent, which the collection accepts); Playwright `tests/e2e/spec-coverage/speech-translate.spec.ts` 3/3 passed, exit 0. The live check with the sidecar below stays open.
- [x] A live check on the dev instance with the speech sidecar: translate a short English clip into French and play it
  - 2026-12-06, live-2, on a sandbox instead of the dev instance (same chain, reproducible): Nextcloud 34.0.6, PostgreSQL 16, OpenRegister main, hermiq development; the speech sidecar is the pinned `ghcr.io/speaches-ai/speaches:latest-cpu@sha256:21e3df06...` from `exapp/speech-runner/deploy`, offline, models primed into its cache (`Systran/faster-whisper-base`, `speaches-ai/Kokoro-82M-v1.0-ONNX`), on 127.0.0.1:8000 (the defaults); translation step on Qwen2.5-7B-Instruct served locally as an OpenAI-compatible provider. AI feature `speech-translation` acknowledged and enabled; voice map `fr` -> `ff_siwis` through `PUT /api/settings/speech-voices`.
  - Clip: 11.5 s of English ("Hello, this is a short test of the translation feature. The meeting starts at nine tomorrow morning.", synthesised with Kokoro `af_heart`). `POST /api/speech/translations` (upload, en -> fr) answered in 11.6 s: transcript identical to the script, translation "Bonjour, c'est un test court de la fonction de traduction. La réunion commence à neuf demain matin.", spoken true, saved as `Hermiq/Translations/en-to-fr-2026-12-06-122256.wav` (WAV, 24 kHz mono, 5.4 s); the record names faster-whisper base, openai-compatible / qwen2.5-7b-instruct, Kokoro and `ff_siwis`.
  - Played: the file downloaded from Files over WebDAV decodes as 5.4 s of audio, and whisper, given no language, detects French and hears "Bonjour, c'est le test cours de la fonction de traduction, la réunion commence à neuf de mématé." (the voice is a French one; the last word is the base model's ear).
