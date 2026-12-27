# Talk turns of one agent run in order

## Why

The instant-talk spec says the turns of one (room, agent) session execute serially in Talk message order. The code did not do that: the claims in `TalkTurnClaims` are per turn, and the instant-turn cap is a global slot count, so two quick messages to one agent could run at the same time and post their answers out of order. Found while working a coverage slice of ConductionNL/hermiq#2604; tracked as ConductionNL/hermiq#2719.

## What Changes

- Each hand-off records itself as its session's latest turn and carries the turn before it as `after`, with a deadline (`afterUntil`, one claim lifetime) after which a predecessor that never finishes stops holding the session up.
- A turn takes a session claim before it runs and frees it when its run ends, also when the run fails. A turn that must wait takes nothing and answers `busy`.
- The instant path leaves a busy turn to the queued job; the queued job puts a busy turn back on the queue.
- Turns of different agents in one room have different sessions and do not wait for each other.
- Without an atomic cache nothing is ordered, as before: the claims cannot arbitrate either.

## Impact

- `lib/Service/Talk/TalkTurnClaims.php`, `TalkTurnExecutor.php`, `TalkTurnDispatcher.php`, `lib/BackgroundJob/TalkTurnJob.php`.
- Capability `instant-talk`: the ordering requirement gains the scenario for different agents, and both scenarios name their tests.
