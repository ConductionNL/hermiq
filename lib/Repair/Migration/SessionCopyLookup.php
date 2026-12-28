<?php

/**
 * Hermiq SessionCopyLookup
 *
 * Reads one migrated object back from its own table, soft-deleted rows included.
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

use OCA\Hermiq\Repair\MigrateConversationsToSessions;
use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCA\OpenRegister\Db\MagicMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Finds one stored copy by uuid.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
final class SessionCopyLookup {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container Resolves OpenRegister's mappers lazily (it may not be installed).
	 * @param RegisterScopedSchema $schemas   Resolves a schema slug inside hermiq's register.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly RegisterScopedSchema $schemas,
	) {
	}//end __construct()

	/**
	 * The stored object of a target schema and uuid, soft-deleted rows included.
	 *
	 * @param string $schema Target schema slug.
	 * @param string $uuid   The uuid to read.
	 *
	 * @return ObjectEntity|null The stored object, or null when it does not exist.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function find(string $schema, string $uuid): ?ObjectEntity {
		try {
			return $this->findCopy(schema: $schema, uuid: $uuid);
		} catch (Throwable) {
			// The mapper throws when it finds nothing, which is the ordinary case on a
			// first run rather than a fault.
			return null;
		}
	}//end find()

	/**
	 * Look the object up in its own table.
	 *
	 * @param string $schema Target schema slug.
	 * @param string $uuid   The uuid to look for.
	 *
	 * @return ObjectEntity|null The stored object, or null when the schema is unknown.
	 *
	 * @throws Throwable When the mapper finds nothing.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function findCopy(string $schema, string $uuid): ?ObjectEntity {
		$schemaId = $this->schemas->idFor(registerSlug: MigrateConversationsToSessions::REGISTER_SLUG, schemaSlug: $schema);
		if ($schemaId === null) {
			return null;
		}

		// 🔴 `includeDeleted: true`, AND THE MAPPER RATHER THAN ObjectService. Two
			// separate traps, both measured on this step:
			//
			//   - `ObjectService::find()` excludes soft-deleted rows, so an ARCHIVED
			//     session reads as absent. A re-run then reported "8 copied, 2 already
			//     present" when all ten existed, and rewrote nine archived objects —
			//     which is exactly the overwrite the idempotency guarantee forbids,
			//     because it would undo an edit made through the UI afterwards.
			//   - passing `schema:` to `ObjectService::find()` does not guarantee the
			//     answer belongs to it: it returned the SOURCE conversation when asked
			//     for a session with the same uuid, so the one live conversation was
			//     reported "already present" and never migrated at all.
			//
			// The mapper, given register and schema explicitly, reads one table.
		return $this->readRow(uuid: $uuid, schemaId: (int) $schemaId);
	}//end findCopy()

	/**
	 * Read one row of the schema's own table, soft-deleted rows included.
	 *
	 * @param string $uuid     The uuid to look for.
	 * @param int    $schemaId The schema's id.
	 *
	 * @return ObjectEntity The stored object.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	private function readRow(string $uuid, int $schemaId): ObjectEntity {
		return $this->container->get(MagicMapper::class)->find(
			identifier: $uuid,
			register: $this->container->get(RegisterMapper::class)->find(
				id: MigrateConversationsToSessions::REGISTER_SLUG,
				_rbac: false,
				_multitenancy: false
			),
			schema: $this->container->get(SchemaMapper::class)->find($schemaId),
			includeDeleted: true,
			_rbac: false,
			_multitenancy: false
		);
	}//end readRow()
}//end class
