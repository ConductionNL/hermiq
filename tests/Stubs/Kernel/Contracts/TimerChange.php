<?php

/**
 * Test stub for OpenRegister's TimerChange.
 *
 * Stands in for OCA\OpenRegister\Kernel\Contracts\TimerChange when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Kernel/Contracts/TimerChange.php). The real class ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Kernel\Contracts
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

namespace OCA\OpenRegister\Kernel\Contracts;

use DateTimeInterface;

/**
 * Minimal TimerChange stub.
 */
final class TimerChange {

	/**
	 * Constructor.
	 *
	 * @param string $reason Why.
	 * @param string|null $actor The acting identity.
	 * @param DateTimeInterface|null $now The clock.
	 */
	public function __construct(
		public readonly string $reason,
		public readonly ?string $actor = null,
		public readonly ?DateTimeInterface $now = null,
	) {
	}//end __construct()
}//end class
