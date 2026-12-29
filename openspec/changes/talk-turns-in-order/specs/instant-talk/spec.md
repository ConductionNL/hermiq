## MODIFIED Requirements

### Requirement: Sessions are per room per agent and ordered
The system MUST maintain one session per (room, agent) pair, and MUST execute the
turns of one such session serially in Talk message order, so replies cannot land out
of order within an agent's thread of the room. Turns of different agents in the same
room MAY execute concurrently. Every human turn MUST follow the shared-session
rules: the speaker must be the session's owner or a listed participant, and the turn
runs as the speaker with speaker-scoped files and credentials.

#### Scenario: Two quick messages to one agent answer in order
- **GIVEN** two addressed messages to the same agent in quick succession
- **WHEN** both turns execute
- **THEN** the answers MUST be posted in the order of the originating messages
@e2e exclude covered by TalkTurnExecutorTest::testTwoQuickMessagesToOneAgentAnswerInOrder and TalkTurnDispatcherInstantTest::testTheSecondQuickMessageWaitsForTheFirst (phpunit); the turns run in background executors, not in a browser

#### Scenario: Each agent keeps its own session in a shared room
- **GIVEN** a room with agents A and B and turns addressed to each
- **WHEN** histories are assembled for their next turns
- **THEN** A's session history MUST NOT contain B's session turns, and vice versa
@e2e exclude covered by TalkRoomBindingPerAgentTest::testEachAgentFindsItsOwnSession (phpunit)

#### Scenario: Different agents in one room still run side by side
- **GIVEN** messages to two different agents in the same room
- **WHEN** both turns execute
- **THEN** neither turn MUST wait for the other
@e2e exclude covered by TalkTurnExecutorTest::testDifferentAgentsInOneRoomStillRunSideBySide (phpunit); the turns run in background executors, not in a browser

