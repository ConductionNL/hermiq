<?php

/**
 * Unit tests for the FindsSeedObjectByName trait.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Repair helper, no functional requirement of its own.
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\FindsSeedObjectByName;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The trait finds a seed object by its exact name, in the using class's register, without RBAC.
 */
class FindsSeedObjectByNameTest extends TestCase {

	/**
	 * The object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * A host class that uses the trait and exposes its private finder.
	 *
	 * @var object
	 */
	private object $host;

	/**
	 * Build the host and the object service, whose fluent setters return itself.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();

		$this->host = new class () {
			use FindsSeedObjectByName;

			private const REGISTER_SLUG = 'hermiq';

			/**
			 * Call the trait's private finder.
			 *
			 * @param ObjectService $objectService The object service.
			 * @param string        $schema        The schema slug.
			 * @param string        $name          The exact name.
			 *
			 * @return ObjectEntity|null
			 */
			public function find(ObjectService $objectService, string $schema, string $name): ?ObjectEntity {
				return $this->findByName(objectService: $objectService, schema: $schema, name: $name);
			}
		};
	}//end setUp()

	/**
	 * An object entity whose payload carries a name.
	 *
	 * @param string $name The name.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function entity(string $name): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['name' => $name]);

		return $entity;
	}//end entity()

	/**
	 * The lookup targets the using class's register and the schema, filters by name, and skips RBAC.
	 *
	 * @return void
	 */
	public function testTheLookupTargetsTheRegisterSchemaAndFilter(): void {
		$this->objects->expects(self::once())->method('setRegister')->with('hermiq');
		$this->objects->expects(self::once())->method('setSchema')->with('skill');
		$this->objects->expects(self::once())->method('findAll')->with(
			['filters' => ['name' => 'Researcher'], 'limit' => 50],
			false,
			false
		)->willReturn([]);

		self::assertNull($this->host->find($this->objects, 'skill', 'Researcher'));
	}//end testTheLookupTargetsTheRegisterSchemaAndFilter()

	/**
	 * Only an exact name matches: a near name returned by the filter is passed over.
	 *
	 * @return void
	 */
	public function testOnlyTheExactNameMatches(): void {
		$exact = $this->entity('Researcher');
		$this->objects->method('findAll')->willReturn([$this->entity('Researcher II'), $this->entity('researcher'), $exact]);

		self::assertSame($exact, $this->host->find($this->objects, 'skill', 'Researcher'));
	}//end testOnlyTheExactNameMatches()

	/**
	 * Results that are not object entities are skipped.
	 *
	 * @return void
	 */
	public function testResultsThatAreNotEntitiesAreSkipped(): void {
		$exact = $this->entity('Researcher');
		$this->objects->method('findAll')->willReturn([new stdClass(), ['name' => 'Researcher'], $exact]);

		self::assertSame($exact, $this->host->find($this->objects, 'skill', 'Researcher'));
	}//end testResultsThatAreNotEntitiesAreSkipped()

	/**
	 * Nothing matching gives null, also for an entity without a name.
	 *
	 * @return void
	 */
	public function testNoMatchGivesNull(): void {
		$nameless = $this->createMock(ObjectEntity::class);
		$nameless->method('getObject')->willReturn([]);
		$this->objects->method('findAll')->willReturn([$nameless, $this->entity('Other')]);

		self::assertNull($this->host->find($this->objects, 'skill', 'Researcher'));
	}//end testNoMatchGivesNull()
}//end class
