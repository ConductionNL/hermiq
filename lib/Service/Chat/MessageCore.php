<?php

/**
 * Hermiq MessageCore.
 *
 * The fields every serialized chat turn carries, whichever endpoint returns it.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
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
 * @spec openspec/specs/session-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The shared core of a serialized chat turn.
 *
 * @spec openspec/specs/session-surface/spec.md
 */
final class MessageCore {

	/**
	 * The identity, session, role, content and sources of one turn.
	 *
	 * @param ObjectEntity $message The message object.
	 *
	 * @return array<string, mixed> The core fields.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function fields(ObjectEntity $message): array {
		$data = $message->getObject();

		return [
			'id' => $message->getUuid(),
			'uuid' => $message->getUuid(),
			// 🔴 THE STORED FIELD IS `sessionId`; THE RESPONSE KEY STAYS `conversationId`
			// FOR NOW. session-api-rename moves the backend and explicitly does NOT move
			// the frontend, which is the next spec — so reading the new field while still
			// emitting the old key is what keeps the Chat page working unchanged through
			// this deploy. `sessionId` is emitted alongside it so the frontend has
			// something to move ONTO, and `conversationId` is dropped there.
			// Falling back to the old field keeps a turn written before the migration
			// readable.
			'sessionId' => ($data['sessionId'] ?? $data['conversationId'] ?? null),
			'conversationId' => ($data['sessionId'] ?? $data['conversationId'] ?? null),
			'role' => ($data['role'] ?? null),
			'content' => ($data['content'] ?? null),
			'sources' => ($data['sources'] ?? []),
		];
	}//end fields()
}//end class
