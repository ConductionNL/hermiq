<?php

/**
 * Resolves the live user a mirrored schedule run declares as its identity.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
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
 * Picks the bound agent's acting user, else the schedule owner, when it is live.
 *
 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
 */
class ScheduleRunAsResolver {

	/**
	 * OpenRegister register slug that holds hermiq objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for agent objects (actingUser resolution).
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads agents.
	 * @param IUserManager $userManager Proves a resolved runAs names a live user.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly IUserManager $userManager,
	) {

	}//end __construct()

	/**
	 * The uid a mirrored run declares as runAs, or null when none is live.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 *
	 * @return string|null The uid to declare as runAs, or null.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-mirrored-run-declares-and-re-enters-its-governed-identity
	 */
	public function resolve(ObjectEntity $schedule): ?string {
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
	}//end resolve()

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
	 */
	private function isLiveUser(string $uid): bool {
		$user = $this->userManager->get($uid);

		return ($user !== null && $user->isEnabled() === true);
	}//end isLiveUser()
}//end class
