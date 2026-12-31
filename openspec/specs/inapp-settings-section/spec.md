# inapp-settings-section Specification

## Purpose
TBD - created by archiving change inapp-settings-section. Update Purpose after archive.
## Requirements
### Requirement: The settings foldout MUST hold Guardrail policy, Algorithm register, MCP tools, and Compliance
The system MUST list Guardrail policy, Algorithm register, MCP tools, and Compliance as
entries in the settings foldout of the main navigation (menu entries with `section: settings`
in `src/manifest.json`, ADR-044), each opening its own page. None of these four areas MUST
also be a top-level navigation item. The in-app Settings page itself does not carry a tab strip.

#### Scenario: The settings foldout replaces the tab strip
- **GIVEN** a signed-in hermiq user opens the settings foldout in the main navigation
- **WHEN** they read its entries
- **THEN** it MUST list Guardrail policy, Algorithm register, MCP tools, and Compliance
- **AND** each MUST open its own page, not a tab on one Settings page

@e2e exclude covered by tests/vitest/inapp-settings-manifest.spec.js 'GuardrailPolicy is an entry in the settings foldout, not a top-level item' and its siblings for AlgorithmRegister, McpTools and Compliance (vitest: the menu entries carry `section: settings`); the folding itself is the shell's behaviour.

#### Scenario: MCP tools lives in the settings foldout
- **GIVEN** the main navigation menu
- **WHEN** a user looks for MCP tools
- **THEN** it MUST be an entry in the settings foldout, reached at `/mcp-tools`
- **AND** there MUST be no top-level "MCP tools" or "Compliance" nav item

@e2e exclude covered by tests/vitest/inapp-settings-manifest.spec.js 'keeps the MCP tools route and page' and 'McpTools is an entry in the settings foldout, not a top-level item' (vitest).

### Requirement: Guardrail policy administration MUST exist in exactly one place
The system MUST provide the per-organisation `GuardrailPolicy` administration UI (list caller-
visible policies, inline edit, save) on the Guardrail policy page of the settings foldout, and MUST NOT
also render it on the Tenant ops page. The underlying `GuardrailPolicyController` authorization
(admin/owner-gated; organisation-less instance default admitted only for an instance admin)
MUST be unchanged.

#### Scenario: Guardrail policy is administered from Settings, not Tenant ops
- **GIVEN** an organisation owner opens Tenant ops
- **WHEN** they look for guardrail policy controls
- **THEN** no guardrail policy section MUST appear on Tenant ops
- **AND** the same owner MUST be able to view and edit their organisation's `GuardrailPolicy`
  from the Guardrail policy page in the settings foldout

#### Scenario: A non-owner, non-admin sees no write controls
- **GIVEN** a user who is neither an instance admin nor the owner of any organisation
- **WHEN** they open the Guardrail policy page
- **THEN** the server MUST refuse any create/update call they attempt (unchanged
  `GuardrailPolicyController::mayAdminister()` gate)

@e2e exclude authorization already covered by tests/Unit/Service/GuardrailPolicyServiceTest.php; UI relocation is a structural/manual check, not a new authz path.

### Requirement: The Algorithm register page MUST be a read-only index of high-risk AI features
The system MUST provide an "Algorithm register" page in the settings foldout that lists every
`AiFeature` with `riskCategory: "high"` (the only category eligible for Algoritmeregister
publication), showing its name, risk category, lifecycle state, and DPO-acknowledgement. The
page is a read-only index: the Publish and Withdraw actions are offered on the AI feature
register rows (the governance register), where an instance admin with the OpenCatalogi
publication leaf installed can publish a ready feature or withdraw a published one, calling the
existing, unmodified `publishToAlgoritmeregister`/`withdrawFromAlgoritmeregister` endpoints.

#### Scenario: The Algorithm register lists only high-risk features
- **GIVEN** `AiFeature` records with `riskCategory` of `minimal`, `limited`, and `high`
- **WHEN** the Algorithm register page loads
- **THEN** only the `high`-risk record MUST appear in the list

@e2e exclude covered by tests/vitest/inapp-settings-manifest.spec.js 'lists only high-risk AI features' (vitest: the page config filters `agentaifeature` on `riskCategory: high`); the filter is applied by the index page, which is tested in nextcloud-vue.

#### Scenario: Publish and withdraw have one stated home
- **GIVEN** an instance admin with OpenCatalogi installed
- **WHEN** they want to publish a ready high-risk feature to the Algoritmeregister
- **THEN** the AI feature register rows MUST offer Publish (when not yet published) or
  Withdraw (when published)
- **AND** the Algorithm register page MUST NOT offer either action

@e2e exclude covered by tests/vitest/ai-feature-register-rows.spec.js 'offers publish to an unpublished row and withdraw to a published one' (vitest); the page staying read-only is by its manifest config, which has no row actions.

#### Scenario: Publish is disabled with an explained reason when not ready
- **GIVEN** a `high`-risk `AiFeature` missing its `wettelijkeGrondslag` field
- **WHEN** an instance admin views its row in the AI feature register
- **THEN** the Publish button MUST be disabled
- **AND** a tooltip/reason MUST name `wettelijkeGrondslag` as a missing condition

@e2e exclude covered by tests/vitest/ai-feature-register-rows.spec.js 'offers publish to an unpublished row and withdraw to a published one' (vitest; the disabled button and its missing-conditions tooltip)

#### Scenario: Publish/withdraw actions are hidden without OpenCatalogi or admin rights
- **GIVEN** either OpenCatalogi is not installed, or the caller is not an instance admin
- **WHEN** they view the AI feature register rows
- **THEN** no Publish or Withdraw action MUST be shown for any row

@e2e exclude publish-readiness gate is unit-tested server-side (AlgoritmekaderMapperTest); the rows reuse that unchanged gate — covered by test-plan.md TC-2/TC-3, live cross-app verification deferred until OpenCatalogi co-install exists (mirrors algoritmeregister-publication's own e2e posture).

### Requirement: Tenant ops MUST retain only true per-organisation operational controls
Following this change, the Tenant ops page MUST continue to show cost guardrails (budgets),
model policy, access review, incidents, retention, and audit export — and MUST NOT show a
Guardrail policy section. (Schedules/agents-in-use quota is out of scope for this requirement —
owned by the sibling `dashboard-org-widgets` change.)

#### Scenario: Tenant ops no longer shows Guardrail policy
- **GIVEN** the Tenant ops page after this change
- **WHEN** an organisation owner views it
- **THEN** cost guardrails, model policy, access review, incidents, retention, and audit
  export sections MUST all still be present and functioning exactly as before
- **AND** no Guardrail policy section MUST be present

@e2e exclude regression-covered by existing Tenant ops functional checks; the removed section has no remaining assertions to carry forward.

