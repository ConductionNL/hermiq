## ADDED Requirements

### Requirement: A call to a tool the turn did not offer is refused, not a failed turn

When the model calls a function the turn did not offer it (LLPhant: "tried to call X which doesn't exist"), the turn MUST NOT fail. Hermiq MUST record the call as a `tool` step with outcome `refused`, invoke nothing, tell the model once that the tool is not available, and return the model's next answer. When the model calls an unoffered tool again, the turn MUST answer that it cannot do this here. Any other failure MUST fail the turn as before. The called name comes from the model and MUST be cut to tool-id characters before it reaches a step or a log line.

#### Scenario: an agent without the grant asks for the tool anyway

- **GIVEN** an agent granted only `shillinq.VatReturn.get`
- **WHEN** the model calls `shillinq.vat_return.submit`
- **THEN** the turn answers, with a refused `tool` step named `shillinq.vat_return.submit`
- **AND** the VAT return is unchanged

#### Scenario: the model insists

- **GIVEN** the model was told the tool is not available
- **WHEN** it calls an unoffered tool again
- **THEN** the turn answers that it cannot do this here
