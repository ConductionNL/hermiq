<?php

/**
 * Hermiq: The scope a conversation list is narrowed to by a linked object.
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
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The scope a conversation list is narrowed to by a linked object.
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */
class SessionLinkScope {

	/**
	 * The entity the session list is scoped to, from `linkedType` and `linkedId`.
	 *
	 * @param array<string, mixed> $params The query.
	 *
	 * @return array{type: string, id: string}
	 *
	 * @spec openspec/specs/session-entity-links/spec.md
	 */
	public function linkScope(array $params): array {
		$scope = ['type' => '', 'id' => ''];
		foreach (['type' => 'linkedType', 'id' => 'linkedId'] as $key => $param) {
			if (is_scalar($params[$param] ?? null) === true) {
				$scope[$key] = trim((string)$params[$param]);
			}
		}

		return $scope;
	}//end linkScope()

	/**
	 * What a scoped list is scoped to, with the label it is headed with: the
	 * label of the most recently used matching link, null when no session is
	 * linked yet (the client then names the entity itself).
	 *
	 * @param array{type: string, id: string} $scope    The scope.
	 * @param array<int, ObjectEntity>         $sessions The scoped sessions, most recently used first.
	 *
	 * @return array{type: string, id: string, label: string|null}
	 *
	 * @spec openspec/specs/session-entity-links/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionLinks is a set of pure functions over session data; it
	 * holds no state to inject.
	 */
	public function scopeOf(array $scope, array $sessions): array {
		$label = null;
		foreach ($sessions as $session) {
			$link = SessionLinks::linkTo(sessionData: $session->getObject(), type: $scope['type'], id: $scope['id']);
			if ($link !== null && $link['label'] !== '') {
				$label = $link['label'];
				break;
			}
		}

		return $scope + ['label' => $label];
	}//end scopeOf()
}//end class
