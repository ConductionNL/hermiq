<?php

/**
 * Hermiq TalkRoomRecorder.
 *
 * Writes a created Talk room back onto its session, and reads the session again
 * when that write is reported as failed.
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
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Talk;

use OCA\Hermiq\Service\ObjectSaver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Records a created room on its session.
 *
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
 */
class TalkRoomRecorder {

	/**
	 * Register slug for session objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Schema slug for session objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * Constructor.
	 *
	 * @param ObjectService   $objectService Records the room back onto the session.
	 * @param LoggerInterface $logger        PSR-3 logger.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Record a created room on the session.
	 *
	 * @param ObjectEntity $conversation The session.
	 * @param string $token The room token.
	 *
	 * @return ObjectEntity The saved session.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function record(ObjectEntity $conversation, string $token): ObjectEntity {
		$payload = $conversation->getObject();
		$payload['talkRoomToken'] = $token;
		$payload['talkRoomOrigin'] = TalkRoomBinding::ORIGIN_CREATED;

		return (new ObjectSaver())->save(
			objectService: $this->objectService,
			object: $payload,
			target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
			options: ['uuid' => (string)$conversation->getUuid()]
		);
	}//end record()

	/**
	 * Log a failed room record and answer the session as stored.
	 *
	 * @param ObjectEntity $conversation The session.
	 * @param Throwable $error What failed.
	 *
	 * @return ObjectEntity The session as stored, or the copy in hand.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	public function afterFailure(ObjectEntity $conversation, Throwable $error): ObjectEntity {
		$this->logger->warning(
			message: '[TalkSessionRoom] Could not record the room on the session',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'uuid' => (string)$conversation->getUuid(),
				'error' => $error->getMessage(),
			]
		);

		// 🔴 Re-read rather than returning the copy we came in with.
		//
		// The write and the OBJECT-EVENT DISPATCH that follows it share this
		// try block, and the dispatch runs other apps' listeners. One of
		// those throwing means the row was already written — observed live,
		// where an unrelated app's listener raised on its own field and
		// this method reported failure for a save that had succeeded. The
		// caller would then hand the client a session with no room while
		// the stored session had one, and nothing would ever reconcile them.
		return $this->reread(conversation: $conversation);
	}//end afterFailure()

	/**
	 * Re-read a session, falling back to the copy in hand.
	 *
	 * @param ObjectEntity $conversation The session as last known.
	 *
	 * @return ObjectEntity The stored session, or the copy when it cannot be read.
	 *
	 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
	 */
	private function reread(ObjectEntity $conversation): ObjectEntity {
		try {
			$fresh = $this->objectService->find(
				id: (string)$conversation->getUuid(),
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);

			if ($fresh instanceof ObjectEntity) {
				return $fresh;
			}
		} catch (Throwable $e) {
			// Fall through — the copy in hand is still a usable session.
		}

		return $conversation;
	}//end reread()
}//end class
