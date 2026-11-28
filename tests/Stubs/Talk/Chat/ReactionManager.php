<?php

/**
 * Test stub for OCA\Talk\Chat\ReactionManager (spreed 24.0.8, stable34).
 *
 * Only deleteReactionMessage() is modelled, with spreed's real signature
 * (lib/Chat/ReactionManager.php):
 *   deleteReactionMessage(Room $chat, string $actorType, string $actorId,
 *       string $actorDisplayName, int $messageId, string $reaction): IComment
 * A call with the wrong arity or types fails here as it fails in Talk.
 * Hermiq ignores the return value, so the stub returns void.
 *
 * @category Stub
 * @package  OCA\Talk\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Talk\Chat;

/**
 * Minimal stub of the spreed reaction manager.
 */
class ReactionManager {

	/**
	 * The calls made, in order.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	public array $deleted = [];

	/**
	 * Remove a reaction from a message.
	 *
	 * @param object $chat             The room.
	 * @param string $actorType        The reacting actor's type.
	 * @param string $actorId          The reacting actor's id.
	 * @param string $actorDisplayName The reacting actor's display name.
	 * @param int    $messageId        The message the reaction is on.
	 * @param string $reaction         The reaction emoji.
	 *
	 * @return void
	 */
	public function deleteReactionMessage(
		object $chat,
		string $actorType,
		string $actorId,
		string $actorDisplayName,
		int $messageId,
		string $reaction
	): void {
		$this->deleted[] = [$actorType, $actorId, $actorDisplayName, $messageId, $reaction];
	}//end deleteReactionMessage()
}//end class
