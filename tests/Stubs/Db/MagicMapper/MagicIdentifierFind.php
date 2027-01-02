<?php

/**
 * Test stub for OpenRegister's MagicIdentifierFind.
 *
 * Stands in for OCA\OpenRegister\Db\MagicMapper\MagicIdentifierFind when OpenRegister is not installed
 * (standalone CI), with the real signature (openregister main). The real class
 * ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Db\MagicMapper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db\MagicMapper;

/**
 * Which object one find looks up: its identifier, whether deleted rows count, and an optional register scope.
 */
final class MagicIdentifierFind {

	/**
	 * Constructor.
	 *
	 * @param string|int $identifier      The id, uuid, slug or uri.
	 * @param bool       $includeDeleted  Whether soft-deleted objects are found too.
	 * @param int|null   $registerIdScope The register the object must belong to, or null for any.
	 */
	public function __construct(
		public readonly string|int $identifier,
		public readonly bool $includeDeleted=false,
		public readonly ?int $registerIdScope=null,
	) {
	}//end __construct()
}//end class
