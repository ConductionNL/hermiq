<?php

/**
 * Test stub for OpenRegister's RegisterSchema.
 *
 * Stands in for OCA\OpenRegister\Db\RegisterSchema when OpenRegister is not installed
 * (standalone CI), with the real signature (openregister main). The real class
 * ships with OpenRegister.
 *
 * @category Test
 * @package  OCA\OpenRegister\Db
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

namespace OCA\OpenRegister\Db;

/**
 * A register and one of its schemas: the pair that names one magic table.
 */
final class RegisterSchema {

	/**
	 * Constructor.
	 *
	 * @param Register $register The register.
	 * @param Schema   $schema   The schema.
	 */
	public function __construct(
		public readonly Register $register,
		public readonly Schema $schema,
	) {
	}//end __construct()

	/**
	 * The register's id.
	 *
	 * @return int
	 */
	public function registerId(): int {
		return $this->register->getId();
	}//end registerId()

	/**
	 * The schema's id.
	 *
	 * @return int
	 */
	public function schemaId(): int {
		return $this->schema->getId();
	}//end schemaId()
}//end class
