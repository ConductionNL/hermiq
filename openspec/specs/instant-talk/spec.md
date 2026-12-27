# instant-talk Specification

## Purpose
TBD - created by archiving change instant-talk. Update Purpose after archive.
## Requirements
### Requirement: Turns execute immediately with claim-based exactly-once semantics
The system MUST derive a deterministic turn id from the room token, the Talk message
id and the addressed agent, and MUST run each turn at most once: every executor
(immediate path or queued job) MUST atomically claim the turn id first and MUST exit
without side effects when it is held. The queued job MUST stay enqueued for every turn
as the fallback, re-running only after a claim expired without the turn completing.
The sender's request MUST never be held for a turn.

#### Scenario: The immediate path answers before the cron tick
- **GIVEN** an addressed Talk message on an instance with the immediate path
  available
- **WHEN** the message is handed off
- **THEN** the turn MUST execute without waiting for a background-job tick
- **AND** the queued job, when it later runs, MUST find the claim and do nothing
@e2e exclude covered by TalkTurnDispatcherInstantTest::testWithoutARunnerTheTurnRunsAfterTheResponse and TalkTurnExecutorTest::testADoubleDeliveryRunsTheTurnOnce (phpunit)

#### Scenario: A redelivered event does not produce a second answer
- **GIVEN** the same Talk message delivered to the listener twice
- **WHEN** both deliveries are handed off
- **THEN** exactly one turn MUST execute and exactly one answer MUST be posted
- @e2e exclude covered by TalkTurnClaimsTest::testTheTurnIdIsDeterministicPerRoomMessageAndAgent and ::testOnlyOneExecutorHoldsAClaimAndADoneTurnStaysDone (phpunit)

#### Scenario: A crashed immediate turn is recovered by the queue
- **GIVEN** an immediate-path turn whose process dies mid-execution
- **WHEN** the turn's claim expires and the queued job runs
- **THEN** the queued job MUST execute the turn
- **AND** the room MUST receive exactly one visible answer
@e2e exclude covered by TalkTurnExecutorTest::testACrashedTurnIsRecoveredOnceItsClaimExpires (phpunit)

#### Scenario: No immediate path degrades to today's behaviour
- **GIVEN** an instance where neither a triggerable runner nor post-flush execution
  is available
- **WHEN** an addressed message is handed off
- **THEN** the turn MUST execute on the queued path and the answer MUST still arrive
@e2e exclude covered by TalkTurnDispatcherInstantTest::testWithoutAtomicClaimsOrATurnIdTheTurnIsQueued (phpunit)

### Requirement: Acknowledgement is immediate and resolves with the answer
The system MUST add the acknowledging ⏳ reaction during the in-process handling of
the bot invocation (before any turn execution), targeting acknowledgement within a
few seconds of the message landing, and MUST resolve the pending state when the
answer (or a failure notice) is posted, so the reaction is never the only and final
signal.

#### Scenario: A message is acknowledged before it is answered
- **WHEN** an addressed message lands
- **THEN** the ⏳ reaction MUST be added within the invocation handling itself
- **AND** the answer or a failure notice MUST follow from the executed turn
- @e2e exclude covered by TalkBotInvokeListenerTest::testAddressedMessageIsAcknowledgedAndHandedOff (phpunit)

### Requirement: Replies stream progressively where Talk supports message editing
When the Talk installation supports bot message editing, the system MUST post an
initial reply early in generation and update it by editing as generation progresses,
throttled to a configurable minimum interval between edits, and MUST finish with an
edit containing the exact complete answer. When editing is unsupported or an edit
fails, the system MUST fall back to delivering the complete answer as a message —
progressive delivery MUST NOT be able to lose or truncate an answer.

#### Scenario: A long answer arrives progressively
- **GIVEN** a Talk installation supporting bot message editing
- **WHEN** an agent generates a long answer
- **THEN** the room MUST receive an initial partial reply followed by throttled
  edits
- **AND** the final state of the message MUST be the complete answer
- @e2e exclude covered by TalkProgressiveReplyTest::testALongAnswerArrivesProgressivelyAndEndsExact (phpunit)

#### Scenario: No edit support falls back to a whole message
- **GIVEN** a Talk installation without bot message editing
- **WHEN** an agent answers
- **THEN** the answer MUST be delivered as a single complete message
- @e2e exclude covered by TalkProgressiveReplyTest::testWithoutEditSupportTheAnswerIsOneMessage (phpunit)

#### Scenario: An edit failure does not eat the answer
- **GIVEN** progressive delivery whose edit call starts failing mid-answer
- **WHEN** generation completes
- **THEN** the complete answer MUST still be delivered to the room
- @e2e exclude covered by TalkProgressiveReplyTest::testAnEditFailureDoesNotEatTheAnswer (phpunit)

### Requirement: A room may host several agents, managed by Talk moderators
The system MUST register one Talk bot identity per Talk-enabled agent, so that a
Talk moderator enables or disables each agent per room through Talk's own bot
management, and disabling an agent's bot MUST stop that agent's inbound dispatch for
that room immediately. The system MUST NOT maintain a parallel room-membership store
that can contradict Talk's bot state. The single-agent `talk_room_agents` binding
MUST keep working for rooms with exactly one enabled agent.

#### Scenario: A moderator adds a second agent to a room
- **GIVEN** a room with one enabled agent bot
- **WHEN** a moderator enables a second agent's bot in that room
- **THEN** both agents MUST be individually addressable in the room
- @e2e exclude needs Talk with two agent bots and a moderator; covered by TalkAgentBindingRoomAgentsTest::testTheEnabledBotsOfOptedInAgentsAreTheRoomsAgents and TalkBotInstallerEnabledAgentsTest::testTheEnabledPerAgentBotsNameTheRoomsAgents (the room's agents are its enabled bots), and TalkBotInvokeListenerAgentsTest::testOnlyTheAddressedAgentTakesTheTurn and ::testTwoMentionedAgentsTakeTwoTurns (each is addressable on its own) (phpunit)

#### Scenario: Disabling a bot silences that agent only
- **GIVEN** a room with two enabled agent bots
- **WHEN** a moderator disables one agent's bot
- **THEN** that agent MUST take no further turns in the room
- **AND** the other agent MUST be unaffected
- @e2e exclude needs Talk with two agent bots and a moderator; Talk stops delivering to a disabled bot, and hermiq reads the room's agents only from its enabled bots: covered by TalkAgentBindingRoomAgentsTest::testTheEnabledBotsOfOptedInAgentsAreTheRoomsAgents (an agent without an enabled bot is not a room agent, the others stay) and TalkBotInvokeListenerAgentsTest::testAnAgentThatLeftTalkStaysSilent (phpunit)

### Requirement: In a group room, only an addressed agent takes a turn
The system MUST trigger an agent's turn in a group room only when that specific
agent is @-mentioned by its own name or when the message is a reply to one of that
agent's own messages. A group message addressing no agent MUST trigger no turn; a
message mentioning several agents MUST trigger one turn per mentioned agent, each
under its own turn id. One-to-one conversations with a single agent bot MUST keep
treating every message as a turn.

#### Scenario: Two agents, one is addressed
- **GIVEN** a group room with agents A and B enabled
- **WHEN** a participant mentions only A
- **THEN** A MUST take a turn and B MUST NOT
- @e2e exclude covered by TalkBotInvokeListenerAgentsTest::testOnlyTheAddressedAgentTakesTheTurn (phpunit)

#### Scenario: Two agents mentioned in one message
- **WHEN** a participant mentions both A and B in one message
- **THEN** A and B MUST each take exactly one turn
- @e2e exclude covered by TalkBotInvokeListenerAgentsTest::testTwoMentionedAgentsTakeTwoTurns (phpunit)

#### Scenario: An unaddressed message triggers nobody
- **GIVEN** a group room with several agents enabled
- **WHEN** a participant posts without mentioning or replying to any agent
- **THEN** no agent MUST take a turn
- @e2e exclude covered by TalkBotInvokeListenerAgentsTest::testAnUnaddressedMessageTriggersNobody (phpunit)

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
- not yet implemented: turns are claimed per message, not serialised per session; ConductionNL/hermiq#2719 builds it with its test

#### Scenario: Each agent keeps its own session in a shared room
- **GIVEN** a room with agents A and B and turns addressed to each
- **WHEN** histories are assembled for their next turns
- **THEN** A's session history MUST NOT contain B's session turns, and vice versa
@e2e exclude covered by TalkRoomBindingPerAgentTest::testEachAgentFindsItsOwnSession (phpunit)

### Requirement: Agent-to-agent turns are mention-only, bounded, and human-rooted
A reply MUST trigger another enabled agent's turn only by explicit @-mention; an agent
MUST never react to an agent message not mentioning it, nor trigger itself. Each such
turn MUST carry a chain rooted at a human turn; the system MUST enforce a configurable
hop limit per chain and a per-room rate cap, and a spent budget MUST end the chain
with a brief visible notice. They MUST run as the rooting human, with their access,
files and credentials, never as an agent or other participant.

#### Scenario: An agent asks another agent for input
- **GIVEN** a room with agents A and B, and a human turn to A whose reply mentions B
- **WHEN** A's reply is posted
- **THEN** B MUST take one turn, attributed in chain terms to the originating human
- @e2e exclude covered by TalkAgentChainTest::testAMentionedAgentTakesOneTurnAsTheRootingHuman (phpunit)

#### Scenario: A mention ping-pong is stopped by the hop budget
- **GIVEN** agents A and B whose replies keep mentioning each other
- **WHEN** the chain reaches the configured maximum hop count
- **THEN** the system MUST take no further agent-triggered turn on that chain
- **AND** MUST post a brief notice that the chain ended
- @e2e exclude covered by TalkAgentChainTest::testTheHopBudgetEndsTheChainWithANotice (phpunit)

#### Scenario: A chain cannot exceed its rooting human's access
- **GIVEN** an agent-triggered turn in a chain rooted by a given participant
- **WHEN** that turn resolves context files and credentials
- **THEN** they MUST resolve as that rooting participant
- **AND** a file readable only by another room participant MUST NOT be resolved
@e2e exclude covered by TalkAgentChainTest::testAMentionedAgentTakesOneTurnAsTheRootingHuman (phpunit)

#### Scenario: An agent message without a mention is inert
- **WHEN** an agent posts a reply mentioning no agent
- **THEN** no agent-triggered turn MUST follow from that message
- @e2e exclude covered by TalkAgentChainTest::testNoMentionAndASelfMentionAreInert (phpunit)

