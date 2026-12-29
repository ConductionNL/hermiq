<?php

/**
 * Test stand-in for OpenRegister's ReportParameters: binds `$param` markers.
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

if (class_exists(ReportParameters::class) === false) {
	/**
	 * Replaces every `{"$param": name}` marker with the supplied value.
	 */
	class ReportParameters {

		/**
		 * Bind the supplied values into the template.
		 *
		 * @param array<string, mixed> $template The template.
		 * @param array<string, mixed> $values   Values by parameter name.
		 *
		 * @return array<string, mixed>
		 */
		public function bind(array $template, array $values): array {
			return $this->walk(node: $template, values: $values);
		}//end bind()

		/**
		 * Walk a node, replacing markers.
		 *
		 * @param mixed                $node   The node.
		 * @param array<string, mixed> $values Values by parameter name.
		 *
		 * @return mixed
		 */
		private function walk(mixed $node, array $values): mixed {
			if (is_array($node) === false) {
				return $node;
			}

			if (array_key_exists('$param', $node) === true) {
				return $values[$node['$param']];
			}

			return array_map(fn (mixed $child): mixed => $this->walk(node: $child, values: $values), $node);
		}//end walk()

	}//end class
}//end if
