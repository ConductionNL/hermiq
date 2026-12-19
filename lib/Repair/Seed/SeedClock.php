<?php

/**
 * Hermiq SeedClock
 *
 * The current moment in UTC, formatted, for the seed repair steps.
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
 * @spec exclude Clock helper, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Seed;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The current moment in UTC, formatted.
 *
 * @spec exclude Clock helper, no functional requirement of its own.
 */
final class SeedClock {

	/**
	 * The current UTC moment in the given date format.
	 *
	 * @param string $format A `DateTimeInterface::format()` pattern.
	 *
	 * @return string The formatted moment.
	 *
	 * @spec exclude Clock helper, no functional requirement of its own.
	 */
	public function now(string $format): string {
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format($format);
	}//end now()
}//end class
