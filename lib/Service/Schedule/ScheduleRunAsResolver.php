<?php

/**
 * Hermiq ScheduleRunAsResolver.
 *
 * The identity a mirrored schedule run acts as: the bound agent's live
 * actingUser, else the schedule owner.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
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
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserManager;
use Throwable;

/**
 * Resolves the live identity a mirrored schedule run acts as.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
 */
final class ScheduleRunAsResolver {

	/**
	 * The register slug.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The agent schema slug.
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads the bound agent.
	 * @param IUserManager  $userManager   Proves a resolved runAs names a live user.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly IUserManager $userManager,
	) {
	}//end __construct()

	/**
	 * The identity a mirrored run acts as, or null when nobody live resolves.
	 *
	 * The bound agent's `actingUser` when it names a live, enabled user,
	 * otherwise the schedule's owner. This mirrors EXISTING consent; it never
	 * widens (ADR-099).
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null The uid to declare as runAs, or null.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	public function resolveRunAs(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();

		$actingUser = $this->liveUserOrNull(uid: $this->agentActingUser(agentId: (string)($data['agentId'] ?? '')));
		if ($actingUser !== null) {
			return $actingUser;
		}

		$owner = trim((string)($schedule->getOwner() ?? ''));
		if ($owner === '') {
			return null;
		}

		return $this->liveUserOrNull(uid: $owner);
	}//end resolveRunAs()

	/**
	 * A uid when it names a live user, null otherwise.
	 *
	 * @param string|null $uid The uid.
	 *
	 * @return string|null The live uid, or null.
	 */
	private function liveUserOrNull(?string $uid): ?string {
		if ($uid !== null && $this->isLiveUser(uid: $uid) === true) {
			return $uid;
		}

		return null;

	}//end liveUserOrNull()

	/**
	 * The bound agent's raw actingUser, or null when unset or unreadable.
	 *
	 * @param string $agentId The agent uuid.
	 *
	 * @return string|null The actingUser, or null.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	private function agentActingUser(string $agentId): ?string {
		if ($agentId === '') {
			return null;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		if ($agent === null) {
			return null;
		}

		$actingUser = trim((string)($agent->getObject()['actingUser'] ?? ''));
		if ($actingUser === '') {
			return null;
		}

		return $actingUser;
	}//end agentActingUser()

	/**
	 * Whether the uid names an existing, enabled user.
	 *
	 * @param string $uid The uid to check.
	 *
	 * @return boolean Whether the user is live.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	private function isLiveUser(string $uid): bool {
		$user = $this->userManager->get($uid);

		return ($user !== null && $user->isEnabled() === true);
	}//end isLiveUser()
}//end class
