<?php

/**
 * Test stub for OpenRegister's TimerSubjectRef.
 *
 * Stands in for OCA\OpenRegister\Kernel\Contracts\TimerSubjectRef when OpenRegister is not installed
 * (standalone CI). Mirrors the members hermiq's once-schedule timer
 * (schedules-onto-engine-triggers 2.1) uses, with the real signatures
 * (openregister main, lib/Kernel/Contracts/TimerSubjectRef.php). The real class ships with OpenRegister.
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

/**
 * Minimal TimerSubjectRef stub.
 */
final class TimerSubjectRef {

	/**
	 * Constructor.
	 *
	 * @param string $type The subject type.
	 * @param string $uuid The subject uuid.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $uuid,
	) {
	}//end __construct()
}//end class
