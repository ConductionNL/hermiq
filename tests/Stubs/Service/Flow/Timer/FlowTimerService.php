<?php

/**
 * Test stub for OpenRegister's FlowTimerService.
 *
 * Stands in for OCA\OpenRegister\Service\Flow\Timer\FlowTimerService when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Service/Flow/Timer/FlowTimerService.php). The real class ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Service\Flow\Timer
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

namespace OCA\OpenRegister\Service\Flow\Timer;

use DateTimeInterface;
use OCA\OpenRegister\Db\FlowTimer;
use OCA\OpenRegister\Kernel\Contracts\TimerChange;
use OCA\OpenRegister\Kernel\Contracts\TimerSubjectRef;

/**
 * Minimal FlowTimerService stub.
 */
class FlowTimerService {

	/**
	 * Arm a timer.
	 *
	 * @param array<string, mixed> $config The timer configuration.
	 * @param object|string|null $act The arming act, or the release's positional actor.
	 * @param DateTimeInterface|null $now The clock.
	 * @param string|null $actor The arming identity.
	 *
	 * @return FlowTimer The armed timer.
	 */
	public function arm(array $config, object|string|null $act = null, DateTimeInterface|null $now = null, string|null $actor = null): FlowTimer {
		return new FlowTimer();
	}//end arm()

	/**
	 * Cancel every open timer of a subject.
	 *
	 * @param TimerSubjectRef $subject The subject.
	 * @param TimerChange $change Why, who and when.
	 *
	 * @return int How many were cancelled.
	 */
	public function cancelForSubject(TimerSubjectRef $subject, TimerChange $change): int {
		return 0;
	}//end cancelForSubject()
}//end class
