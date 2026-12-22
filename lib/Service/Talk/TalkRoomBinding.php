<?php

/**
 * Hermiq TalkRoomBinding.
 *
 * Resolves a Talk room token to the `Conversation` bound to it, and binds one
 * when a room is first used.
 *
 * The resolve is a FILTER QUERY on the top-level `talkRoomToken` property. That
 * placement is load-bearing, not stylistic: OpenRegister's dot-path filters on
 * nested JSON match nothing, so a `metadata.talkRoomToken` lookup returns zero
 * rows SILENTLY — every inbound message would open a fresh blank session, the
 * bridge would look wired and be dead, and unit tests with in-memory doubles
 * would stay green throughout. Verified live: the top-level filter returns the
 * bound conversation; the nested equivalent returns `total: 0`.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Talk
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-30-talk-chat-bridge/tasks.md#3-room-conversation-resolution
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Talk;

use OCA\Hermiq\Kernel\Contracts\TalkRoomBindingInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolves and creates the Conversation bound to a Talk room.
 *
 * @psalm-api
 *
 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) carried in with chat-carry-a-conversation-across-
 * channels; splitting it is follow-up work, not part of this merge.
 */
class TalkRoomBinding implements TalkRoomBindingInterface {

	/**
	 * OpenRegister register slug.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * `talkRoomOrigin` for a room Hermiq created for a session.
	 *
	 * @var string
	 */
	public const ORIGIN_CREATED = 'created';

	/**
	 * `talkRoomOrigin` for a room Hermiq was invited into or delivered a report
	 * into. Also the meaning of an ABSENT value, which is why nothing needed
	 * backfilling when the property was introduced.
	 *
	 * @var string
	 */
	public const ORIGIN_BOUND = 'bound';

	/**
	 * The title of a bound session when the room's name is unknown.
	 *
	 * @var string
	 */
	public const DEFAULT_BOUND_TITLE = 'Talk conversation';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Find the conversation bound to a room, if any.
	 *
	 * The register cannot express uniqueness on `talkRoomToken`, so more than
	 * one conversation MAY claim a room. Resolution is therefore deterministic
	 * — most recently created wins — rather than assuming a single row or
	 * failing.
	 *
	 * @param string $roomToken The Talk room token.
	 *
	 * @return ObjectEntity|null The bound conversation, or null when unbound.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */
	public function findByRoomToken(string $roomToken): ?ObjectEntity {
		if ($roomToken === '') {
			return null;
		}

		try {
			return $this->firstEntity(objects: $this->sessionsBoundTo(roomToken: $roomToken));
		} catch (Throwable $e) {
			$this->logRoomLookupFailure(roomToken: $roomToken, error: $e);
			return null;
		}

	}//end findByRoomToken()

	/**
	 * The session of one agent in a room: sessions are per (room, agent).
	 *
	 * The newest session bound to the room for this agent. A session bound
	 * before sessions were per agent may carry no agent; the agent that next
	 * takes a turn in the room adopts it, so a single-agent room keeps its
	 * session, now keyed with its agent. A session of ANOTHER agent is never
	 * returned: each agent has its own thread of the room.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $agentId   The agent uuid.
	 *
	 * @return ObjectEntity|null The agent's session in the room, or null.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	public function findByRoomAndAgent(string $roomToken, string $agentId): ?ObjectEntity {
		if ($roomToken === '' || $agentId === '') {
			return null;
		}

		try {
			return $this->keyedOrAdopted(roomToken: $roomToken, agentId: $agentId);
		} catch (Throwable $e) {
			$this->logRoomLookupFailure(roomToken: $roomToken, error: $e);
			return null;
		}

	}//end findByRoomAndAgent()

	/**
	 * The agent's own session in the room, else a legacy session without an agent, now adopted by it.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $agentId   The agent uuid.
	 *
	 * @return ObjectEntity|null The session, or null when the room holds none this agent may take.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function keyedOrAdopted(string $roomToken, string $agentId): ?ObjectEntity {
		$keyed = $this->firstEntity(objects: $this->sessionsBoundTo(roomToken: $roomToken, agentId: $agentId));
		if ($keyed !== null) {
			return $keyed;
		}

		$legacy = $this->firstEntity(objects: $this->sessionsBoundTo(roomToken: $roomToken));
		if ($legacy === null || (string)(($legacy->getObject())['agentId'] ?? '') !== '') {
			return null;
		}

		return $this->adopt(conversation: $legacy, agentId: $agentId);
	}//end keyedOrAdopted()

	/**
	 * Key a session that carries no agent with the agent now taking its turn.
	 *
	 * @param ObjectEntity $conversation The session without an agent.
	 * @param string       $agentId      The agent adopting it.
	 *
	 * @return ObjectEntity The session, now carrying the agent.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	private function adopt(ObjectEntity $conversation, string $agentId): ObjectEntity {
		// The saveObject call is PUT-semantic — carry every existing field forward.
		$data = $conversation->getObject();
		$data['agentId'] = $agentId;

		$this->saveSession(conversation: $conversation, data: $data);

		$this->logger->info(
			message: '[TalkRoomBinding] A room session without an agent is now keyed with its agent',
			context: ['file' => __FILE__, 'line' => __LINE__, 'conversation' => (string)$conversation->getUuid(), 'agentId' => $agentId]
		);

		$conversation->setObject($data);
		return $conversation;
	}//end adopt()

	/**
	 * Save a session's payload back onto it. The save is PUT-semantic, so the
	 * caller passes every existing field forward with its change.
	 *
	 * @param ObjectEntity        $conversation The session.
	 * @param array<string,mixed> $data         Its complete payload.
	 *
	 * @return ObjectEntity The saved session.
	 *
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	private function saveSession(ObjectEntity $conversation, array $data): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: (string)$conversation->getUuid()
			)
		);
	}//end saveSession()

	/**
	 * The newest session bound to a room.
	 *
	 * _rbac false: the room token is the key, not the caller. The Session read rule
	 * (hermiq#976) admits only the owner and listed participants, so a room member not
	 * yet on the roster would find nothing here and the listener would bind a second
	 * session to the room. Every caller runs the participation check on the session it
	 * gets back.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $agentId   Narrow to this agent's session, or '' for any.
	 *
	 * @return array<int, mixed> The matching sessions (at most one).
	 */
	private function sessionsBoundTo(string $roomToken, string $agentId = ''): array {
		$filters = ['talkRoomToken' => $roomToken];
		if ($agentId !== '') {
			$filters['agentId'] = $agentId;
		}

		return $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::CONVERSATION_SCHEMA)
			->findAll(
				config: [
					'filters' => $filters,
					'sort' => ['_created' => 'DESC'],
					'limit' => 1,
				],
				_rbac: false
			);

	}//end sessionsBoundTo()

	/**
	 * The first object entity of a read.
	 *
	 * @param array<int, mixed> $objects The read results.
	 *
	 * @return ObjectEntity|null The first entity, or null.
	 */
	private function firstEntity(array $objects): ?ObjectEntity {
		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity) {
				return $object;
			}
		}

		return null;

	}//end firstEntity()

	/**
	 * Log a failed room lookup.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param Throwable $error The failure.
	 *
	 * @return void
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	private function logRoomLookupFailure(string $roomToken, Throwable $error): void {
		$this->logger->warning(
			message: '[TalkRoomBinding] Could not resolve the conversation bound to the room',
			context: ['file' => __FILE__, 'line' => __LINE__, 'roomToken' => $roomToken, 'error' => $error->getMessage()]
		);

	}//end logRoomLookupFailure()

	/**
	 * Whether Hermiq created this room for a session, rather than being invited into it.
	 *
	 * 🔴 Read from stored data, never inferred from the room's current shape.
	 * The value decides whether the agent answers messages it was not addressed
	 * in, so a heuristic ("the room has just the owner and one bot") would
	 * silently flip that the moment somebody invites a second person.
	 *
	 * Absent, unreadable, or no bound conversation all mean `bound` — the
	 * pre-change behaviour, which keeps the mention gate ON. Failing closed
	 * matters here: the wrong default would make an agent start answering every
	 * message in somebody else's team room.
	 *
	 * @param string $roomToken The Talk room token.
	 *
	 * @return bool True when Hermiq created the room.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function isCreatedRoom(string $roomToken): bool {
		$conversation = $this->findByRoomToken(roomToken: $roomToken);
		if (($conversation instanceof ObjectEntity) === false) {
			return false;
		}

		$data = $conversation->getObject();

		return ((string)($data['talkRoomOrigin'] ?? '') === self::ORIGIN_CREATED);
	}//end isCreatedRoom()

	/**
	 * Record the room binding on an existing conversation.
	 *
	 * Used by the delivery layer so a report posted into a room can be replied
	 * to. Best-effort by contract: binding MUST NOT be able to fail a delivery
	 * or a run, so every failure is logged and swallowed.
	 *
	 * @param ObjectEntity $conversation The conversation the run produced.
	 * @param string $roomToken The room the output was delivered into.
	 *
	 * @return bool True when the binding was persisted.
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#requirement-talk-delivery-binds-the-delivered-for-conversation-to-the-room
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function bind(ObjectEntity $conversation, string $roomToken): bool {
		if ($roomToken === '') {
			return false;
		}

		try {
			$data = $conversation->getObject();
			if (($data['talkRoomToken'] ?? null) === $roomToken) {
				return true;
			}

			// The saveObject call is PUT-semantic — carry every existing field forward
			// or the omitted ones are nulled.
			$data['talkRoomToken'] = $roomToken;

			$this->saveSession(conversation: $conversation, data: $data);

			return true;
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkRoomBinding] Could not bind the conversation to the room (delivery is unaffected)',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'roomToken' => $roomToken,
					'conversation' => (string)$conversation->getUuid(),
					'error' => $e->getMessage(),
				]
			);
			return false;
		}//end try

	}//end bind()

	/**
	 * Record the room binding on a conversation identified by uuid.
	 *
	 * The delivery layer knows the room token but holds only the conversation's
	 * uuid, so this is the seam it uses. Best-effort exactly like `bind()`: a
	 * binding failure must never fail the delivery or the run.
	 *
	 * @param string $conversationUuid The conversation the run produced.
	 * @param string $roomToken The room the output was delivered into.
	 *
	 * @return bool True when the binding was persisted.
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#requirement-talk-delivery-binds-the-delivered-for-conversation-to-the-room
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function bindByUuid(string $conversationUuid, string $roomToken): bool {
		if ($conversationUuid === '' || $roomToken === '') {
			return false;
		}

		try {
			$conversation = $this->objectService->find(
				id: $conversationUuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);

			if (($conversation instanceof ObjectEntity) === false) {
				return false;
			}

			return $this->bind(conversation: $conversation, roomToken: $roomToken);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkRoomBinding] Could not load the conversation to bind (delivery is unaffected)',
				context: ['file' => __FILE__, 'line' => __LINE__, 'conversation' => $conversationUuid, 'error' => $e->getMessage()]
			);
			return false;
		}//end try

	}//end bindByUuid()

	/**
	 * Create a conversation bound to a room, for a room's first agent message.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $agentId UUID of the agent bound to the room.
	 * @param string $ownerUid The uid opening the session (becomes the owner).
	 * @param string[] $participants Other room members permitted to take a turn.
	 *
	 * @return ObjectEntity|null The created conversation, or null on failure.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */

	/**
	 * Bring a bound session's roster up to date with the room's membership.
	 *
	 * 🔴 This is what lets somebody INVITED to a session room afterwards take a
	 * turn. Authorization reads the STORED roster and deliberately never live
	 * room membership (talk-shared-sessions), so without this a late joiner is
	 * a room member who is not on the list, and their first message is refused.
	 *
	 * Additive within the room's membership: the owner is implicit and stays
	 * off the list, bots are excluded, and a user who has LEFT the room drops
	 * off the roster by the same path — which is the point, since the roster is
	 * the permission.
	 *
	 * Returns the session unchanged when nothing moved, so the common case
	 * costs a comparison rather than a write. Never throws: a sync failure must
	 * not cost the turn that triggered it.
	 *
	 * @param ObjectEntity $conversation The bound session.
	 * @param array $participants Current room member uids.
	 *
	 * @return ObjectEntity The session, with its roster updated when it changed.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-room-participants-become-session-participants
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function syncParticipants(ObjectEntity $conversation, array $participants): ObjectEntity {
		try {
			$payload = $conversation->getObject();
			$owner = (string)($payload['userId'] ?? '');

			$roster = [];
			foreach ($participants as $participant) {
				if (is_string($participant) === true && $participant !== '' && $participant !== $owner) {
					$roster[] = $participant;
				}
			}

			$roster = array_values(array_unique($roster));
			$current = array_values((array)($payload['participants'] ?? []));
			sort($roster);
			sort($current);

			if ($roster === $current) {
				return $conversation;
			}

			// SaveObject is PUT-semantic: carry the whole payload forward, or
			// the fields not mentioned here are deleted.
			$payload['participants'] = $roster;

			return $this->saveSession(conversation: $conversation, data: $payload);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkRoomBinding] Could not sync the session roster (the turn is unaffected)',
				context: ['file' => __FILE__, 'line' => __LINE__, 'conversation' => (string)$conversation->getUuid(), 'error' => $e->getMessage()]
			);
			return $conversation;
		}//end try

	}//end syncParticipants()

	/**
	 * Create the conversation object bound to a room Hermiq just created.
	 *
	 * The binding records `origin: created`, which is what later tells
	 * `isAddressed()` to answer freely in this room rather than waiting to be
	 * mentioned. That origin is STORED here, never inferred later from the
	 * room's shape — inferring it would silently flip the agent's behaviour the
	 * moment somebody invited a second participant.
	 *
	 * The owner is excluded from the participant roster: they are the room's
	 * owner, not one of the people invited into it.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $agentId The agent bound to this room.
	 * @param string $ownerUid The session owner's uid.
	 * @param array<int, string> $participants Additional invited uids.
	 * @param string|null $roomName The room's display name, the session's title; the default title without one.
	 *
	 * @return ObjectEntity|null The stored conversation, or null when it could not be written.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-a-session-begun-in-talk-can-be-continued-on-the-chat-page-req-schan-001
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function createBound(
		string $roomToken,
		string $agentId,
		string $ownerUid,
		array $participants = [],
		?string $roomName = null,
	): ?ObjectEntity {
		try {
			$roster = self::rosterOf(participants: $participants, ownerUid: $ownerUid);
			$session = $this->boundSession(
				room: ['token' => $roomToken, 'name' => $roomName],
				agentId: $agentId,
				ownerUid: $ownerUid,
				roster: $roster
			);

			$created = $this->objectService->saveObject(
				object: $session,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA))
			);

			$this->logger->info(
				message: '[TalkRoomBinding] Opened a conversation bound to a Talk room',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'roomToken' => $roomToken,
					'conversation' => (string)$created->getUuid(),
					'participants' => count($roster),
				]
			);

			return $created;
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[TalkRoomBinding] Could not open a conversation for the room',
				context: ['file' => __FILE__, 'line' => __LINE__, 'roomToken' => $roomToken, 'error' => $e->getMessage()]
			);
			return null;
		}//end try

	}//end createBound()

	/**
	 * The session object of a conversation bound to a Talk room.
	 *
	 * @param array{token: string, name: string|null} $room    The room token and name.
	 * @param string                                  $agentId  The agent.
	 * @param string                                  $ownerUid The owner's uid.
	 * @param array<int, mixed>                       $roster   The participant roster.
	 *
	 * @return array<string, mixed> The session to store.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */
	private function boundSession(array $room, string $agentId, string $ownerUid, array $roster): array {
		$session = [
			'title' => self::boundTitle(roomName: $room['name']),
			'userId' => $ownerUid,
			'agentId' => $agentId,
			'talkRoomToken' => $room['token'],
			'participants' => $roster,
		];

		$origin = $this->roomOrigin(roomToken: $room['token']);
		if ($origin !== '') {
			$session['talkRoomOrigin'] = $origin;
		}

		return $session;
	}//end boundSession()

	/**
	 * The invited participants: non-empty uids other than the owner.
	 *
	 * @param array<int, mixed> $participants The invited uids.
	 * @param string            $ownerUid     The session owner's uid.
	 *
	 * @return array<int, string> The roster.
	 */
	private static function rosterOf(array $participants, string $ownerUid): array {
		$roster = [];
		foreach ($participants as $participant) {
			if (is_string($participant) === true && $participant !== '' && $participant !== $ownerUid) {
				$roster[] = $participant;
			}
		}

		return $roster;
	}//end rosterOf()

	/**
	 * The stored origin of a room ('' when none is recorded).
	 *
	 * Sessions are per (room, agent), the room's origin is per room: a second
	 * agent's session in a room Hermiq created keeps it created, or
	 * isCreatedRoom() would read the newest session and flip.
	 *
	 * @param string $roomToken The Talk room token.
	 *
	 * @return string The origin.
	 */
	private function roomOrigin(string $roomToken): string {
		return (string)(($this->findByRoomToken(roomToken: $roomToken)?->getObject() ?? [])['talkRoomOrigin'] ?? '');
	}//end roomOrigin()

	/**
	 * Follow a rename of a bound room onto its session's title.
	 *
	 * Only a session whose title is still the room's old name (or the default
	 * title) follows: a title the owner chose is never overwritten. A room
	 * Hermiq created for a session is named after the session, not the other
	 * way round, so it never follows. Best-effort: a failure is logged.
	 *
	 * @param string $roomToken The renamed room.
	 * @param string $oldName   The room's name before the rename.
	 * @param string $newName   The room's new name.
	 *
	 * @return bool True when the session's title was changed.
	 *
	 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-a-session-begun-in-talk-can-be-continued-on-the-chat-page-req-schan-001
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	public function followRoomRename(string $roomToken, string $oldName, string $newName): bool {
		$newName = trim($newName);
		$conversation = $this->findByRoomToken(roomToken: $roomToken);
		if ($newName === '' || ($conversation instanceof ObjectEntity) === false) {
			return false;
		}

		$data = $conversation->getObject();
		$title = (string)($data['title'] ?? '');
		if ((string)($data['talkRoomOrigin'] ?? '') === self::ORIGIN_CREATED
			|| $title === $newName
			|| in_array($title, [trim($oldName), self::DEFAULT_BOUND_TITLE], true) === false
		) {
			return false;
		}

		try {
			// PUT-semantic: carry every existing field forward.
			$data['title'] = $newName;
			$this->saveSession(conversation: $conversation, data: $data);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkRoomBinding] Could not follow the room rename onto the session title',
				context: ['file' => __FILE__, 'line' => __LINE__, 'roomToken' => $roomToken, 'error' => $e->getMessage()]
			);
			return false;
		}//end try
	}//end followRoomRename()

	/**
	 * Claim the agent's first answer in a room, for the link to the session.
	 *
	 * The first claim on a session marks `talkLinkPosted` and answers the
	 * session's uuid; every later claim answers null, so only the first answer
	 * in the room carries the link. A failure to mark is logged and answers
	 * null: a missing link is the safe outcome, a repeated one is noise.
	 *
	 * @param string $roomToken The room the agent answers in.
	 *
	 * @return string|null The session's uuid on the first claim, else null.
	 *
	 * @spec openspec/changes/archive/2026-11-28-chat-carry-a-conversation-across-channels/tasks.md#task-4-the-doors-on-the-chat-page-and-in-the-room
	 */
	public function claimFirstAnswerLink(string $roomToken): ?string {
		$session = $this->findByRoomToken(roomToken: $roomToken);
		if (($session instanceof ObjectEntity) === false) {
			return null;
		}

		$data = $session->getObject();
		if (($data['talkLinkPosted'] ?? false) === true) {
			return null;
		}

		try {
			// PUT-semantic: carry every existing field forward.
			$data['talkLinkPosted'] = true;
			$this->objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
					uuid: (string)$session->getUuid()
				)
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkRoomBinding] Could not mark the first answer in the room',
				context: ['file' => __FILE__, 'line' => __LINE__, 'roomToken' => $roomToken, 'error' => $e->getMessage()]
			);
			return null;
		}

		return (string)$session->getUuid();
	}//end claimFirstAnswerLink()

	/**
	 * The title of a session bound to a room: the room's name, or the default.
	 *
	 * @param string|null $roomName The room's display name.
	 *
	 * @return string The title.
	 */
	private static function boundTitle(?string $roomName): string {
		$name = trim((string)$roomName);
		if ($name === '') {
			return self::DEFAULT_BOUND_TITLE;
		}

		return $name;
	}//end boundTitle()
}//end class
