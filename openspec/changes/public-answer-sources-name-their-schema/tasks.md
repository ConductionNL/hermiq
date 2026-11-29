# Tasks: public-answer-sources-name-their-schema

- [x] 1. `PublicChatService::answer()` keeps `register` and `schema` of each retrieved source on the answer's sources and on the kept assistant turn.
  - PHPUnit: `PublicChatServiceTest::testAQuestionIsAnsweredFromPublicSourcesWithLinks` asserts the four keys on the answer and on the kept turn.
- [ ] 2. Archive with the delta synced into `openspec/specs/public-chat-channel/spec.md`.
