# inapp-settings-section (delta)

## MODIFIED Requirements

### Requirement: The settings foldout MUST hold Guardrail policy, Algorithm register, MCP tools, and Compliance
The four areas are entries in the settings foldout of the main navigation (`section: settings`),
each opening its own page; none is a top-level item and the Settings page has no tab strip.

#### Scenario: The settings foldout replaces the tab strip
- **GIVEN** a signed-in hermiq user opens the settings foldout
- **WHEN** they read its entries
- **THEN** it lists Guardrail policy, Algorithm register, MCP tools, and Compliance, each opening its own page

#### Scenario: MCP tools lives in the settings foldout
- **GIVEN** the main navigation menu
- **WHEN** a user looks for MCP tools
- **THEN** it is an entry in the settings foldout, reached at `/mcp-tools`

### Requirement: The Algorithm register page MUST be a read-only index of high-risk AI features
The page lists only `riskCategory: high` features; Publish and Withdraw are offered on the AI
feature register rows.

#### Scenario: The Algorithm register lists only high-risk features
- **GIVEN** AI features with risk category minimal, limited and high
- **WHEN** the Algorithm register page loads
- **THEN** only the high-risk feature is listed

#### Scenario: Publish and withdraw have one stated home
- **GIVEN** an instance admin with OpenCatalogi installed
- **WHEN** they want to publish a ready high-risk feature
- **THEN** the AI feature register rows offer Publish or Withdraw and the Algorithm register page does not
