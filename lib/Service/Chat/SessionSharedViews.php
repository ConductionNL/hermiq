<?php

/**
 * Hermiq: What a share recipient sees of a session.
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
 * @spec openspec/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;

/**
 * The read-only views of a session for someone it is shared with.
 *
 * @spec openspec/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
 */
class SessionSharedViews {
	/**
	 * Constructor.
	 *
	 * @param SessionReadAccess                 $readAccess    Decides how a caller reads a session.
	 * @param SessionSerializer                 $serializer    Serializes a shared session.
	 * @param SessionResponses                  $responses     The standard error responses.
	 * @param SessionArchive                    $archive       Archive state and message counts.
	 * @param ConversationParticipation         $participation Owner-or-listed-participant check.
	 * @param SessionShareServiceInterface|null $shares        Who a session is shared with; null when sharing is not wired.
	 */
	public function __construct(
		private readonly SessionReadAccess $readAccess,
		private readonly SessionSerializer $serializer,
		private readonly SessionResponses $responses,
		private readonly SessionArchive $archive,
		private readonly ConversationParticipation $participation,
		private readonly ?SessionShareServiceInterface $shares=null,
	) {
	}//end __construct()

	/**
	 * The answer of `show` for a caller who is not the owner: not found when
	 * refused, the shared read-only view for a share recipient, else null so
	 * the owner path runs.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function show(string $uuid, string $userId): ?JSONResponse {
		[$readAs, $shared] = $this->readAccess->readThroughShare(uuid: $uuid, userId: $userId);
		if ($readAs === 'refused') {
			return $this->responses->notFoundResponse();
		}

		if ($readAs !== 'recipient' || $shared === null) {
			return null;
		}

		$response = $this->serializer->serializeSharedConversation(conversation: $shared, userId: $userId);
		$response['messageCount'] = $this->archive->countMessages(conversationId: $uuid);

		return new JSONResponse(data: $response, statusCode: 200);
	}//end show()

	/**
	 * The sessions shared with the caller, for the "Shared with you" group on /chat.
	 *
	 * @param string $userId The caller.
	 * @param int    $limit  The page size.
	 * @param int    $offset The page start.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function index(string $userId, int $limit, int $offset): JSONResponse {
		$shared = [];
		foreach (($this->shares?->sharedWith(uid: $userId) ?? []) as $session) {
			if ($this->archive->isArchived(conversation: $session) === false
				&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === false
			) {
				$shared[] = $session;
			}
		}

		return new JSONResponse(
			data: [
				'results' => array_map(
					fn (ObjectEntity $conv): array => $this->serializer->serializeSharedConversation(conversation: $conv, userId: $userId),
					array_slice($shared, $offset, $limit)
				),
				'total' => count($shared),
				'limit' => $limit,
				'offset' => $offset,
			],
			statusCode: 200
		);
	}//end index()
}//end class
