<?php

/**
 * Hermiq OrganisationOpsStore unit tests (organisation ops objects live in the hermiq register).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\OrganisationOps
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
 * @spec openspec/specs/multi-tenant-ops/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\OrganisationOps;

use OCA\Hermiq\Service\OrganisationOps\OrganisationOpsStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Unit tests for OrganisationOpsStore.
 */
class OrganisationOpsStoreTest extends TestCase {

	/**
	 * Listing reads the schema in the hermiq register and keeps object entities only.
	 *
	 * @return void
	 */
	public function testObjectsKeepsEntitiesOnly(): void {
		$entity  = new ObjectEntity();
		$service = $this->createMock(ObjectService::class);
		$service->expects(self::once())->method('setRegister')->with('hermiq')->willReturnSelf();
		$service->expects(self::once())->method('setSchema')->with('tenantControl')->willReturnSelf();
		$service->expects(self::once())->method('findAll')->with(['limit' => 1000])->willReturn([$entity, ['raw' => true], new stdClass()]);

		self::assertSame([$entity], (new OrganisationOpsStore(objectService: $service))->objects('tenantControl'));
	}//end testObjectsKeepsEntitiesOnly()

	/**
	 * Find targets the hermiq register and the given schema.
	 *
	 * @return void
	 */
	public function testFindTargetsTheRegister(): void {
		$entity  = new ObjectEntity();
		$service = $this->createMock(ObjectService::class);
		$service->expects(self::once())->method('find')->with(
			'uuid-1',
			self::callback(static fn (ObjectFindOptions $o): bool => $o->register === 'hermiq' && $o->schema === 'incident')
		)->willReturn($entity);

		self::assertSame($entity, (new OrganisationOpsStore(objectService: $service))->find('incident', 'uuid-1'));
	}//end testFindTargetsTheRegister()

	/**
	 * Save writes into the hermiq register under the given uuid.
	 *
	 * @return void
	 */
	public function testSaveTargetsTheRegisterAndUuid(): void {
		$entity  = new ObjectEntity();
		$service = $this->createMock(ObjectService::class);
		$service->expects(self::once())->method('saveObject')->with(
			['title' => 'Outage'],
			self::callback(
				static fn (ObjectSaveOptions $o): bool => $o->target->register === 'hermiq'
					&& $o->target->schema === 'incident'
					&& $o->uuid === 'uuid-2'
			)
		)->willReturn($entity);

		self::assertSame(
			$entity,
			(new OrganisationOpsStore(objectService: $service))->save('incident', ['title' => 'Outage'], 'uuid-2')
		);
	}//end testSaveTargetsTheRegisterAndUuid()
}//end class
