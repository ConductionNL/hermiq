<?php

/**
 * Test stand-in for OpenRegister's ReportTemplateGenerator.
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

if (class_exists(ReportTemplateGenerator::class) === false) {
	/**
	 * Returns an empty JSON document; a test subclasses it to render a fixture.
	 */
	class ReportTemplateGenerator {

		/**
		 * Generate a report.
		 *
		 * @param array<string, mixed> $template The bound template.
		 * @param ReportPeriod         $period   The period.
		 * @param string               $format   The format.
		 *
		 * @return array{mime: string, filename: string, bytes: string}
		 */
		public function generate(array $template, ReportPeriod $period, string $format): array {
			return ['mime' => 'application/json', 'filename' => 'report.json', 'bytes' => '{"sections":[]}'];
		}//end generate()

	}//end class
}//end if
