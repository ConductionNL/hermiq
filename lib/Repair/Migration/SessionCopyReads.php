<?php

/**
 * Hermiq SessionCopyReads
 *
 * How the read-back reaches the migrated data: the source objects of a schema and the stored
 * copy of one object.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

use Closure;

/**
 * The two reads a read-back needs.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyReads {

	/**
	 * Constructor.
	 *
	 * @param Closure $sourcesOf Takes a source schema slug; returns its source objects (ObjectEntity list).
	 * @param Closure $copyOf    Takes a target schema slug and a uuid; returns the stored ObjectEntity or null.
	 */
	public function __construct(
		public readonly Closure $sourcesOf,
		public readonly Closure $copyOf,
	) {
	}//end __construct()
}//end class
