<?php

/**
 * Hermiq OnceTimerSubject
 *
 * The schedule a one-shot timer is armed for: its uuid, organisation and name.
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
 * The schedule a one-shot timer is armed for.
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */
final class OnceTimerSubject {

	/**
	 * Constructor.
	 *
	 * @param string $uuid The schedule object's uuid (the timer's subject).
	 * @param string $organisation The schedule's organisation (the timer's tenant).
	 * @param string $name The schedule's display name (the timer's title).
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly string $organisation,
		public readonly string $name,
	) {
	}//end __construct()
}//end class
