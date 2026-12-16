<?php

/**
 * Test stub of OpenRegister's ObjectSelection value object (lib/Contract/ObjectSelection.php).
 *
 * Unit tests run without OpenRegister installed; the ObjectService stub's
 * searchObjectsPaginated() takes a SearchOptions, as the real one does since
 * OpenRegister replaced its deleted/ids/uses/views parameters with it.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Stubs
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Contract;

/**
 * Which objects a search is restricted to.
 */
final class ObjectSelection {

	/**
	 * @param array|null  $ids  Object ids to restrict to.
	 * @param string|null $uses Restrict to objects used by this one.
	 */
	public function __construct(
		public readonly ?array $ids = null,
		public readonly ?string $uses = null,
	) {
	}//end __construct()
}//end class
