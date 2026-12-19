<?php

/**
 * Hermiq SessionOrder.
 *
 * The order session lists are shown in: the most recently updated first.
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
 * Orders a list of sessions for display.
 *
 * @spec openspec/specs/session-surface/spec.md
 */
final class SessionOrder {

	/**
	 * The sessions as a list, the most recently updated first; a session without an update time sorts last.
	 *
	 * @param array<array-key, ObjectEntity> $sessions The sessions, keyed or not.
	 *
	 * @return list<ObjectEntity> The sessions, newest first.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	public function newestFirst(array $sessions): array {
		$sessions = array_values($sessions);
		usort(
			$sessions,
			static fn (ObjectEntity $a, ObjectEntity $b): int => ($b->getUpdated()?->getTimestamp() ?? 0) <=> ($a->getUpdated()?->getTimestamp() ?? 0)
		);

		return $sessions;
	}//end newestFirst()
}//end class
