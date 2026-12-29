<?php

/**
 * Hermiq: which sessions a caller may read, and how it reads one through a share.
 *
 * Split out of SessionController, which keeps the routes and their order of checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Which sessions a caller may read, and how it reads one through a share.
 *
 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
 */
class SessionReadAccess {

	/**
	 * Constructor.
	 *
	 * @param ObjectService                     $objectService Reads the sessions.
	 * @param ConversationParticipation         $participation Owner-or-listed-participant read check.
	 * @param SessionArchive                    $archive       Finds a session without the permission check.
	 * @param SessionShareServiceInterface|null $shares        The shares, when sharing is available.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ConversationParticipation $participation,
		private readonly SessionArchive $archive,
		private readonly ?SessionShareServiceInterface $shares = null,
	) {
	}//end __construct()

	/**
	 * Every session the user may read: the ones they own, then the ones they are listed
	 * in, de-duplicated, newest first. The participants filter is a JSON-array contains
	 * match in OpenRegister; the permission is re-checked here, so a wider match can
	 * never list a session the user may not read.
	 *
	 * @param string $userId The caller.
	 *
	 * @return ObjectEntity[] The sessions.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	public function listReadable(string $userId): array {
		$sessions = [];
		foreach (['userId', 'participants'] as $field) {
			foreach ($this->readableBy(field: $field, userId: $userId) as $session) {
				$sessions[(string)$session->getUuid()] = $session;
			}
		}

		$sessions = array_values($sessions);
		usort(
			$sessions,
			static fn (ObjectEntity $a, ObjectEntity $b): int => ($b->getUpdated()?->getTimestamp() ?? 0) <=> ($a->getUpdated()?->getTimestamp() ?? 0)
		);

		return $sessions;
	}//end listReadable()

	/**
	 * The sessions whose given field names the user, kept only where the user may take a turn.
	 *
	 * @param string $field  The session field to match: `userId` or `participants`.
	 * @param string $userId The caller.
	 *
	 * @return ObjectEntity[] The sessions the user may read.
	 */
	private function readableBy(string $field, string $userId): array {
		$found = $this->objectService
			->setRegister(SessionSchemas::REGISTER_SLUG)
			->setSchema(SessionSchemas::CONVERSATION_SCHEMA)
			->findAll(
				config: [
					'filters' => [$field => $userId],
					'sort' => ['_updated' => 'DESC'],
					'limit' => SessionSchemas::MAX_CONVERSATION_SCAN,
				]
			);

		return array_filter(
			$found,
			fn ($session): bool => ($session instanceof ObjectEntity) === true
				&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true
		);
	}//end readableBy()

	/**
	 * How the caller reads the session through a share. `owner` covers the
	 * owner and a participant, who read through the normal path below;
	 * `recipient` is a user the session is shared with, directly or through a
	 * group, who reads and does nothing else; `refused` is anyone else, who
	 * gets the same 404 as a session that does not exist. A session that
	 * cannot be read at all is left to the normal path too.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return array{0: string, 1: ObjectEntity|null} The way in and, for a recipient, the session.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function readThroughShare(string $uuid, string $userId): array {
		if ($this->shares === null) {
			return ['owner', null];
		}

		// An unreadable session is left to the owner path, which answers it as before.
		$session = $this->archive->findUnchecked(uuid: $uuid);
		if ($session === null || $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true) {
			return ['owner', null];
		}

		if ($this->shares->shareFor(sessionData: $session->getObject(), uid: $userId) !== null) {
			return ['recipient', $session];
		}

		return ['refused', null];
	}//end readThroughShare()
}//end class
