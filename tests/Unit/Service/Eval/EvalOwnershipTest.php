<?php

/**
 * Unit tests for EvalOwnership's not-found answers (reuse-scheduled-bias-evals).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Eval
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Eval;

use OCA\Hermiq\Kernel\Contracts\SeedCustodyServiceInterface;
use OCA\Hermiq\Service\Eval\EvalOwnership;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Eval\EvalOwnership::class)]
final class EvalOwnershipTest extends TestCase {

	public function testAnEmptyIdIsNotReadAndAMissingObjectIsNull(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('find')->with('ev-1')->willReturn(null);
		$ownership = new EvalOwnership($objects, $this->createMock(AgentMapper::class), $this->createMock(SeedCustodyServiceInterface::class));

		$this->assertNull($ownership->readable(schema: 'evalRun', id: ''));
		$this->assertNull($ownership->readable(schema: 'evalRun', id: 'ev-1'));
	}

	public function testAnAgentThatDoesNotLoadIsNotOwned(): void {
		$agents = $this->createMock(AgentMapper::class);
		$agents->expects($this->once())->method('findByUuid')->with('agent-1')->willThrowException(new DoesNotExistException('gone'));
		$custody = $this->createMock(SeedCustodyServiceInterface::class);
		$custody->expects($this->never())->method('actsAsOwner');
		$ownership = new EvalOwnership($this->createMock(ObjectService::class), $agents, $custody);

		$this->assertNull($ownership->ownedAgent(agentId: 'agent-1', uid: 'alice'));
	}
}
