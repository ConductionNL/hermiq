# session-sharing Specification

## Purpose
A session's owner can share it read-only with people in Nextcloud and take the share back. A recipient reads the session and its turns under "Shared with you" but cannot rename, delete, fork or send in it; after the owner revokes, the session is not found for them. Created by archiving change `chat-fork-and-share-link` (2026-11-24).
## Requirements
### Requirement: The owner shares a session with named users or groups (REQ-SSHARE-001)

Hermiq MUST let only the owner of a session add or remove read-only shares for Nextcloud users and groups. It MUST refuse a share that the instance's Nextcloud sharing settings do not allow for that owner. Hermiq MUST NOT create a link that grants access without logging in.

#### Scenario: A case handler shares an analysis with the inkoop team
@e2e tests/e2e/spec-coverage/session-fork-and-share.spec.ts
- GIVEN a case handler who owns the session "Offerte dakrenovatie Stadskantoor" and is a member of group `team-inkoop`
- WHEN they choose "Share", find "team-inkoop" in the dialog and add it
- THEN the dialog lists the group with "Everyone in this group, now and later", and each member gets the notification "Anne de Vries shared the session 'Offerte dakrenovatie Stadskantoor' with you"
- e2e: `tests/e2e/spec-coverage/session-fork-and-share.spec.ts`

#### Scenario: Sharing outside the owner's groups is refused when the instance says so
- GIVEN an instance with "share only with group members" switched on
- WHEN the owner tries to share with a user in none of their groups
- THEN the share is refused with "You can only share with members of your groups." and `sharedWith` is unchanged
- @e2e exclude needs an instance sharing setting changed for the test; covered by PHPUnit with a fake share manager

### Requirement: A share recipient can read and do nothing else (REQ-SSHARE-002)

Hermiq MUST let a user named in `sharedWith`, or a member of a group named there, read the session and its turns. Hermiq MUST NOT let a recipient send a turn, rename, archive, restore, delete, fork or reshare the session.

#### Scenario: A colleague reads the shared analysis
@e2e tests/e2e/spec-coverage/session-fork-and-share.spec.ts
- GIVEN a member of `team-inkoop` with the notification about "Offerte dakrenovatie Stadskantoor"
- WHEN they open it
- THEN `/chat/shared/<uuid>` shows every turn with its sources, the line "Shared by Anne de Vries on 12 September", and no message box
- e2e: `tests/e2e/spec-coverage/session-fork-and-share.spec.ts`

#### Scenario: A recipient cannot add a turn with a crafted request
- GIVEN a share recipient
- WHEN they post to `/api/chat/send` with the shared session's uuid
- THEN the request is refused and no turn is stored
- @e2e exclude a crafted request body; covered by PHPUnit and Newman

### Requirement: The owner can revoke a share at once (REQ-SSHARE-003)

Hermiq MUST remove a recipient's access as soon as the owner removes the share. The recipient's next read MUST get the same 404 as a session that does not exist.

#### Scenario: Anne takes the share back
@e2e tests/e2e/spec-coverage/session-fork-and-share.spec.ts
- GIVEN a session shared with user `bram.jansen`
- WHEN the owner removes Bram in the share dialog
- THEN Bram's next visit to `/chat/shared/<uuid>` shows "This session is not available", and the session is gone from his "Shared with you" group
- e2e: `tests/e2e/spec-coverage/session-fork-and-share.spec.ts`

### Requirement: The owner can copy a link to a shared session (REQ-SSHARE-004)

The share dialog MUST offer "Copy link", which copies the address `/chat/shared/<uuid>` of the session. The link MUST open the session only for a signed-in recipient named in `sharedWith`, directly or through a group. Anyone else who opens it MUST get the same "This session is not available" as for a session that does not exist. The link MUST NOT work without signing in.

#### Scenario: Anne pastes the link in a Talk chat
@e2e tests/e2e/spec-coverage/session-fork-and-share.spec.ts
- GIVEN Anne de Vries has shared "Offerte dakrenovatie Stadskantoor" with `team-inkoop`
- WHEN she chooses "Copy link" in the share dialog and a member of `team-inkoop` opens the pasted link
- THEN the colleague reads the session, with "Shared by Anne de Vries" and no message box
- e2e: `tests/e2e/spec-coverage/session-fork-and-share.spec.ts`

#### Scenario: The link reaches someone the session is not shared with
@e2e tests/e2e/spec-coverage/session-fork-and-share.spec.ts
- GIVEN the copied link
- WHEN a colleague outside `team-inkoop` opens it
- THEN they see "This session is not available", and the session's title is not shown
- e2e: `tests/e2e/spec-coverage/session-fork-and-share.spec.ts`

