<?php

/**
 * Test stand-in for OpenRegister's ReportPeriod: two inclusive dates.
 *
 * @category Test
 * @package  OCA\OpenRegister\Search\Service\Reporting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Test stub, no functional requirement.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Search\Service\Reporting;

if (class_exists(ReportPeriod::class) === false) {
	/**
	 * The period of a report.
	 */
	final class ReportPeriod {

		/**
		 * Constructor.
		 *
		 * @param string $from First date, Y-m-d.
		 * @param string $to   Last date, Y-m-d.
		 */
		public function __construct(public readonly string $from, public readonly string $to) {
		}//end __construct()

	}//end class
}//end if
