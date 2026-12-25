<?php

/**
 * Hermiq TalkBridge.
 *
 * The single seam between Hermiq and spreed for the inbound chat bridge:
 * availability probing, bot identity, room resolution and posting an answer
 * back into a room.
 *
 * Every spreed class is resolved LAZILY through the container and every entry
 * point is guarded by `isAvailable()`, so Hermiq constructs and boots cleanly
 * on an instance with no Talk at all — the same pattern `DeliveryService`
 * already uses for outbound delivery (ADR-005).
 *
 * Note the deliberate asymmetry with the listener registration: registering the
 * listener is unconditional (a `class_exists()` guard at `register()` time can
 * return false on a healthy instance, because a sibling app may not be loaded
 * yet, and would silently disable the whole feature). The availability check
 * belongs HERE, at invoke time.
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
 * @spec openspec/changes/archive/2026-07-30-talk-chat-bridge/tasks.md#1-bot-registration-and-lifecycle
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Talk;

use DateTime;
use OCP\Talk\IBroker;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Talk availability, bot identity and room I/O for the chat bridge.
 *
 * @psalm-api
 *
 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-hermiq-registers-as-an-in-process-talk-bot
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) carried in with instant-talk; splitting it is follow-up
 * work, not part of this merge.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) carried in with chat-carry-a-conversation-across-channels;
 * splitting it is follow-up work, not part of this merge.
 */
class TalkBridge {

	/**
	 * The bot URL. The `nextcloudapp://` scheme makes spreed dispatch
	 * `BotInvokeEvent` IN-PROCESS instead of issuing an HTTP webhook — no
	 * reachable callback URL, no shared secret to rotate, no egress, and no
	 * 5s HTTP timeout.
	 *
	 * @var string
	 */
	public const BOT_URL = 'nextcloudapp://hermiq';

	/**
	 * Display name of the bot as it appears in Talk.
	 *
	 * @var string
	 */
	public const BOT_NAME = 'Hermiq';

	/**
	 * URL prefix for a PER-AGENT bot: `nextcloudapp://hermiq/<agentId>`.
	 *
	 * 🔴 The agent id sits in the URL PATH, after a `/`. Talk reads the app that
	 * owns a `nextcloudapp://` bot as everything up to the first `/`
	 * (`BotService::isAppForBotEnabled()`), and refuses to set up, enable or list
	 * as available a bot whose app is not enabled. The earlier
	 * `nextcloudapp://hermiq-<agentId>` named the app `hermiq-<agentId>`, which
	 * never exists, so `occ talk:bot:setup` and the conversation's bot settings
	 * refused every per-agent bot ("Bot app is disabled").
	 *
	 * 🔴 The bot record is the ONLY carrier of the name Talk displays.
	 * `ChatManager::sendMessage()` takes no display-name parameter, and
	 * `MessageParser` derives the shown name by stripping the actor prefix,
	 * treating the remainder as a `url_hash` and looking the bot record up
	 * scoped to the conversation. So "post as this agent" is expressible only
	 * as "post as a DIFFERENT BOT", which is why one shared bot could never
	 * render anything but "Hermiq (Bot)" for every agent alike.
	 *
	 * @var string
	 */
	public const BOT_URL_PREFIX = 'nextcloudapp://hermiq/';

	/**
	 * URL prefix per-agent bots were installed under before the agent id moved
	 * into the URL path (see BOT_URL_PREFIX). Still read, so a bot installed
	 * under it keeps answering until its next refresh moves its rooms over.
	 *
	 * @var string
	 */
	public const LEGACY_BOT_URL_PREFIX = 'nextcloudapp://hermiq-';

	/**
	 * Spreed's bot actor type (Attendee::ACTOR_BOTS).
	 *
	 * @var string
	 */
	private const ACTOR_BOTS = 'bots';

	/**
	 * Spreed's bot actor id prefix (Attendee::ACTOR_BOT_PREFIX).
	 *
	 * @var string
	 */
	private const ACTOR_BOT_PREFIX = 'bot-';

	/**
	 * Fully-qualified spreed room manager, resolved lazily.
	 *
	 * @var string
	 */
	private const TALK_MANAGER = 'OCA\\Talk\\Manager';

	/**
	 * Fully-qualified spreed chat manager, resolved lazily.
	 *
	 * @var string
	 */
	private const TALK_CHAT_MANAGER = 'OCA\\Talk\\Chat\\ChatManager';

	/**
	 * Fully-qualified spreed bot service, resolved lazily.
	 *
	 * @var string
	 */
	private const TALK_BOT_SERVICE = 'OCA\\Talk\\Service\\BotService';

	/**
	 * Fully-qualified spreed reaction manager, resolved lazily.
	 *
	 * @var string
	 */
	private const TALK_REACTION_MANAGER = 'OCA\\Talk\\Chat\\ReactionManager';

	/**
	 * Fully-qualified spreed participant, built for a bot edit.
	 *
	 * @var string
	 */
	private const TALK_PARTICIPANT = 'OCA\\Talk\\Participant';

	/**
	 * Fully-qualified spreed attendee entity, built for a bot edit.
	 *
	 * @var string
	 */
	private const TALK_ATTENDEE = 'OCA\\Talk\\Model\\Attendee';

	/**
	 * Constructor.
	 *
	 * Both dependencies are always-present Nextcloud services; spreed is only
	 * ever reached through `$container` behind `isAvailable()`.
	 *
	 * @param IBroker $talkBroker Core Talk availability probe.
	 * @param ContainerInterface $container Server container for lazy spreed resolution.
	 * @param LoggerInterface $logger PSR-3 logger.
	 */
	public function __construct(
		private readonly IBroker $talkBroker,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether Talk is installed and usable for the bridge.
	 *
	 * @return bool True when spreed is present and its classes resolve.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-listener-registration-is-unconditional-and-availability-is-probed-at-invoke-time
	 */
	public function isAvailable(): bool {
		return $this->talkBroker->hasBackend() === true
			&& class_exists(self::TALK_MANAGER) === true
			&& class_exists(self::TALK_CHAT_MANAGER) === true;

	}//end isAvailable()

	/**
	 * The bot's actor id, derived exactly as spreed derives it.
	 *
	 * Spreed stores `urlHash = sha1($url)` on install and builds the actor id
	 * as `ACTOR_BOT_PREFIX . urlHash` (`BotController::sendMessage`), so this
	 * is deterministic and needs no database read.
	 *
	 * @param string|null $agentId The agent whose bot identity to use; null yields the shared bot.
	 *
	 * @return string The bot actor id.
	 *
	 * @spec openspec/changes/archive/2026-07-30-talk-chat-bridge/contract.md
	 */
	public function botActorId(?string $agentId = null): string {
		if ($agentId === null || trim($agentId) === '') {
			return self::ACTOR_BOT_PREFIX . sha1(self::BOT_URL);
		}

		return self::ACTOR_BOT_PREFIX . sha1(self::botUrlFor(agentId: $agentId));
	}//end botActorId()

	/**
	 * The actor id an agent's bot had under the legacy per-agent URL, or '' for no agent.
	 *
	 * Messages the agent posted before its bot moved to the path form are signed
	 * with this id, so a reply to one of them still continues with that agent.
	 *
	 * @param string $agentId The agent's uuid.
	 *
	 * @return string The legacy bot actor id, or '' when the agent id is blank.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	public function legacyBotActorId(string $agentId): string {
		if (trim($agentId) === '') {
			return '';
		}

		return self::ACTOR_BOT_PREFIX . sha1(self::legacyBotUrlFor(agentId: $agentId));
	}//end legacyBotActorId()

	/**
	 * The bot URL that carries a given agent's identity in Talk.
	 *
	 * @param string $agentId The agent's uuid.
	 *
	 * @return string The per-agent bot URL.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	public static function botUrlFor(string $agentId): string {
		return self::BOT_URL_PREFIX . $agentId;
	}//end botUrlFor()

	/**
	 * The legacy per-agent bot URL of an agent (`nextcloudapp://hermiq-<agentId>`).
	 *
	 * @param string $agentId The agent's uuid.
	 *
	 * @return string The legacy per-agent bot URL.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	public static function legacyBotUrlFor(string $agentId): string {
		return self::LEGACY_BOT_URL_PREFIX . $agentId;
	}//end legacyBotUrlFor()

	/**
	 * Whether a bot URL belongs to Hermiq at all.
	 *
	 * Both listeners guard on this instead of comparing against one constant,
	 * because after per-agent bots there is no single URL to compare to.
	 *
	 * 🔴 STATIC on purpose. This is a pure function of the URL, and it is the
	 * guard standing in front of the approval path. As an instance method it
	 * became mockable, and a bare test double answers `false` — so every
	 * listener test would have needed a blanket `willReturn(true)` stub, which
	 * in turn defeats the one test that proves a FOREIGN bot is rejected.
	 * Static keeps the real rule in the path under test, with no shape for a
	 * double to get wrong.
	 *
	 * @param string $url The invoking bot's URL.
	 *
	 * @return bool True when Hermiq owns this bot.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	public static function isHermiqBotUrl(string $url): bool {
		return ($url === self::BOT_URL || self::agentIdFromBotUrl(url: $url) !== null);
	}//end isHermiqBotUrl()

	/**
	 * The agent id carried by a per-agent bot URL, or null.
	 *
	 * 🔴 Deliberately strict. The guard this feeds replaced an exact-match on a
	 * single constant, and the approval path behind it decides governance
	 * actions — so "looks roughly like ours" is not good enough. Anything that
	 * is not exactly `nextcloudapp://hermiq/<non-empty>` (or the legacy
	 * `nextcloudapp://hermiq-<non-empty>`) yields null and the caller does
	 * nothing. The agent id never contains a `/`. In particular the legacy shared `nextcloudapp://hermiq`
	 * carries NO agent and must not be mistaken for the agent `''`.
	 *
	 * @param string $url The invoking bot's URL.
	 *
	 * @return string|null The agent uuid, or null when this is not a per-agent Hermiq bot.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-each-talk-enabled-agent-has-its-own-talk-bot-identity
	 */
	public static function agentIdFromBotUrl(string $url): ?string {
		foreach ([self::BOT_URL_PREFIX, self::LEGACY_BOT_URL_PREFIX] as $prefix) {
			if (str_starts_with($url, $prefix) === true) {
				return self::agentIdIn(suffix: substr($url, strlen($prefix)));
			}
		}

		return null;
	}//end agentIdFromBotUrl()

	/**
	 * The agent uuid a bot url carries after its prefix, or null when it is empty or a path.
	 *
	 * @param string $suffix The url after the bot prefix.
	 *
	 * @return string|null
	 */
	private static function agentIdIn(string $suffix): ?string {
		if (trim($suffix) === '' || str_contains($suffix, '/') === true) {
			return null;
		}

		return $suffix;
	}//end agentIdIn()

	/**
	 * Post a message into a room as the Hermiq bot.
	 *
	 * Best-effort by contract: a room that has been deleted, or a bot that was
	 * disabled or uninstalled while a turn was queued, is a terminal and
	 * NON-RETRYABLE outcome — it must never fail the run.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $message The message body (markdown).
	 * @param string|null $agentId Post under this agent's bot identity; null uses the shared bot.
	 *
	 * @return bool True when the message was posted.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
	 */
	public function postToRoom(string $roomToken, string $message, ?string $agentId = null): bool {
		return ($this->postToRoomReturningId(roomToken: $roomToken, message: $message, agentId: $agentId) !== null);
	}//end postToRoom()

	/**
	 * Post a message into a room as the bot and return its message id.
	 *
	 * The id is what makes a message referenceable later — an approval request
	 * has to be resolvable from a reaction on it, which needs the id spreed
	 * assigned. Callers that do not care use `postToRoom()`.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $message The message body (markdown).
	 * @param string|null $agentId Post under this agent's bot identity; null uses the shared bot.
	 *
	 * @return string|null The posted message's id, or null when it could not be posted.
	 *
	 * @spec openspec/specs/talk-approval-reactions/spec.md#requirement-an-approval-request-posted-to-talk-records-where-it-landed
	 */
	public function postToRoomReturningId(string $roomToken, string $message, ?string $agentId = null): ?string {
		if ($this->isAvailable() === false || $roomToken === '' || trim($message) === '') {
			return null;
		}

		try {
			$room = $this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken);
			$comment = $this->container->get(self::TALK_CHAT_MANAGER)->sendMessage(
				$room,
				null,
				self::ACTOR_BOTS,
				$this->botActorId(agentId: $agentId),
				$message,
				new DateTime()
			);

			return (string)$comment->getId();
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[TalkBridge] Could not post the agent answer into the room',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return null;
		}//end try

	}//end postToRoomReturningId()

	/**
	 * Whether this Talk can edit a bot's own message (the progressive-reply probe).
	 *
	 * @return bool True when spreed exposes message editing and the bot actor shape.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-replies-stream-progressively-where-talk-supports-message-editing
	 */
	public function supportsEditing(): bool {
		if ($this->isAvailable() === false) {
			return false;
		}

		// Older Talk releases lack these; the analysers know only the newest one.
		foreach (['editMessage', 'getComment'] as $method) {
			if (method_exists(self::TALK_CHAT_MANAGER, $method) === false) {
				return false;
			}
		}

		return class_exists(self::TALK_PARTICIPANT) === true
			&& class_exists(self::TALK_ATTENDEE) === true;
	}//end supportsEditing()

	/**
	 * Replace the text of a message the bot posted.
	 *
	 * Guarded like the posts: false, never an exception, when Talk is absent,
	 * cannot edit, or refuses. The edit runs as the same bot actor that posted
	 * the message, so the message's author never changes.
	 *
	 * @param string      $roomToken The Talk room token.
	 * @param string      $messageId The bot's message to edit.
	 * @param string      $newText   The new full text.
	 * @param string|null $agentId   The agent whose bot posted it; null for the shared bot.
	 *
	 * @return bool True when the edit landed.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-replies-stream-progressively-where-talk-supports-message-editing
	 */
	public function editMessage(string $roomToken, string $messageId, string $newText, ?string $agentId = null): bool {
		if ($this->supportsEditing() === false || $roomToken === '' || $messageId === '' || trim($newText) === '') {
			return false;
		}

		try {
			$room = $this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken);
			$chatManager = $this->container->get(self::TALK_CHAT_MANAGER);
			$comment = $chatManager->getComment($room, $messageId);

			$attendeeClass = self::TALK_ATTENDEE;
			$attendee = new $attendeeClass();
			$attendee->setActorType(self::ACTOR_BOTS);
			$attendee->setActorId($this->botActorId(agentId: $agentId));
			$participantClass = self::TALK_PARTICIPANT;
			$participant = new $participantClass($room, $attendee, null);

			$chatManager->editMessage($room, $comment, $participant, new DateTime(), $newText);
			return true;
		} catch (Throwable $e) {
			$this->logger->info(
				message: '[TalkBridge] Could not edit the bot message; delivery falls back to a whole message',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return false;
		}//end try
	}//end editMessage()

	/**
	 * Remove a reaction the bot put on a message — how the ⏳ acknowledgement is
	 * resolved once the answer or the failure notice lands.
	 *
	 * Spreed's `ReactionManager::deleteReactionMessage()` takes the actor's
	 * display name between the actor id and the message id; leaving it out
	 * shifted every argument, the call threw, and the ⏳ stayed for good.
	 *
	 * @param string      $roomToken The Talk room token.
	 * @param string      $messageId The message the reaction is on.
	 * @param string      $reaction  The reaction emoji.
	 * @param string|null $agentId   The agent whose bot reacted; null for the shared bot.
	 *
	 * @return bool True when the reaction was removed.
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-acknowledgement-is-immediate-and-resolves-with-the-answer
	 */
	public function removeReaction(string $roomToken, string $messageId, string $reaction, ?string $agentId = null): bool {
		if ($this->reactionReachable(roomToken: $roomToken, messageId: $messageId) === false) {
			return false;
		}

		try {
			$room = $this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken);
			$this->container->get(self::TALK_REACTION_MANAGER)->deleteReactionMessage(
				$room,
				self::ACTOR_BOTS,
				$this->botActorId(agentId: $agentId),
				self::BOT_NAME,
				(int)$messageId,
				$reaction
			);
			return true;
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[TalkBridge] Could not remove the acknowledging reaction',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return false;
		}
	}//end removeReaction()

	/**
	 * Whether Talk's reactions can be reached for this room and message.
	 *
	 * @param string $roomToken The Talk room token.
	 * @param string $messageId The message the reaction is on.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/instant-talk/spec.md#requirement-acknowledgement-is-immediate-and-resolves-with-the-answer
	 */
	private function reactionReachable(string $roomToken, string $messageId): bool {
		if ($this->isAvailable() === false || class_exists(self::TALK_REACTION_MANAGER) === false) {
			return false;
		}

		return $roomToken !== '' && ctype_digit($messageId) === true;
	}//end reactionReachable()

	/**
	 * Whether the given room is a one-to-one conversation.
	 *
	 * Drives mention gating: in a one-to-one room with the bot every message is
	 * a turn; in a group room the agent answers only when addressed.
	 *
	 * @param string $roomToken The Talk room token.
	 *
	 * @return bool True when the room is one-to-one.
	 *
	 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-the-agent-responds-only-when-addressed-in-a-group-room
	 */
	public function isOneToOne(string $roomToken): bool {
		if ($this->isAvailable() === false || $roomToken === '') {
			return false;
		}

		try {
			$room = $this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken);
			// Room::TYPE_ONE_TO_ONE = 1, Room::TYPE_ONE_TO_ONE_FORMER = 5.
			return in_array((int)$room->getType(), [1, 5], true);
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[TalkBridge] Could not resolve the room type; treating it as a group room',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return false;
		}//end try

	}//end isOneToOne()

	/**
	 * The uids of a room's user participants.
	 *
	 * Used to seed a new conversation's participant roster at bind time. Note
	 * this is a SNAPSHOT: the roster stays explicit thereafter, so "who can use
	 * this agent" never changes silently when someone is later added to a room.
	 *
	 * @param string $roomToken The Talk room token.
	 *
	 * @return string[] The participant uids, or an empty list when unresolvable.
	 *
	 * @spec openspec/specs/talk-shared-sessions/spec.md#requirement-a-session-may-be-taken-up-by-its-owner-or-a-listed-participant
	 */
	public function roomUserIds(string $roomToken): array {
		if ($this->isAvailable() === false || $roomToken === '') {
			return [];
		}

		try {
			$room = $this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken);
			$participants = $this->container->get('OCA\\Talk\\Service\\ParticipantService')
				->getParticipantUserIds($room);

			return $this->uniqueUserIds(participants: $participants);
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[TalkBridge] Could not resolve room participants',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return [];
		}//end try

	}//end roomUserIds()

	/**
	 * A room's display name, or null when Talk is absent or the room cannot be read.
	 *
	 * @param string $roomToken The room token.
	 *
	 * @return string|null The room's name, trimmed, or null.
	 *
	 * @spec openspec/specs/session-channel-continuity/spec.md#requirement-a-session-begun-in-talk-can-be-continued-on-the-chat-page-req-schan-001
	 */
	public function roomName(string $roomToken): ?string {
		if ($this->isAvailable() === false || $roomToken === '') {
			return null;
		}

		$name = $this->fetchRoomName(roomToken: $roomToken);

		if ($name === '') {
			return null;
		}

		return $name;
	}//end roomName()

	/**
	 * The trimmed name of a Talk room; an empty string when it cannot be resolved.
	 *
	 * @param string $roomToken The room token.
	 *
	 * @return string The name, or an empty string.
	 */
	private function fetchRoomName(string $roomToken): string {
		try {
			return trim((string)$this->container->get(self::TALK_MANAGER)->getRoomByToken($roomToken)->getName());
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[TalkBridge] Could not resolve the room name',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
			return '';
		}
	}//end fetchRoomName()

	/**
	 * Whether an agent's own bot is a member of a room: enabled in it.
	 *
	 * Fails closed: Talk absent, an unreadable room or an error reads as not a member.
	 *
	 * @param string $roomToken The room token.
	 * @param string $agentId   The agent's uuid.
	 *
	 * @return bool True when the agent's bot is enabled in the room.
	 *
	 * @spec openspec/changes/tools-post-a-talk-message/specs/nc-native-tools/spec.md#requirement-an-agent-can-post-a-message-in-a-talk-conversation-it-is-a-member-of-req-nctalk-001
	 */
	public function isAgentBotIn(string $roomToken, string $agentId): bool {
		if ($this->isAvailable() === false || $roomToken === '' || trim($agentId) === '') {
			return false;
		}

		$url = self::botUrlFor(agentId: $agentId);
		try {
			return in_array($url, $this->botUrlsIn(roomToken: $roomToken), true);
		} catch (Throwable $e) {
			$this->logger->debug(
				message: '[TalkBridge] Could not resolve the bots of a room',
				context: $this->roomFailure(roomToken: $roomToken, error: $e)
			);
		}

		return false;
	}//end isAgentBotIn()

	/**
	 * The server urls of every bot enabled in a room.
	 *
	 * @param string $roomToken The room token.
	 *
	 * @return array<int, string>
	 *
	 * @throws Throwable When Talk cannot read the room's bots.
	 */
	private function botUrlsIn(string $roomToken): array {
		$urls = [];
		foreach ($this->container->get(self::TALK_BOT_SERVICE)->getBotsForToken($roomToken) as $bot) {
			$urls[] = (string)$bot->getBotServer()->getUrl();
		}

		return $urls;
	}//end botUrlsIn()

	/**
	 * Each non-empty string uid once, in the order spreed listed them.
	 *
	 * @param iterable<mixed> $participants The participant uids as spreed returned them.
	 *
	 * @return string[] The uids.
	 */
	private function uniqueUserIds(iterable $participants): array {
		$uids = [];
		foreach ($participants as $uid) {
			if (is_string($uid) === true && $uid !== '' && in_array($uid, $uids, true) === false) {
				$uids[] = $uid;
			}
		}

		return $uids;
	}//end uniqueUserIds()

	/**
	 * A room call's failure context: where it was logged, the room, then the error.
	 *
	 * @param string    $roomToken The Talk room token.
	 * @param Throwable $error     The failure.
	 *
	 * @return array<string, mixed> The context.
	 */
	private function roomFailure(string $roomToken, Throwable $error): array {
		return ['file' => __FILE__, 'line' => __LINE__, 'roomToken' => $roomToken, 'error' => $error->getMessage()];
	}//end roomFailure()
}//end class
