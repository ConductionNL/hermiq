<?php

/**
 * Unit tests for HandoffRecords, the handoff objects' storage seam.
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
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-work-an-agent-starts-and-waits-for-is-recorded-as-a-handoff-req-handoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\Service\Handoff\HandoffRecords;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Every handoff read and write names the handoff schema and skips the caller's RBAC.
 */
class HandoffRecordsTest extends TestCase {

	/**
	 * The doubled object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The records under test.
	 *
	 * @var HandoffRecords
	 */
	private HandoffRecords $records;

	/**
	 * Build the records over a doubled object service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->records = new HandoffRecords($this->objects);
	}//end setUp()

	/**
	 * A created handoff is saved in the handoff schema, and the saved object comes back.
	 *
	 * @return void
	 */
	public function testCreateSavesInTheHandoffSchemaAndReturnsTheEntity(): void {
		$saved = $this->createMock(ObjectEntity::class);
		$captured = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options, bool $_rbac = true, bool $_multitenancy = true) use (&$captured, $saved) {
				$captured = [$object, $options, $_rbac, $_multitenancy];
				return $saved;
			}
		);

		$result = $this->records->create(['status' => 'waiting']);

		$this->assertSame($saved, $result);
		$this->assertSame(['status' => 'waiting'], $captured[0]);
		$this->assertSame(HandoffService::REGISTER_SLUG, $captured[1]->target->register);
		$this->assertSame(HandoffService::SCHEMA_SLUG, $captured[1]->target->schema);
		$this->assertNull($captured[1]->uuid, 'a new handoff gets its uuid from OpenRegister');
		$this->assertFalse($captured[2]);
		$this->assertFalse($captured[3]);
	}//end testCreateSavesInTheHandoffSchemaAndReturnsTheEntity()

	/**
	 * Finding by id reads the handoff schema.
	 *
	 * @return void
	 */
	public function testFindReadsFromTheHandoffSchema(): void {
		$found = $this->createMock(ObjectEntity::class);
		$captured = null;
		$this->objects->expects($this->once())->method('find')->willReturnCallback(
			function ($id, ObjectFindOptions $options, bool $_rbac = true, bool $_multitenancy = true) use (&$captured, $found) {
				$captured = [$id, $options, $_rbac, $_multitenancy];
				return $found;
			}
		);

		$this->assertSame($found, $this->records->find('h-1'));
		$this->assertSame('h-1', $captured[0]);
		$this->assertSame(HandoffService::REGISTER_SLUG, $captured[1]->register);
		$this->assertSame(HandoffService::SCHEMA_SLUG, $captured[1]->schema);
		$this->assertFalse($captured[2]);
		$this->assertFalse($captured[3]);
	}//end testFindReadsFromTheHandoffSchema()

	/**
	 * An unknown id is answered as null, whether OpenRegister throws or returns null.
	 *
	 * @return void
	 */
	public function testFindAnswersNullForAnUnknownHandoff(): void {
		$this->objects->expects($this->exactly(2))->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('gone')),
			null
		);

		$this->assertNull($this->records->find('missing'));
		$this->assertNull($this->records->find('missing-too'));
	}//end testFindAnswersNullForAnUnknownHandoff()

	/**
	 * Listing narrows the object service to the handoff schema and passes the filters and limit.
	 *
	 * @return void
	 */
	public function testMatchingFiltersWithinTheHandoffSchema(): void {
		$register = null;
		$schema = null;
		$this->objects->method('setRegister')->willReturnCallback(
			function ($value) use (&$register) {
				$register = $value;
				return $this->objects;
			}
		);
		$this->objects->method('setSchema')->willReturnCallback(
			function ($value) use (&$schema) {
				$schema = $value;
				return $this->objects;
			}
		);
		$config = null;
		$this->objects->expects($this->once())->method('findAll')->willReturnCallback(
			function (array $config_, bool $_rbac = true, bool $_multitenancy = true) use (&$config) {
				$config = [$config_, $_rbac, $_multitenancy];
				return ['a', 'b'];
			}
		);

		$rows = $this->records->matching(['status' => 'waiting'], 5);

		$this->assertSame(['a', 'b'], $rows);
		$this->assertSame(HandoffService::REGISTER_SLUG, $register);
		$this->assertSame(HandoffService::SCHEMA_SLUG, $schema);
		$this->assertSame(['filters' => ['status' => 'waiting'], 'limit' => 5], $config[0]);
		$this->assertFalse($config[1]);
		$this->assertFalse($config[2]);
	}//end testMatchingFiltersWithinTheHandoffSchema()

	/**
	 * Storing writes the whole handoff over the one with that uuid.
	 *
	 * @return void
	 */
	public function testStoreOverwritesTheHandoffWithThatUuid(): void {
		$captured = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options, bool $_rbac = true, bool $_multitenancy = true) use (&$captured) {
				$captured = [$object, $options, $_rbac, $_multitenancy];
				return $this->createMock(ObjectEntity::class);
			}
		);

		$this->records->store('h-9', ['status' => 'done', 'result' => 'ok']);

		$this->assertSame(['status' => 'done', 'result' => 'ok'], $captured[0]);
		$this->assertSame('h-9', $captured[1]->uuid);
		$this->assertSame(HandoffService::SCHEMA_SLUG, $captured[1]->target->schema);
		$this->assertFalse($captured[2]);
		$this->assertFalse($captured[3]);
	}//end testStoreOverwritesTheHandoffWithThatUuid()
}//end class
