<?php

/**
 * Hermiq TalkBotInvokeListener.
 *
 * The inbound half of the Talk bridge: turns a room message into an agent turn.
 *
 * spreed dispatches `BotInvokeEvent` IN-PROCESS for bots registered with the
 * `nextcloudapp://` URL scheme — no webhook, no shared secret, no egress.
 *
 * 🔴 This listener runs SYNCHRONOUSLY inside the message sender's request
 * (`BotService::afterChatMessageSent`, a plain listener registered at spreed's
 * `Application.php:216`; the HTTP-webhook variant caps at a 5s timeout). An
 * agent turn is 5–60s. It therefore does only cheap work — resolve, gate,
 * acknowledge, hand off — and MUST NOT reach the engine. `TalkBotInvokeListenerTest`
 * asserts exactly that, because it is the kind of property a later refactor
 * quietly undoes.
 *
 * @category Listener
 * @package  OCA\Hermiq\Listener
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
 * @spec openspec/changes/archive/2026-07-30-talk-chat-bridge/tasks.md#2-inbound-listener-cheap-work-only
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Kernel\Contracts\TalkAgentBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkMentionMatcherInterface;
use OCA\Hermiq\Kernel\Contracts\TalkRoomBindingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkRoomGroupingInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnDispatcherInterface;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\Hermiq\Service\Talk\TalkBridge;
use OCA\Hermiq\Service\Talk\TalkTurn;
use OCA\Hermiq\Service\Talk\TalkTurnId;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Listens for spreed's in-process bot invocation and hands off an agent turn.
 *
 * @template-implements IEventListener<Event>
 *
 * @psalm-api
 *
 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-the-bot-listener-never-runs-an-agent-turn-inline
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) carried in with instant-talk; splitting it is follow-up
 * work, not part of this merge.
 */
class TalkBotInvokeListener implements IEventListener {

	/**
	 * The emoji used to acknowledge receipt within the originating request.
	 *
	 * The only signal guaranteed to be prompt on either hand-off path — it is
	 * what distinguishes "your message landed" from silence while the turn
	 * runs.
	 *
	 * @var string
	 */
	private const ACK_REACTION = '⏳';

	/**
	 * Constructor.
	 *
	 * @param TalkBridge $bridge Talk availability, room type and room I/O.
	 * @param TalkRoomBindingInterface $roomBinding Resolves/creates the bound conversation.
	 * @param TalkAgentBindingInterface $agentBinding Resolves the room's opted-in agent.
	 * @param TalkTurnDispatcherInterface $dispatcher Hands the turn off out of request.
	 * @param TalkRoomGroupingInterface $grouping Files a newly bound room under each participant's tag.
	 * @param ConversationParticipation $participation Owner-or-participant guard.
	 * @param TalkMentionMatcherInterface $mentionMatcher Decides whether a message addresses the agent by name.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly TalkBridge $bridge,
		private readonly TalkRoomBindingInterface $roomBinding,
		private readonly TalkAgentBindingInterface $agentBinding,
		private readonly TalkTurnDispatcherInterface $dispatcher,
		private readonly TalkRoomGroupingInterface $grouping,
		private readonly ConversationParticipation $participation,
		private readonly TalkMentionMatcherInterface $mentionMatcher,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Handle a spreed bot invocation.
	 *
	 * Never throws: this runs inside someone else's message send, so an
	 * exception here would surface as a failed message send for a user who did
	 * nothing wrong.
	 *
	 * @param Event $event The spreed BotInvokeEvent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-the-bot-listener-never-runs-an-agent-turn-inline
	 */
	public function handle(Event $event): void {
		try {
			$this->handleInvocation(event: $event);
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[TalkBotInvokeListener] Inbound Talk invocation failed (the sender is unaffected)',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'error' => $e->getMessage(),
				]
			);
		}

	}//end handle()

	/**
	 * Resolve, gate, acknowledge and hand off.
	 *
	 * @param Event $event The spreed BotInvokeEvent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */
	private function handleInvocation(Event $event): void {
		$invocation = $this->readInvocation(event: $event);
		if ($invocation === null) {
			return;
		}

		if ($this->bindAgent(invocation: $invocation) === false) {
			return;
		}

		if ($this->bindConversation(invocation: $invocation) === false) {
			return;
		}

		if ($this->admitAndAcknowledge(invocation: $invocation) === false) {
			return;
		}

		$this->handOff(invocation: $invocation);

	}//end handleInvocation()

	/**
	 * The invocation, when this event is a readable turn of ours.
	 *
	 * @param Event $event The spreed BotInvokeEvent.
	 *
	 * @return TalkInvocation|null
	 */
	private function readInvocation(Event $event): ?TalkInvocation {
		$payload = $this->readPayload(event: $event);
		if ($payload === null) {
			return null;
		}

		$turn = $this->readTurn(payload: $payload);
		if ($turn === null) {
			return null;
		}

		return new TalkInvocation(event: $event, payload: $payload, turn: $turn);
	}//end readInvocation()

	/**
	 * Resolve the opted-in agent bound to the room, and whether the message
	 * addresses it.
	 *
	 * @param TalkInvocation $invocation The invocation.
	 *
	 * @return bool True when an agent is bound and addressed.
	 */
	private function bindAgent(TalkInvocation $invocation): bool {
		$agentId = $this->invokedAgent(invocation: $invocation);
		if ($agentId === null) {
			// No opted-in agent is bound to this room — both opt-ins are
			// required, so this is the default state and not an error.
			return false;
		}

		$invocation->agentId = $agentId;
		return $this->isAddressed(invocation: $invocation);
	}//end bindAgent()

	/**
	 * The agent this invocation is for.
	 *
	 * Spreed invokes every bot enabled in the room separately, so a per-agent
	 * bot's invocation names its agent in its own URL: that is how a room holds
	 * several agents, with Talk's bot management deciding which ones are in it.
	 * The shared bot keeps the single-agent binding (`talk_room_agents`, then
	 * `talk_default_agent`), so rooms bound before per-agent bots keep working.
	 *
	 * @param TalkInvocation $invocation The invocation.
	 *
	 * @return string|null The opted-in agent's uuid, or null.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-a-room-may-host-several-agents-managed-by-talk-moderators
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TalkBridge's URL helpers are pure functions; see readPayload().
	 */
	private function invokedAgent(TalkInvocation $invocation): ?string {
		$event = $invocation->event;
		$botUrl = '';
		if (method_exists($event, 'getBotUrl') === true) {
			$botUrl = (string)$event->getBotUrl();
		}

		$agentId = TalkBridge::agentIdFromBotUrl($botUrl);
		if ($agentId === null) {
			return $this->agentBinding->agentForRoom(roomToken: $invocation->roomToken());
		}

		if ($this->agentBinding->isAgentTalkEnabled(agentId: $agentId) === false) {
			return null;
		}

		return $agentId;
	}//end invokedAgent()

	/**
	 * Hand the turn off to run out of request, and log the path it took.
	 *
	 * @param TalkInvocation $invocation The admitted invocation.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TalkTurnId is a pure derivation of a turn's identity from room,
	 * message and agent; it holds no state to inject.
	 * @spec openspec/changes/archive/2026-11-28-instant-talk/tasks.md#7-verify
	 */
	private function handOff(TalkInvocation $invocation): void {
		$turn = $invocation->turn;
		$conversationUuid = (string)$invocation->conversation?->getUuid();
		$messageId = $invocation->messageId();
		$handOff = new TalkTurn(conversationUuid: $conversationUuid, speakerUid: $turn['speakerUid']);
		$handOff->message = $turn['content'];
		$handOff->roomToken = $turn['roomToken'];
		$handOff->turnId = TalkTurnId::derive(roomToken: $turn['roomToken'], messageId: $messageId, agentId: $invocation->agentId);
		$handOff->agentId = $invocation->agentId;
		$handOff->messageId = $messageId;
		$path = $this->dispatcher->dispatch(turn: $handOff);

		$this->logger->info(
			message: '[TalkBotInvokeListener] Talk turn handed off',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'roomToken' => $turn['roomToken'],
				'conversation' => $conversationUuid,
				'speaker' => $turn['speakerUid'],
				'path' => $path,
			]
		);
	}//end handOff()

	/**
	 * Admit the speaker and acknowledge receipt, or refuse the turn.
	 *
	 * The participant check is enforced here as well as in the engine: a room
	 * member who is not on the roster of the conversation bound to that room
	 * does not get to take a turn on it.
	 *
	 * @param TalkInvocation $invocation The invocation, with its bound conversation.
	 *
	 * @return bool True when the turn may proceed.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-a-session-may-be-taken-up-by-its-owner-or-a-listed-participant
	 */
	private function admitAndAcknowledge(TalkInvocation $invocation): bool {
		$conversation = $invocation->conversation;
		$turn = $invocation->turn;
		$event = $invocation->event;
		if ($this->participation->mayTakeTurn(conversationData: (array)$conversation?->getObject(), userId: $turn['speakerUid']) === false) {
			$this->logger->info(
				message: '[TalkBotInvokeListener] Speaker is not a participant of the bound conversation — refusing the turn',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'roomToken' => $turn['roomToken'],
					'conversation' => (string)$conversation?->getUuid(),
				]
			);
			return false;
		}

		// Acknowledge INSIDE this request — the one prompt signal the user gets.
		if (method_exists($event, 'addReaction') === true) {
			$event->addReaction(self::ACK_REACTION);
		}

		return true;
	}//end admitAndAcknowledge()

	/**
	 * Read the invocation payload, or null when this event is not our turn.
	 *
	 * Guards on `method_exists` rather than a type check because the event is a
	 * third-party shape from an OPTIONAL app — a spreed too old to carry it must
	 * degrade to "no turn", never to a fatal inside someone's message send. The
	 * guard and the call live together deliberately: split apart, static
	 * analysis cannot see that the method is checked before it is used.
	 *
	 * @param Event $event The spreed BotInvokeEvent.
	 *
	 * @return array|null The actionable payload, or null.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-listener-registration-is-unconditional-and-availability-is-probed-at-invoke-time
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TalkBridge::isHermiqBotUrl() is static
	 * DELIBERATELY: it is a pure function of the URL and it guards the approval
	 * path. As an instance method it was mockable, and a bare double answers
	 * false — which forced a blanket stub in every listener test and thereby
	 * disabled the one test proving a foreign bot is rejected. Injecting it to
	 * satisfy this rule would reintroduce exactly that hole.
	 */
	private function readPayload(Event $event): array|null {
		if (method_exists($event, 'getMessage') === false || $this->isOurBotEvent(event: $event) === false) {
			return null;
		}

		$payload = $event->getMessage();

		// Joins, leaves, reactions and system messages are not turns.
		if (is_array($payload) === false || ($payload['type'] ?? null) !== 'Create') {
			return null;
		}

		return $payload;
	}//end readPayload()

	/**
	 * Whether the event is a message for one of our bots and Talk is available.
	 *
	 * Any Hermiq bot, not one constant — see the note in
	 * TalkApprovalReactionListener::readPayload() on why the predicate is
	 * strict about what counts as ours.
	 *
	 * @param Event $event The bot event.
	 *
	 * @return bool
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) TalkBridge::isHermiqBotUrl() is static on purpose,
	 * see readPayload().
	 */
	private function isOurBotEvent(Event $event): bool {
		return method_exists($event, 'getBotUrl') === true
			&& TalkBridge::isHermiqBotUrl((string)$event->getBotUrl()) === true
			&& method_exists($event, 'getMessage') === true
			&& $this->bridge->isAvailable() === true;
	}//end isOurBotEvent()

	/**
	 * Read the room, speaker and text out of an invocation payload.
	 *
	 * @param array $payload The ActivityPub-shaped invocation payload.
	 *
	 * @return array{roomToken: string, speakerUid: string, content: string}|null
	 *                                                                            The turn, or null when the payload is not actionable.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */
	private function readTurn(array $payload): ?array {
		$roomToken = (string)($payload['target']['id'] ?? '');
		$speakerUid = (string)($payload['actor']['id'] ?? '');
		$content = (new TalkMessageText())->plainText(raw: (string)($payload['object']['content'] ?? ''));

		// A bot's own message is never a turn: a question mirrored from the Chat
		// page is posted by the agent's bot and is already a stored turn
		// (chat-carry-a-conversation-across-channels D2).
		if (str_starts_with($speakerUid, 'bots/') === true) {
			return null;
		}

		// Spreed prefixes user actors with `users/`.
		if (str_starts_with($speakerUid, 'users/') === true) {
			$speakerUid = substr($speakerUid, strlen('users/'));
		}

		if (in_array('', [$roomToken, $speakerUid, trim($content)], true) === true) {
			return null;
		}

		return [
			'roomToken' => $roomToken,
			'speakerUid' => $speakerUid,
			'content' => $content,
		];

	}//end readTurn()

	/**
	 * Resolve this agent's conversation in the room, opening one on first contact.
	 *
	 * Sessions are per (room, agent): each agent in a room keeps its own thread,
	 * and a room's session from before that is adopted by the agent that takes
	 * the next turn there.
	 *
	 * @param TalkInvocation $invocation The invocation, with its agent: the room, and the uid
	 *                                   opening the session when it is new.
	 *
	 * @return bool True when the room is bound to a conversation, now on the invocation.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 * @spec openspec/specs/instant-talk/spec.md#requirement-sessions-are-per-room-per-agent-and-ordered
	 */
	private function bindConversation(TalkInvocation $invocation): bool {
		$roomToken = $invocation->roomToken();
		$conversation = $this->roomBinding->findByRoomAndAgent(roomToken: $roomToken, agentId: $invocation->agentId);
		if ($conversation !== null) {
			// A late joiner needs their own Hermiq tag too — tags are PER USER
			// (the row carries a user_id and the room joins through the
			// attendee), so filing the room once at bind time only ever filed
			// it for whoever was in it then. groupRoom() is additive and
			// idempotent, so re-filing on a turn costs nothing and is the only
			// hook that sees somebody who joined afterwards.
			$this->grouping->groupRoom(roomToken: $roomToken);

			// 🔴 Sync the roster BEFORE the participation check, not after.
			//
			// Authorization reads the STORED roster, never live room membership
			// (talk-shared-sessions is explicit about that). So somebody invited
			// to the room after it was bound is a room member who is not yet on
			// the roster — and their very first message would be refused. The
			// check that runs a moment later is exactly the thing this has to
			// beat, which is why it lives here and not beside the bind below.
			$invocation->conversation = $this->roomBinding->syncParticipants(
				conversation: $conversation,
				participants: $this->bridge->roomUserIds(roomToken: $roomToken)
			);
			return true;
		}//end if

		$invocation->conversation = $this->roomBinding->createBound(
			roomToken: $roomToken,
			agentId: $invocation->agentId,
			ownerUid: $invocation->turn['speakerUid'],
			participants: $this->bridge->roomUserIds(roomToken: $roomToken),
			roomName: $this->bridge->roomName(roomToken: $roomToken)
		);

		// Newly bound: file the room under each participant's own Hermiq tag so
		// agent rooms stop competing with their human conversations
		// (talk-room-grouping). Cosmetic and best-effort — it can never fail the
		// bind or the turn.
		if ($invocation->conversation === null) {
			return false;
		}

		$this->grouping->groupRoom(roomToken: $roomToken);
		return true;
	}//end bindConversation()

	/**
	 * Whether the agent is being addressed by this message.
	 *
	 * 🔴 The room's ORIGIN decides the rule, not the room's type.
	 *
	 * A room Hermiq created for a session exists for no other purpose, so every
	 * human message in it is a turn — requiring a mention there made users
	 * `@`-address an agent in its own dedicated room, which reads as broken.
	 *
	 * A room Hermiq was merely invited into belongs to somebody else, and the
	 * mention gate stays exactly as it was: team rooms are where scheduled
	 * reports get delivered, and an agent that answered every message there
	 * would be the reason nobody keeps it in the room. One-to-one and
	 * reply-to-the-agent both survive inside that gate.
	 *
	 * The origin is READ from stored data, never inferred from the room's
	 * current shape — inferring it (say, "owner plus one bot") would silently
	 * flip this behaviour the moment somebody invites a second person.
	 *
	 * Once a Talk moderator enables a second agent's bot in a Hermiq-created
	 * room, every-message-is-a-turn would have every agent answer every
	 * message, so that room takes the mention-or-reply rule too.
	 *
	 * @param TalkInvocation $invocation The invocation, with the agent bound to its room.
	 *
	 * @return bool True when the agent should take the turn.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-the-agent-responds-only-when-addressed-in-a-group-room
	 * @spec openspec/specs/instant-talk/spec.md#requirement-a-room-may-host-several-agents-managed-by-talk-moderators
	 */
	private function isAddressed(TalkInvocation $invocation): bool {
		if ($this->roomBinding->isCreatedRoom(roomToken: $invocation->roomToken()) === true
			&& count($this->agentBinding->agentsForRoom(roomToken: $invocation->roomToken())) <= 1
		) {
			return true;
		}

		if ($this->bridge->isOneToOne(roomToken: $invocation->roomToken()) === true) {
			return true;
		}

		return $this->mentionsAgent(invocation: $invocation) || $this->repliesToAgent(invocation: $invocation);

	}//end isAddressed()

	/**
	 * Whether the message mentions the agent by name, in its text or its mention
	 * parameters.
	 *
	 * @param TalkInvocation $invocation The invocation, with its agent.
	 *
	 * @return bool
	 */
	private function mentionsAgent(TalkInvocation $invocation): bool {
		// The mention target is the AGENT's name now, not the single word
		// "Hermiq" — that is what a per-agent bot renders as, and what a user
		// sees to type. Fall back to the shared bot name so a room bound before
		// this change keeps working.
		$targets = [TalkBridge::BOT_NAME];
		$agentName = $this->agentBinding->agentName(agentId: $invocation->agentId);
		if ($agentName !== '') {
			array_unshift($targets, $agentName);
		}

		// Match on the DECODED text, not the raw envelope: the raw JSON also
		// contains the mention parameters, so matching it would fire on
		// messages that merely quote the bot's name.
		$content = (new TalkMessageText())->plainText(raw: (string)($invocation->payload['object']['content'] ?? ''));
		if ($this->mentionMatcher->matchesAny(content: $content, names: $targets) === true) {
			return true;
		}

		$parameters = ($invocation->payload['object']['parameters'] ?? []);
		return is_array($parameters) === true
			&& $this->mentionMatcher->matchesParameters(parameters: $parameters, names: $targets) === true;
	}//end mentionsAgent()

	/**
	 * Whether the message replies to one of the agent's own messages.
	 *
	 * A reply continues the exchange. The shared bot's actor id is accepted so a room bound
	 * before per-agent bots, whose history is signed by the shared bot, still continues; and
	 * the agent's legacy bot actor id, for messages posted before its bot URL moved.
	 *
	 * @param TalkInvocation $invocation The invocation, with its agent.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	private function repliesToAgent(TalkInvocation $invocation): bool {
		$parentActor = (string)($invocation->payload['object']['inReplyTo']['actor']['id'] ?? '');

		return ($parentActor !== ''
			&& ($parentActor === $this->bridge->botActorId(agentId: $invocation->agentId)
				|| $parentActor === $this->bridge->botActorId()
				|| $parentActor === $this->bridge->legacyBotActorId(agentId: $invocation->agentId)));
	}//end repliesToAgent()
}//end class
