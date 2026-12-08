## ADDED Requirements

### Requirement: The companion starts on the person's default or a plain assistant (REQ-AGDEFAULT-001)

The system SHALL seed one organisation-shared agent named "Assistant" with no tools and no
skills, and SHALL NOT create it again while an agent with that name exists. The agent list
SHALL put the caller's own default chat agent (REQ-PREF-002) first, then the agents named
"Assistant", then the other agents in store order, and the "Agent builder" last. Ordering
SHALL NOT change which agents a page holds or the total.

#### Scenario: A fresh instance answers a plain question plainly
- **GIVEN** a fresh instance with the seeded "Assistant" and "Agent builder"
- **AND** a person who set no default chat agent
- **WHEN** they open the AI companion in any app
- **THEN** the companion starts on "Assistant", not on "Agent builder"

#### Scenario: The person's own default wins
- **GIVEN** a person who set "Standaardagent in de chat" to "Hulp bij Woo-besluit"
- **WHEN** the agent list is read for them
- **THEN** "Hulp bij Woo-besluit" is the first agent, before "Assistant"

#### Scenario: An admin's edit of the assistant survives an upgrade
- **GIVEN** an admin who switched the seeded "Assistant" off
- **WHEN** hermiq is upgraded
- **THEN** the "Assistant" is still switched off and there is still only one
