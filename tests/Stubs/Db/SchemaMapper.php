<?php

/**
 * Test stub for OpenRegister SchemaMapper.
 *
 * Stands in for OCA\OpenRegister\Db\SchemaMapper when OpenRegister is not
 * installed (standalone CI). Mirrors only the `find()` signature Hermiq's
 * agent-object-leaf uses to resolve a schema and read its context allowlist. The
 * real mapper ships with OpenRegister (lib/Db/SchemaMapper.php).
 *
 * @category Test
 * @package  OCA\OpenRegister\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db;

use OCA\OpenRegister\Kernel\Contracts\ListQuery;

/**
 * Minimal SchemaMapper stub for standalone unit runs.
 */
class SchemaMapper {

	/**
	 * Resolve a schema by id/slug — mirrors the real mapper's signature.
	 *
	 * @param string|int $id The schema id or slug.
	 * @param array<int,mixed>|null $_extend Extend config (unused in the stub).
	 * @param bool $_rbac Whether RBAC applies.
	 * @param bool $_multitenancy Whether multi-tenancy applies.
	 *
	 * @return Schema The resolved schema.
	 */
	public function find(
		string|int $id,
		?array $_extend = [],
		bool $_rbac = true,
		bool $_multitenancy = true,
	): Schema {
		return new Schema();
	}//end find()

	/**
	 * Resolve a schema by slug within one app's ownership — mirrors the real
	 * mapper's signature (openregister lib/Db/SchemaMapper.php), used by the
	 * agentflow retirement prune.
	 *
	 * @param string $slug The schema slug.
	 * @param string $application The owning app id.
	 *
	 * @return Schema|null The schema, or null when the app owns no such slug.
	 */
	public function findByApplicationAndSlug(string $slug, string $application): ?Schema {
		return null;
	}//end findByApplicationAndSlug()

	/**
	 * Find the schemas with a slug — mirrors the real mapper's signature
	 * (openregister lib/Db/SchemaMapper.php), used by the register-scoped
	 * schema lookup of the session data migration.
	 *
	 * @param string                 $slug              The schema slug.
	 * @param object|int|null        $query             A list query, or a limit for older callers.
	 * @param bool|int               $_rbac             Whether RBAC applies.
	 * @param bool                   $_multitenancy     Whether multi-tenancy applies.
	 * @param bool                   $positionalTenancy Whether positional tenancy applies.
	 * @param int                    $limit             The page size.
	 * @param int                    $offset            The page offset.
	 *
	 * @return array<int, Schema> The schemas with that slug.
	 */
	public function findBySlug(
		string $slug,
		object|int|null $query = null,
		bool|int $_rbac = true,
		bool $_multitenancy = true,
		bool $positionalTenancy = true,
		int $limit = 10,
		int $offset = 0,
	): array {
		return [];
	}//end findBySlug()

	/**
	 * The schemas with this slug on the query's page.
	 *
	 * @param string    $slug         The slug to search for.
	 * @param ListQuery $query        The page: its limit and offset.
	 * @param bool      $multitenancy Whether the organisation filter applies.
	 *
	 * @return array<int, Schema> The schemas with that slug.
	 */
	public function slugMatches(string $slug, ListQuery $query, bool $multitenancy): array {
		return [];
	}//end slugMatches()
}//end class
