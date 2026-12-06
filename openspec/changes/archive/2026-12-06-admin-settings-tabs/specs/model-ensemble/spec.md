## ADDED Requirements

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

#### Scenario: A reference model for a provider that is not connected is refused on save
- GIVEN an instance with no OpenAI connection
- WHEN the instance admin adds `openai` with a model as a reference model and saves
- THEN the save is refused with "A model names a provider that is not connected." and the stored settings are unchanged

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
