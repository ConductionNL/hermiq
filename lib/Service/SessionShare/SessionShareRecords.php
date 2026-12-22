<?php

/**
 * Hermiq SessionShareRecords
 *
 * The OpenRegister reads and writes of a session's shares.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\SessionShare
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
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\SessionShare;

use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use Throwable;

/**
 * Finds sessions and stores their shares.
 *
 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
 */
class SessionShareRecords {
	use SanitizesForSaveTrait;

	/**
	 * Register slug.
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * Session schema slug.
	 */
	private const SESSION_SCHEMA = 'agentsession';

	/**
	 * How many shared sessions one listing reads per share key.
	 */
	private const MAX_SHARED_SCAN = 200;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object access.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * A session the caller can read through OpenRegister's own rules, or null.
	 *
	 * @param string $uuid The session uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function readable(string $uuid): ?ObjectEntity {
		try {
			return $this->objectService->find(id: $uuid, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SESSION_SCHEMA));
		} catch (DoesNotExistException) {
			// OpenRegister answers an unknown or unreadable id with this exception as well as with null.
			return null;
		}
	}//end readable()

	/**
	 * A session by uuid without RBAC (the share entry decides), or null.
	 *
	 * @param string $uuid The session uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function any(string $uuid): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SESSION_SCHEMA),
				_rbac: false
			);
		} catch (Throwable) {
			return null;
		}
	}//end any()

	/**
	 * The sessions carrying a share key, newest first, without RBAC.
	 *
	 * @param string $key A `user:<uid>` or `group:<gid>` share key.
	 *
	 * @return array<int, mixed> The found objects (callers keep only ObjectEntity items).
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function withShareKey(string $key): array {
		return $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SESSION_SCHEMA)
			->findAll(
				config: [
					'filters' => ['shareKeys' => $key],
					'sort' => ['_updated' => 'DESC'],
					'limit' => self::MAX_SHARED_SCAN,
				],
				_rbac: false
			);
	}//end withShareKey()

	/**
	 * Store a session's shares and their share keys.
	 *
	 * @param string                           $uuid    The session uuid.
	 * @param array<string, mixed>             $payload The session data as loaded.
	 * @param array<int, array<string, string>> $shares  The shares to store.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-the-owner-shares-a-session-with-named-users-or-groups-req-sshare-001
	 */
	public function saveShares(string $uuid, array $payload, array $shares): void {
		unset($payload['@self'], $payload['id']);
		$payload['sharedWith'] = array_values($shares);
		$payload['shareKeys']  = array_values(
			array_map(static fn (array $share): string => $share['type'] . ':' . $share['id'], $shares)
		);
		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $payload),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SESSION_SCHEMA),
				uuid: $uuid
			)
		);
	}//end saveShares()
}//end class
