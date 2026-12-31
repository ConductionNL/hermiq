<?php

/**
 * Unit tests for AgentCrudRecords.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Service\Agent;

use InvalidArgumentException;
use OCA\Hermiq\Service\Agent\AgentCrudRecords;
use OCA\Hermiq\Service\Agent\ReferenceModelSettings;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The agent records read and write the agent schema of the hermiq register, and refuse a bad ensemble by value.
 *
 * @covers \OCA\Hermiq\Service\Agent\AgentCrudRecords
 */
class AgentCrudRecordsTest extends TestCase {

	/**
	 * The object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The reference model settings.
	 *
	 * @var ReferenceModelSettings&MockObject
	 */
	private ReferenceModelSettings $models;

	/**
	 * The records under test.
	 *
	 * @var AgentCrudRecords
	 */
	private AgentCrudRecords $records;

	/**
	 * Build the records on mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->models  = $this->createMock(ReferenceModelSettings::class);
		$this->records = new AgentCrudRecords(objectService: $this->objects, referenceModels: $this->models);
	}//end setUp()

	/**
	 * An agent is found by its id in the agent schema of the hermiq register.
	 *
	 * @return void
	 */
	public function testFindReadsTheAgentSchemaOfTheHermiqRegister(): void {
		$agent = $this->createMock(ObjectEntity::class);
		$this->objects->expects(self::once())->method('find')->with(
			self::identicalTo('agent-1'),
			self::callback(
				static fn (ObjectFindOptions $options): bool => $options->register === 'hermiq' && $options->schema === 'agent'
			)
		)->willReturn($agent);

		self::assertSame($agent, $this->records->find(id: 'agent-1'));
	}//end testFindReadsTheAgentSchemaOfTheHermiqRegister()

	/**
	 * Finding nothing gives null.
	 *
	 * @return void
	 */
	public function testFindGivesNullWhenThereIsNoAgent(): void {
		$this->objects->method('find')->willReturn(null);

		self::assertNull($this->records->find(id: 'missing'));
	}//end testFindGivesNullWhenThereIsNoAgent()

	/**
	 * Insert saves the sanitised payload into the agent schema without a uuid.
	 *
	 * @return void
	 */
	public function testInsertSavesTheSanitisedPayloadWithoutAUuid(): void {
		$saved = $this->createMock(ObjectEntity::class);
		$this->objects->expects(self::once())->method('saveObject')->with(
			self::identicalTo(['name' => 'Scout', 'created' => '2026-12-29T05:00:00+00:00']),
			self::callback(
				static fn (ObjectSaveOptions $options): bool => $options->target->register === 'hermiq'
					&& $options->target->schema === 'agent'
					&& $options->uuid === null
			)
		)->willReturn($saved);

		$result = $this->records->insert(data: ['name' => 'Scout', 'created' => '2026-12-29 05:00:00']);

		self::assertSame($saved, $result);
	}//end testInsertSavesTheSanitisedPayloadWithoutAUuid()

	/**
	 * Replace saves under the agent's own uuid.
	 *
	 * @return void
	 */
	public function testReplaceSavesUnderTheAgentsUuid(): void {
		$saved = $this->createMock(ObjectEntity::class);
		$this->objects->expects(self::once())->method('saveObject')->with(
			self::identicalTo(['name' => 'Scout v2']),
			self::callback(
				static fn (ObjectSaveOptions $options): bool => $options->uuid === 'agent-1'
					&& $options->target->schema === 'agent'
			)
		)->willReturn($saved);

		self::assertSame($saved, $this->records->replace(id: 'agent-1', payload: ['name' => 'Scout v2']));
	}//end testReplaceSavesUnderTheAgentsUuid()

	/**
	 * Remove deletes the agent by uuid in the agent schema.
	 *
	 * @return void
	 */
	public function testRemoveDeletesTheAgentByUuid(): void {
		$this->objects->expects(self::once())->method('deleteObject')->with(
			self::callback(
				static fn (ObjectDeletion $deletion): bool => $deletion->uuid === 'agent-1'
					&& $deletion->target->register === 'hermiq'
					&& $deletion->target->schema === 'agent'
			)
		);

		$this->records->remove(id: 'agent-1');
	}//end testRemoveDeletesTheAgentByUuid()

	/**
	 * An allowed ensemble comes back normalised with no error.
	 *
	 * @return void
	 */
	public function testEnsembleReturnsTheNormalisedModels(): void {
		$this->models->expects(self::once())->method('normalise')->with('raw', 'org-1')->willReturn(['model-a']);

		self::assertSame(
			['ensemble' => ['model-a'], 'error' => null],
			$this->records->ensemble(raw: 'raw', organisation: 'org-1')
		);
	}//end testEnsembleReturnsTheNormalisedModels()

	/**
	 * A refused ensemble carries the reason and no ensemble.
	 *
	 * @return void
	 */
	public function testEnsembleCarriesTheReasonItWasRefused(): void {
		$this->models->method('normalise')->willThrowException(new InvalidArgumentException('Model x is not allowed.'));

		self::assertSame(
			['ensemble' => null, 'error' => 'Model x is not allowed.'],
			$this->records->ensemble(raw: ['x'], organisation: 'org-1')
		);
	}//end testEnsembleCarriesTheReasonItWasRefused()
}//end class
