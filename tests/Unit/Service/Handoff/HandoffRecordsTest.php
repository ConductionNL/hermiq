<?php

/**
 * Tests for HandoffRecords: create, find, list and store go through OpenRegister without RBAC.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Handoff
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

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Service\Handoff\HandoffRecords;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Handoff\HandoffRecords
 */
class HandoffRecordsTest extends TestCase {

	/**
	 * Create saves the handoff as given and answers the saved object.
	 *
	 * @return void
	 */
	public function testCreateSavesTheHandoffWithoutRbac(): void {
		$saved = new ObjectEntity();
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('saveObject')
			->with(
				$this->callback(static fn (array $object): bool => $object === ['status' => 'waiting']),
				$this->anything(),
				$this->anything(),
				$this->anything()
			)
			->willReturn($saved);

		$this->assertSame($saved, (new HandoffRecords($service))->create(data: ['status' => 'waiting']));
	}//end testCreateSavesTheHandoffWithoutRbac()

	/**
	 * Find answers the object OpenRegister returns.
	 *
	 * @return void
	 */
	public function testFindAnswersTheStoredHandoff(): void {
		$found = new ObjectEntity();
		$service = $this->createMock(ObjectService::class);
		$service->method('find')->willReturn($found);

		$this->assertSame($found, (new HandoffRecords($service))->find(handoffId: 'h-1'));
	}//end testFindAnswersTheStoredHandoff()

	/**
	 * An unknown id raises DoesNotExistException in OpenRegister; find turns it into null.
	 *
	 * @return void
	 */
	public function testFindAnswersNullForAnUnknownId(): void {
		$service = $this->createMock(ObjectService::class);
		$service->method('find')->willThrowException(new DoesNotExistException('none'));

		$this->assertNull((new HandoffRecords($service))->find(handoffId: 'missing'));
	}//end testFindAnswersNullForAnUnknownId()

	/**
	 * Matching reads the handoff schema with the filters and limit it was given.
	 *
	 * @return void
	 */
	public function testMatchingReadsTheHandoffSchemaWithFiltersAndLimit(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('setRegister')->with(HandoffService::REGISTER_SLUG)->willReturnSelf();
		$service->expects($this->once())->method('setSchema')->with(HandoffService::SCHEMA_SLUG)->willReturnSelf();
		$service->expects($this->once())->method('findAll')
			->with($this->callback(static fn (array $config): bool => $config === ['filters' => ['status' => 'waiting'], 'limit' => 5]))
			->willReturn(['a', 'b']);

		$this->assertSame(['a', 'b'], (new HandoffRecords($service))->matching(filters: ['status' => 'waiting'], limit: 5));
	}//end testMatchingReadsTheHandoffSchemaWithFiltersAndLimit()

	/**
	 * Store saves the whole handoff under its uuid.
	 *
	 * @return void
	 */
	public function testStoreSavesTheWholeHandoffUnderItsUuid(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('saveObject')
			->with(
				$this->callback(static fn (array $object): bool => $object === ['status' => 'done']),
				$this->anything(),
				$this->anything(),
				$this->anything()
			)
			->willReturn(new ObjectEntity());

		(new HandoffRecords($service))->store(handoffId: 'h-2', handoff: ['status' => 'done']);
	}//end testStoreSavesTheWholeHandoffUnderItsUuid()
}//end class
