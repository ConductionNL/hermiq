<?php

/**
 * Hermiq OnceTimerHold
 *
 * A once schedule that carries a timer: the timer it names and the identity its run acts as.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Schedule;

/**
 * A once schedule that carries a timer.
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */
final class OnceTimerHold {

	/**
	 * Constructor.
	 *
	 * @param string $timerId The timer the schedule names as its clock (`engineTimerId`).
	 * @param string|null $runAs The identity its run acts as, null for nobody.
	 */
	public function __construct(
		public readonly string $timerId,
		public readonly ?string $runAs,
	) {
	}//end __construct()
}//end class
