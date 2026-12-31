<?php

/**
 * Minimal OpenRegister RegisterMapper stub for standalone unit runs.
 *
 * Registered at TEST TIME only by tests/bootstrap.php — see the note there on
 * why these mappings must not live in composer.json `autoload-dev`.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db;

/**
 * Minimal RegisterMapper stub.
 */
class RegisterMapper {

	/**
	 * Resolve a register by id or slug.
	 *
	 * @param string|int $id The register id or slug.
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multi-tenancy applies.
	 *
	 * @return Register The resolved register.
	 */
	public function find(string|int $id, bool $_rbac = true, bool $_multitenancy = true): Register {
		return new Register();
	}//end find()

	/**
	 * List registers — mirrors the real mapper's signature
	 * (openregister lib/Db/RegisterMapper.php), used by the agentflow
	 * retirement prune to unlink a deleted schema id.
	 *
	 * @param array<string,mixed>|null $filters Column filters.
	 * @param bool $_multitenancy Whether multi-tenancy applies.
	 *
	 * @return Register[] The registers.
	 */
	public function findAll(array|null $filters=[], bool $_multitenancy=true): array {
		return [];
	}//end findAll()

	/**
	 * Persist a changed register — the real mapper inherits
	 * `QBMapper::update(Entity)`; the stub narrows to the one entity hermiq
	 * ever passes.
	 *
	 * @param Register $entity The register to update.
	 *
	 * @return Register The updated register.
	 */
	public function update(Register $entity): Register {
		return $entity;
	}//end update()
}//end class
