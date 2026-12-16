<?php

/**
 * Test stub of OpenRegister's SearchOptions value object (lib/Contract/SearchOptions.php).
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
 * The search options of ObjectService::searchObjectsPaginated().
 */
final class SearchOptions {

	/**
	 * @param ObjectSelection $selection         Ids and uses to restrict the search to.
	 * @param array|null      $views             View ids whose filters apply.
	 * @param bool            $viewScopeRequired Whether a view scope must apply.
	 * @param bool            $deleted           Whether to include soft-deleted objects.
	 */
	public function __construct(
		public readonly ObjectSelection $selection = new ObjectSelection(),
		public readonly ?array $views = null,
		public readonly bool $viewScopeRequired = false,
		public readonly bool $deleted = false,
	) {
	}//end __construct()
}//end class
