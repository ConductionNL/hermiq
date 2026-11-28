<?php

/**
 * Test stub for OpenRegister's FlowTimerFiredEvent.
 *
 * Stands in for OCA\OpenRegister\Event\FlowTimerFiredEvent when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Event/FlowTimerFiredEvent.php). The real class ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Event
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

namespace OCA\OpenRegister\Event;

use OCA\OpenRegister\Kernel\Contracts\FlowTimerInterface;
use OCA\OpenRegister\Service\Flow\Timer\TimerFiring;
use OCP\EventDispatcher\Event;

/**
 * Minimal FlowTimerFiredEvent stub (the escalation notice is left out).
 */
class FlowTimerFiredEvent extends Event {

	/**
	 * Constructor.
	 *
	 * @param FlowTimerInterface $timer The timer that fired.
	 * @param TimerFiring $firing The kind and transition.
	 */
	public function __construct(
		private readonly FlowTimerInterface $timer,
		private readonly TimerFiring $firing,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The timer that fired.
	 *
	 * @return FlowTimerInterface
	 */
	public function getTimer(): FlowTimerInterface {
		return $this->timer;
	}//end getTimer()

	/**
	 * The firing kind.
	 *
	 * @return string
	 */
	public function getKind(): string {
		return $this->firing->kind;
	}//end getKind()
}//end class
