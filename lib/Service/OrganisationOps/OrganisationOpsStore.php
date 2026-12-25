<?php

/**
 * Hermiq OrganisationOpsStore.
 *
 * The OpenRegister reads and writes behind the organisation operational
 * controls: the caller's own objects of one Hermiq schema, loaded through
 * ObjectService with RBAC and multitenancy on, so nothing crosses a tenant.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\OrganisationOps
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
 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\OrganisationOps;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Loads, finds and saves the caller's Hermiq objects of one schema.
 *
 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
 */
class OrganisationOpsStore {

	/**
	 * The Hermiq register slug.
	 *
	 * @var string
	 */
	public const REGISTER_SLUG = 'hermiq';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object CRUD (RBAC + multitenancy ON).
	 *
	 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * The caller's objects of a schema, up to 1000.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return ObjectEntity[]
	 *
	 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
	 */
	public function objects(string $schema): array {
		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema($schema)
			->findAll(config: ['limit' => 1000]);

		$out = [];
		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity) {
				$out[] = $object;
			}
		}

		return $out;
	}//end objects()

	/**
	 * One object of a schema by its uuid, null when the caller cannot see it.
	 *
	 * @param string $schema The schema slug.
	 * @param string $uuid   The object uuid.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
	 */
	public function find(string $schema, string $uuid): ?ObjectEntity {
		return $this->objectService->find(id: $uuid, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: $schema));
	}//end find()

	/**
	 * Save an object of a schema, creating it when the uuid is null.
	 *
	 * @param string               $schema The schema slug.
	 * @param array<string, mixed> $data   The object data.
	 * @param string|null          $uuid   The object to update, null to create one.
	 *
	 * @return ObjectEntity The saved object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#1-tenantopsservice
	 */
	public function save(string $schema, array $data, ?string $uuid=null): ObjectEntity {
		return $this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $schema),
				uuid: $uuid
			)
		);
	}//end save()
}//end class
