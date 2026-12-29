<?php

/**
 * Hermiq RefreshedSeedSkill
 *
 * A stored seed skill and the freshness payload to save over it.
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

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * A stored seed skill and the freshness payload to save over it.
 *
 * @spec exclude Parameter object, no functional requirement of its own.
 */
final class RefreshedSeedSkill {

	/**
	 * Constructor.
	 *
	 * @param ObjectEntity         $skill   The stored skill.
	 * @param array<string, mixed> $payload The payload from the freshness service.
	 *
	 * @spec exclude Parameter object, no functional requirement of its own.
	 */
	public function __construct(
		public readonly ObjectEntity $skill,
		public readonly array $payload,
	) {
	}//end __construct()
}//end class
