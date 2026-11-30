## ADDED Requirements

### Requirement: The instance names a default fallback chain (REQ-MFAIL-006)

An instance admin MAY save `modelDefaults.fallbackChain` in `hermiq.llm`: at most four provider and model pairs, each
naming a connected provider. Hermiq MUST use that chain only for an organisation whose effective `ModelPolicy` names no
`fallbackChain` of its own. Every hop of it MUST pass the same checks as any other hop (REQ-MFAIL-002), so a hop the
organisation's policy does not allow is skipped and recorded, never called.

#### Scenario: An organisation without a chain falls back to the instance chain
- GIVEN an instance whose General tab names `ollama` `qwen2.5` under "Fallback and several models"
- AND an organisation whose model policy allows `anthropic` and `ollama` and names no fallback chain
- WHEN Anthropic answers HTTP 503 for a case handler in that organisation
- THEN the turn is answered by `ollama` `qwen2.5` and the run records both attempts
- @e2e exclude needs a hosted provider that fails on demand; covered by OrganisationModelPolicyServiceTest and ProviderFallbackLoopTest

#### Scenario: An organisation's own chain wins
- GIVEN the same instance chain
- AND an organisation whose model policy names `openai` `gpt-4o-mini` as its fallback
- WHEN the organisation's first provider fails with a server error
- THEN the turn moves to `openai` `gpt-4o-mini` and the instance chain is not used

#### Scenario: A hop for a provider that is not connected is refused on save
- GIVEN an instance with no Fireworks connection
- WHEN the instance admin adds `fireworks` with a model to the fallback chain and saves
- THEN the save is refused with "A fallback names a provider that is not connected." and the stored settings are unchanged

### Requirement: The first provider may be tried more than once before the turn moves (REQ-MFAIL-007)

An instance admin MAY save `modelDefaults.attemptsBeforeSwitch`, a whole number from 1 to 3, default 1. When the first
provider of a turn fails with a server error, a timeout or a connection error, and no answer text was shown and no tool
ran, hermiq MUST call the same provider again until it has been tried that many times, before it moves the turn to the
next hop. A rate limit MUST move the turn at once. Every attempt MUST be on the run record (REQ-MFAIL-005).

#### Scenario: A timeout is retried once before the fallback
- GIVEN an instance with "Attempts before switching" 2 and a fallback chain naming `ollama` `qwen2.5`
- WHEN the first provider times out twice in one turn
- THEN the run records two failed attempts at the first provider followed by the answer from `ollama`
- @e2e exclude needs a provider that times out on demand; covered by ProviderFallbackLoopTest

#### Scenario: A rate limit is not retried
- GIVEN the same instance
- WHEN the first provider answers HTTP 429
- THEN the turn moves to the fallback at once and the first provider is called only once
