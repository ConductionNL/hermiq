<?php

/**
 * Hermiq SessionCopyPayload
 *
 * What a migrated session or turn should hold, built from its source object.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

/**
 * The properties a copy carries: the source's own, with the turn's parent renamed and a session's origin set.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyPayload {

	/**
	 * The target schema of a migrated message.
	 *
	 * @var string
	 */
	public const TURN_SCHEMA = 'agentsessionturn';

	/**
	 * The target schema of a migrated conversation.
	 *
	 * @var string
	 */
	public const SESSION_SCHEMA = 'agentsession';

	/**
	 * The properties the copy of a source object holds.
	 *
	 * A message calls its parent `conversationId` and a turn calls it `sessionId`; every migrated
	 * session is a person opening a chat, so its origin is `human`.
	 *
	 * @param array<string, mixed> $source       The source object's properties.
	 * @param string               $targetSchema The schema the copy is written to.
	 *
	 * @return array<string, mixed> The properties of the copy.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public static function build(array $source, string $targetSchema): array {
		if ($targetSchema === self::TURN_SCHEMA && isset($source['conversationId']) === true) {
			$source['sessionId'] = $source['conversationId'];
			unset($source['conversationId']);
		}

		if ($targetSchema === self::SESSION_SCHEMA) {
			$source['triggerOrigin'] = 'human';
		}

		return $source;
	}//end build()
}//end class
