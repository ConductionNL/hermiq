<?php

/**
 * Hermiq: the provenance columns of a migrated session, read and written directly.
 *
 * Split out of MigrateConversationsToSessions, which decides when they are carried.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair\Migration;

use OCA\Hermiq\Repair\MigrateConversationsToSessions;
use OCA\Hermiq\Repair\Support\RegisterScopedSchema;
use OCP\IDBConnection;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * The owner, organisation, created, updated and archive marker of a migrated
 * object, read from the source row and written onto the copy.
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */
class ProvenanceColumns {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container Resolves OpenRegister's mappers lazily.
	 * @param RegisterScopedSchema $schemas   Resolves a schema slug inside hermiq's register.
	 * @param IDBConnection        $db        Reads and writes the columns.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly RegisterScopedSchema $schemas,
		private readonly IDBConnection $db,
	) {
	}//end __construct()

	/**
	 * The source row's owner, organisation, created, updated and archive marker.
	 *
	 * @param string $sourceTable The unprefixed source table.
	 * @param string $uuid        The object's uuid.
	 *
	 * @return array<string, mixed> The row's provenance columns.
	 *
	 * @throws RuntimeException When the source row is gone.
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function read(string $sourceTable, string $uuid): array {
		// 🔴 READ FROM THE ROW, NOT FROM THE ENTITY. The entities
		// `findDeletedAcrossAllMagicTables()` returns do NOT carry `deleted` hydrated,
		// even though the query selects `*` — measured twice: the migration reported
		// 10 of 10 copied and every archived object still arrived LIVE, with no error
		// anywhere, because `getDeleted()` came back empty. The columns are the only
		// honest source for this.
		$read = $this->db->getQueryBuilder();
		$read->select('_owner', '_organisation', '_created', '_updated', '_deleted')
			->from($sourceTable)
			->where($read->expr()->eq('_uuid', $read->createNamedParameter($uuid)));
		$result = $read->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		if ($row === false || $row === null) {
			throw new RuntimeException('the source row disappeared between read and write');
		}

		return $row;
	}//end read()

	/**
	 * Write the provenance columns onto the copy, directly.
	 *
	 * @param string               $targetTable The unprefixed target table.
	 * @param string               $uuid        The object's uuid.
	 * @param array<string, mixed> $row         The source row's provenance columns.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/session-data-migration/spec.md
	 */
	public function write(string $targetTable, string $uuid, array $row): void {
		// 🔴 A DIRECT COLUMN WRITE, DELIBERATELY, and this is the one place this step
		// leaves the object API. The spec requires uuid, owner, organisation, created,
		// updated and the archive marker to survive EXACTLY, and the write path does
		// not offer that:
		//
		//   - `saveObject()` ignores `@self.deleted`, so an archived object arrives
		//     live. Measured: nine of ten, silently.
		//   - it stamps `_owner` from the acting identity. Impersonating the owner
		//     around the call was tried and did not take: every row landed as
		//     `__system__` rather than `admin`.
		//   - it stamps `_created`/`_updated` with now, so a thread from March claims
		//     to have been written today.
		//
		// Soft-deleting the copy afterwards would be worse still: it rewrites
		// `deletedAt`/`deletedBy` to today and to this migration, losing when and by
		// whom something was really archived.
		$write = $this->db->getQueryBuilder();
		$write->update($targetTable)
			->set('_owner', $write->createNamedParameter($row['_owner']))
			->set('_organisation', $write->createNamedParameter($row['_organisation']))
			->set('_created', $write->createNamedParameter($row['_created']))
			->set('_updated', $write->createNamedParameter($row['_updated']))
			->set('_deleted', $write->createNamedParameter($row['_deleted']))
			->where($write->expr()->eq('_uuid', $write->createNamedParameter($uuid)));
		$write->executeStatement();
	}//end write()

	/**
	 * The unprefixed magic-table name backing one schema in hermiq's register.
	 *
	 * @param string $schemaSlug The schema slug.
	 *
	 * @return string|null The table name for the query builder, or null when unresolvable.
	 *
	 * @spec exclude Local table-name lookup for the archive-marker copy; no behavioural spec.
	 */
	public function tableFor(string $schemaSlug): ?string {
		try {
			$registerMapper = $this->container->get(\OCA\OpenRegister\Db\RegisterMapper::class);
			$schemaMapper = $this->container->get(\OCA\OpenRegister\Db\SchemaMapper::class);
			$mapper = $this->container->get(\OCA\OpenRegister\Db\MagicMapper::class);

			// ⚠️ `find()`, not `findBySlug()` — see RegisterScopedSchema for the same trap.
			$register = $registerMapper->find(id: MigrateConversationsToSessions::REGISTER_SLUG, _rbac: false, _multitenancy: false);
			$schemaId = $this->schemas->idFor(registerSlug: MigrateConversationsToSessions::REGISTER_SLUG, schemaSlug: $schemaSlug);
			if ($schemaId === null) {
				return null;
			}

			$table = $mapper->getTableNameForRegisterSchema(
				register: $register,
				schema: $schemaMapper->find((int) $schemaId)
			);

			// The query builder adds the instance's own table prefix, so hand it the bare
			// name rather than the `oc_`-prefixed one this accessor returns.
			return preg_replace('/^oc_/', '', $table);
		} catch (Throwable) {
			return null;
		}
	}//end tableFor()
}//end class
