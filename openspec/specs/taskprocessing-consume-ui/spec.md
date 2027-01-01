# taskprocessing-consume-ui Specification

## Purpose
An admin picks the LLM provider hermiq uses for its background work, including Nextcloud's own TaskProcessing, from the admin settings page, and reads the current configuration without any secret being sent back to the browser.

## Requirements

### Requirement: Admins can read the current LLM provider configuration without exposing secrets

The system MUST expose an admin-only `GET /api/settings/llm` endpoint that returns
the current `hermiq.llm` configuration. Every stored credential field MUST be
replaced by a boolean "is set" flag in the response — a stored API key MUST NOT be
returned to the browser. The endpoint MUST be reachable only by a user authorized
for the Hermiq admin settings panel.

#### Scenario: Reading the config masks stored credentials

@e2e exclude covered by LlmSettingsControllerTest::testGetMasksCredentials (phpunit)


- **GIVEN** `hermiq.llm` has a non-empty `openaiConfig.apiKey`
- **WHEN** an authorized admin calls `GET /api/settings/llm`
- **THEN** the response MUST report the OpenAI key as a boolean set-flag of `true`
- **AND** the response MUST NOT contain the literal stored key value

#### Scenario: Reading the config reports which provider is selected

@e2e exclude covered by LlmSettingsControllerTest::testGetReportsTheSelectedChatProvider (phpunit)


- **GIVEN** `hermiq.llm.chatProvider` is `nextcloud`
- **WHEN** an authorized admin calls `GET /api/settings/llm`
- **THEN** the response MUST report `chatProvider` as `nextcloud`

### Requirement: Admins can select any supported chat provider, including nextcloud

The system MUST expose an admin-only `PATCH /api/settings/llm` endpoint that updates
the `hermiq.llm` configuration with PATCH (merge) semantics. It MUST reject a
`chatProvider` value that is not one of `LlmSettingsHandler::ALLOWED_CHAT_PROVIDERS`
(`openai`, `ollama`, `fireworks`, `nextcloud`) with an unprocessable-entity status,
and MUST NOT overwrite a previously-stored credential with an empty-string value
submitted in the patch.

#### Scenario: Selecting the nextcloud provider persists it

@e2e exclude covered by LlmSettingsControllerTest::testUpdateAcceptsNextcloudProvider (phpunit)


- **GIVEN** an authorized admin
- **WHEN** they `PATCH /api/settings/llm` with `chatProvider: "nextcloud"`
- **THEN** the merged, persisted configuration MUST have `chatProvider` = `nextcloud`

#### Scenario: An unknown provider is rejected

@e2e exclude covered by LlmSettingsControllerTest::testUpdateRejectsUnknownProvider (phpunit)


- **WHEN** an authorized admin `PATCH`es `chatProvider: "bogus"`
- **THEN** the endpoint MUST respond with HTTP 422
- **AND** it MUST NOT persist the change

#### Scenario: A blank credential does not wipe a stored key

@e2e exclude covered by LlmSettingsControllerTest::testUpdateDropsBlankCredential and LlmSettingsHandlerTest::testUpdateMergesPatchStyle (phpunit)


- **GIVEN** `hermiq.llm.openaiConfig.apiKey` is already set
- **WHEN** an authorized admin `PATCH`es an `openaiConfig.apiKey` of `""`
- **THEN** the previously-stored key MUST be preserved

#### Scenario: An admin runs the agents on a local Ollama server

- **GIVEN** an authorized admin and an Ollama server at `http://ollama.intern:11434` serving `qwen2.5`
- **WHEN** they `PATCH /api/settings/llm` with `chatProvider: "ollama"`, that URL and that model
- **THEN** the persisted configuration MUST have `chatProvider` = `ollama`
- **AND** the next chat turn MUST be answered by that server, with no request to a commercial provider
- @e2e exclude needs an Ollama server on the network; the settings half is covered by LlmSettingsControllerTest::testUpdateAcceptsALocalOllamaServer (the patch reaches the handler and the answer carries provider, URL and model, phpunit) and the driver half by ProviderFactoryTest::testOllamaDriverWithAgentModelOverride (an ollama configuration builds an OllamaChat driver on the configured model, phpunit). Not covered: a real turn answered by a live server, and the absence of any commercial request
