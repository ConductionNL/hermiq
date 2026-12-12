<?php

/**
 * Test stub for OpenRegister's TimerFiring.
 *
 * Stands in for OCA\OpenRegister\Service\Flow\Timer\TimerFiring when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Service/Flow/Timer/TimerFiring.php). The real class ships with OpenRegister.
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

/**
 * Minimal TimerFiring stub.
 */
final class TimerFiring {

	/**
	 * Constructor.
	 *
	 * @param string $kind The firing kind (rung or expiry).
	 * @param string $transition The transition raised.
	 * @param string|null $rungKey The rung key.
	 * @param string|null $rungTrigger The rung trigger.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $transition,
		public readonly ?string $rungKey = null,
		public readonly ?string $rungTrigger = null,
	) {
	}//end __construct()
}//end class
