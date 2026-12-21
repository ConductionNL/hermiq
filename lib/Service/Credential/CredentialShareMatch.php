<?php

/**
 * Hermiq CredentialShareMatch.
 *
 * Whether a brokered credential's `sharedWith` grants the acting user use.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Credential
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
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Credential;

use OCP\IGroupManager;

/**
 * Reads a credential's share list the way OpenRegister's broker share guard does.
 *
 * An entry `{type, id, permission}` names a user or a group the user is in and
 * grants `use` (or gives no permission, which the broker reads as `use`). A
 * credential that declares an organisation is only matched inside it: a share
 * narrows access within a tenant and never crosses one. This is a candidate
 * test only; the broker re-runs its own guard before any secret is touched.
 *
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */
final class CredentialShareMatch {

	/**
	 * The permissions on a share entry that grant use.
	 *
	 * @var array<int, string|null>
	 */
	private const SHARE_USE = ['use', null];

	/**
	 * Constructor.
	 *
	 * @param IGroupManager|null $groupManager Answers group shares; without it a group share matches nobody.
	 */
	public function __construct(
		private readonly ?IGroupManager $groupManager = null,
	) {
	}//end __construct()

	/**
	 * Whether a credential's `sharedWith` grants the actor use, inside its organisation.
	 *
	 * @param array<string, mixed> $data  The credential's data (`getObject()`).
	 * @param CredentialActor      $actor The acting user and organisation.
	 *
	 * @return bool True when an entry names the user or one of their groups with `use`.
	 *
	 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
	 */
	public function grantsUse(array $data, CredentialActor $actor): bool {
		$sharedWith = ($data['sharedWith'] ?? null);
		if (is_array($sharedWith) === false || $sharedWith === [] || $actor->hasUser() === false) {
			return false;
		}

		if (self::sameOrganisation(data: $data, actor: $actor) === false) {
			return false;
		}

		return $this->anyEntryGrantsUse(sharedWith: $sharedWith, userId: (string)$actor->userId);
	}//end grantsUse()

	/**
	 * Whether any share entry names the user or one of their groups with `use`.
	 *
	 * @param array<int|string, mixed> $sharedWith The share entries.
	 * @param string                   $userId     The acting user.
	 *
	 * @return bool True when one entry grants use.
	 */
	private function anyEntryGrantsUse(array $sharedWith, string $userId): bool {
		foreach ($sharedWith as $entry) {
			if ($this->grantsUseTo(entry: $entry, userId: $userId) === true) {
				return true;
			}
		}

		return false;
	}//end anyEntryGrantsUse()

	/**
	 * Whether the credential belongs to the actor's organisation; one without an organisation belongs to every.
	 *
	 * @param array<string, mixed> $data  The credential's data.
	 * @param CredentialActor      $actor The acting user and organisation.
	 *
	 * @return bool
	 */
	private static function sameOrganisation(array $data, CredentialActor $actor): bool {
		$organisation = (string)($data['organisation'] ?? '');
		return $organisation === '' || $organisation === (string)$actor->organisation;
	}//end sameOrganisation()

	/**
	 * Whether one share entry carries a use permission and names the user.
	 *
	 * @param mixed  $entry  The share entry, as stored.
	 * @param string $userId The acting user.
	 *
	 * @return bool True when the entry grants the user use.
	 */
	private function grantsUseTo(mixed $entry, string $userId): bool {
		return is_array($entry) === true
			&& in_array(($entry['permission'] ?? null), self::SHARE_USE, true) === true
			&& $this->namesUser(entry: $entry, userId: $userId) === true;
	}//end grantsUseTo()

	/**
	 * Whether a share entry names the user, or a group the user is in.
	 *
	 * @param array<string, mixed> $entry  The share entry.
	 * @param string               $userId The acting user.
	 *
	 * @return bool True when the entry names them.
	 */
	private function namesUser(array $entry, string $userId): bool {
		$id = ($entry['id'] ?? null);
		if (is_string($id) === false || $id === '') {
			return false;
		}

		$type = ($entry['type'] ?? null);
		if ($type === 'user') {
			return $id === $userId;
		}

		return $type === 'group' && $this->groupManager?->isInGroup(userId: $userId, group: $id) === true;
	}//end namesUser()
}//end class
