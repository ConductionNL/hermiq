<?php

/**
 * Hermiq CliPoolInvalidator: the agent tag is a one-way digest, and without
 * AppAPI, the runner ExApp or an agent the runner is never asked.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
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
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\CliPoolInvalidator;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for CliPoolInvalidator.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */
final class CliPoolInvalidatorTest extends TestCase {

	/**
	 * The tag is a sha256 of the agent, never the agent id itself; no agent, no tag.
	 *
	 * @return void
	 */
	public function testTheAgentTagCarriesNoIdentifier(): void {
		$this->assertSame(hash('sha256', 'agent|agent-1'), CliPoolInvalidator::agentTag(agentId: 'agent-1'));
		$this->assertStringNotContainsString('agent-1', CliPoolInvalidator::agentTag(agentId: 'agent-1'));
		$this->assertSame('', CliPoolInvalidator::agentTag(agentId: ''));
	}//end testTheAgentTagCarriesNoIdentifier()

	/**
	 * Without AppAPI, without an agent, or without the runner ExApp, nothing is asked.
	 *
	 * @return void
	 */
	public function testWithoutTheRunnerNothingIsAsked(): void {
		$disabled = $this->createMock(IAppManager::class);
		$disabled->method('isEnabledForAnyone')->willReturn(false);
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$this->assertFalse((new CliPoolInvalidator($disabled, $container, $this->createMock(LoggerInterface::class)))->invalidateAgent(agentId: 'agent-1'));

		$enabled = $this->createMock(IAppManager::class);
		$enabled->method('isEnabledForAnyone')->willReturn(true);
		$this->assertFalse((new CliPoolInvalidator($enabled, $container, $this->createMock(LoggerInterface::class)))->invalidateAgent(agentId: ''));
	}//end testWithoutTheRunnerNothingIsAsked()
}//end class
