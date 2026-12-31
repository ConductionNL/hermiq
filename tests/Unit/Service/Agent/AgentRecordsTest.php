<?php

/**
 * Agent records are read and stored in the hermiq register's agent schema, and an
 * agent's schedules are counted in its schedule schema.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-be-switched-off-and-on-without-deleting-it-req-agoff-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Agent;

use OCA\Hermiq\Service\Agent\AgentRecords;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Agent\AgentRecords::class)]
final class AgentRecordsTest extends TestCase {

	private function agentEntity(string $uuid): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid($uuid);

		return $agent;
	}

	public function testAnEmptyAgentIdFindsNothingWithoutAskingOpenRegister(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::never())->method('find');

		self::assertNull((new AgentRecords($objects, $this->createStub(LoggerInterface::class)))->agent(''));
	}

	public function testAnAgentIsFoundInTheAgentSchemaOfTheHermiqRegister(): void {
		$agent = $this->agentEntity('agent-1');
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('find')
			->with(
				self::identicalTo('agent-1'),
				self::callback(static fn (ObjectFindOptions $options): bool => $options->register === 'hermiq' && $options->schema === 'agent'),
				false,
				false
			)
			->willReturn($agent);

		self::assertSame($agent, (new AgentRecords($objects, $this->createStub(LoggerInterface::class)))->agent('agent-1'));
	}

	public function testAnAgentThatCannotBeReadIsNull(): void {
		$objects = $this->createStub(ObjectService::class);
		$objects->method('find')->willThrowException(new RuntimeException('gone'));

		self::assertNull((new AgentRecords($objects, $this->createStub(LoggerInterface::class)))->agent('agent-1'));
	}

	public function testNewDataIsStoredOnTheExistingAgent(): void {
		$loaded = $this->agentEntity('agent-1');
		$saved = $this->agentEntity('agent-1');
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('saveObject')
			->with(
				['enabled' => false],
				self::callback(static fn (ObjectSaveOptions $options): bool => $options->uuid === 'agent-1'
					&& $options->target->register === 'hermiq'
					&& $options->target->schema === 'agent'),
				false,
				false
			)
			->willReturn($saved);

		self::assertSame($saved, (new AgentRecords($objects, $this->createStub(LoggerInterface::class)))->store($loaded, ['enabled' => false]));
	}

	public function testTheScheduleCountIsTheTotalOfTheAgentsSchedules(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects(self::once())->method('setRegister')->with('hermiq')->willReturnSelf();
		$objects->expects(self::once())->method('setSchema')->with('schedule')->willReturnSelf();
		$objects->expects(self::once())->method('searchObjectsPaginated')
			->with(['agentId' => 'agent-1', '_limit' => 1], false, false)
			->willReturn(['total' => 3, 'results' => []]);

		self::assertSame(3, (new AgentRecords($objects, $this->createStub(LoggerInterface::class)))->scheduleCount('agent-1'));
	}

	public function testAFailedScheduleCountIsLoggedAndReadsAsZero(): void {
		$objects = $this->createStub(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('searchObjectsPaginated')->willThrowException(new RuntimeException('search down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(self::stringContains('search down'));

		self::assertSame(0, (new AgentRecords($objects, $logger))->scheduleCount('agent-1'));
	}
}
