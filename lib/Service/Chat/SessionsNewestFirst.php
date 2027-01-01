<?php
/**
 * Hermiq: a list of sessions, most recently updated first.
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

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Orders sessions by their last update, newest first; a session never updated counts as the oldest.
 *
 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
 */
final class SessionsNewestFirst {
	/**
	 * The sessions as a list, most recently updated first.
	 *
	 * @param array<array-key, ObjectEntity> $sessions The sessions, keyed any way.
	 *
	 * @return list<ObjectEntity> The sessions, newest first.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	public function sort(array $sessions): array {
		$sessions = array_values($sessions);
		usort(
			$sessions,
			static fn (ObjectEntity $a, ObjectEntity $b): int => ($b->getUpdated()?->getTimestamp() ?? 0) <=> ($a->getUpdated()?->getTimestamp() ?? 0)
		);

		return $sessions;
	}//end sort()
}//end class
