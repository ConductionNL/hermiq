<?php

/**
 * Hermiq SeedSkillRun
 *
 * One seed skill being seeded: OpenRegister's ObjectService, the progress output and the skill's name.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Seed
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

namespace OCA\Hermiq\Repair\Seed;

use OCP\Migration\IOutput;

/**
 * One seed skill being seeded: OpenRegister's ObjectService, the progress output and the skill's name.
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */
final class SeedSkillRun {

	/**
	 * Constructor.
	 *
	 * @param object  $objectService OpenRegister's ObjectService.
	 * @param IOutput $output        Progress reporting.
	 * @param string  $name          The seed skill's name.
	 *
	 * @spec exclude Parameter object, no functional requirement of its own.
	 */
	public function __construct(
		public readonly object $objectService,
		public readonly IOutput $output,
		public readonly string $name,
	) {
	}//end __construct()
}//end class
