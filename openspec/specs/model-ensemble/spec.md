# model-ensemble Specification

## Purpose
TBD - created by archiving change models-several-models-per-turn. Update Purpose after archive.
## Requirements
### Requirement: An agent owner can switch on ensemble answers (REQ-MENS-001)

An `Agent` MAY carry `ensemble` with two or three reference models, each a provider and model pair. Hermiq MUST refuse to save a reference model that the organisation's effective model policy does not allow.

#### Scenario: An agent owner sets up an ensemble
@e2e tests/e2e/spec-coverage/models-several-models-per-turn.spec.ts
- GIVEN an agent owner editing the agent "Beleidsadviseur" in the agent form
- WHEN they switch on "Answer with several models", pick `anthropic` `claude-opus-4-8` and `ollama` `qwen2.5` as reference models and save
- THEN the agent shows "Ensemble: 2 reference models" and the form states "Each answer costs up to four model calls."

#### Scenario: A reference model outside the policy is refused
@e2e tests/e2e/spec-coverage/models-several-models-per-turn.spec.ts
- GIVEN an organisation whose policy allows only `ollama`
- WHEN the agent owner picks `openai` as a reference model and saves
- THEN the save is refused with "This model is not allowed by your organisation's model policy." and the agent is unchanged

### Requirement: Reference models answer without tools and the agent's own model merges (REQ-MENS-002)

In an ensemble turn hermiq MUST send the assembled prompt to each reference model without offering any tool. It MUST then run the agent's own turn with the reference answers added as labelled context and with the agent's granted tools, so a tool runs at most as often as in a single-model turn. The merged answer MUST be the only reply the user sees, and the reference answers MUST be kept on the run.

#### Scenario: One question, one merged answer
- GIVEN an ensemble agent with two reference models
- WHEN a policy officer asks "Welke regels gelden voor een terrasvergunning?" in the chat
- THEN the chat shows one reply, the run's steps show "Asked 2 models" before the answer, and the run holds both reference answers
- @e2e exclude needs two live reference models and a merging model; covered by ReferenceAnswerRoundTest and EnsembleUsageTest with stubbed drivers

#### Scenario: A reference model that fails is left out
- GIVEN an ensemble agent whose second reference model answers HTTP 503
- WHEN a turn runs
- THEN the merge uses the answer that arrived, the run records the failed reference with its reason, and the turn does not fail
- @e2e exclude needs a reference model that fails on demand; covered by PHPUnit with stubbed drivers

### Requirement: Each reference model passes the same checks as the agent's model (REQ-MENS-003)

Before calling a reference model hermiq MUST apply the model policy and, when the agent names an AI feature, the feature's residency and redaction checks. A reference model that fails a check MUST be skipped and recorded, and MUST NOT be called.

#### Scenario: A reference model outside the required residency is skipped
- GIVEN an ensemble agent whose AI feature requires residency `on-premise`, with reference models `ollama` (declared `on-premise`) and `anthropic` (declared `outside-eu`)
- WHEN a turn runs
- THEN only `ollama` is called, and the run records `anthropic` as skipped with step `residency`
- @e2e exclude residency declarations for two live providers; covered by PHPUnit on the ensemble turn

### Requirement: An ensemble counts every call against the budget (REQ-MENS-004)

Hermiq MUST check the budget hard cap before each reference call and MUST record each call's token usage per model on the run. The run's `usage` MUST be the sum of all calls. When the cap is reached, hermiq MUST stop calling reference models and MUST merge what arrived, saying so in the run's steps.

#### Scenario: The budget runs out during an ensemble
- GIVEN an ensemble agent whose organisation budget reaches its hard cap after the first reference call
- WHEN the turn continues
- THEN no second reference model is called, the steps say "Budget reached: answered from 1 model", and the run's usage counts both calls that ran
- @e2e exclude needs a budget at its cap mid-turn; covered by PHPUnit with BudgetService stubbed

### Requirement: The instance switches several models answering together on or off (REQ-MENS-005)

An instance admin MAY save `modelDefaults.ensembleAllowed` in the instance's `hermiq.llm` configuration, default on.
While it is off, an agent whose ensemble is switched on MUST answer from its own model alone, without calling a
reference model, and the run's steps MUST say "Several models are switched off for this instance." The agent's stored
ensemble MUST be kept, so switching the instance setting back on restores it.

#### Scenario: The instance switch is off
- GIVEN an ensemble agent with two reference models
- AND an instance admin who switched off "Several models answer together" on the General tab
- WHEN a policy officer asks the agent a question
- THEN no reference model is called, the agent's own model answers, and the run's steps say "Several models are switched off for this instance."
- @e2e exclude needs two live reference models; covered by ReferenceAnswerRoundTest

### Requirement: The instance names default reference models (REQ-MENS-006)

An instance admin MAY save `modelDefaults.referenceModels`, at most three provider and model pairs, each naming a
connected provider. An agent that switches its ensemble on without reference models of its own MUST use the
instance's, which MUST pass the organisation's model policy at save time (REQ-MENS-001) and the checks of REQ-MENS-003
at run time. Such an agent MAY only be saved while the instance names at least two.

#### Scenario: An agent uses the instance's reference models
- GIVEN an instance whose General tab names `anthropic` `claude-opus-4-8` and `ollama` `qwen2.5` as reference models
- WHEN an agent owner switches on "Answer with several models" without picking reference models and saves
- THEN the agent is saved and its ensemble turns ask the instance's two reference models
- @e2e exclude needs two live reference models; covered by ReferenceModelSettingsTest and ReferenceAnswerRoundTest

#### Scenario: No instance reference models and none of the agent's own
- GIVEN an instance that names no reference models
- WHEN an agent owner switches on the ensemble without picking reference models and saves
- THEN the save is refused with "An ensemble names at least 2 reference models."
- @e2e exclude covered by ReferenceModelSettingsTest::testAnEnsembleWithoutPicksUsesTheInstanceReferenceModels (refused with "An ensemble names at least 2 reference models." when the instance names none) (phpunit)

#### Scenario: A reference model for a provider that is not connected is refused on save
- GIVEN an instance with no OpenAI connection
- WHEN the instance admin adds `openai` with a model as a reference model and saves
- THEN the save is refused with "A model names a provider that is not connected." and the stored settings are unchanged
- @e2e exclude covered by InstanceModelDefaultsTest::testRefusals (phpunit)

### Requirement: The instance names a merging model (REQ-MENS-007)

An instance admin MAY save `modelDefaults.mergeModel`, one provider and model pair naming a connected provider. When it
is named, an ensemble turn MUST merge on it instead of on the agent's own model, provided it passes the agent's model
policy, residency and redaction checks; when it does not, the agent's own model MUST merge and the run's steps MUST say
why.

#### Scenario: The merging model is outside the organisation's policy
- GIVEN an instance whose merging model is `openai` `gpt-4o`
- AND an ensemble agent in an organisation whose policy allows only `ollama`
- WHEN a turn runs
- THEN the agent's own model merges and the run's steps say "The merging model is not allowed by the model policy; the agent's own model merged."
- @e2e exclude needs live reference models; covered by PHPUnit on the ensemble turn
