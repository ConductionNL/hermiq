<?php

/**
 * Hermiq AgentRunRequestedJob unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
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
 * @spec openspec/specs/remote-agents/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\AgentRunRequestedJob;
use OCA\Hermiq\Kernel\Contracts\FlowAgentRunServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests for AgentRunRequestedJob.
 */
class AgentRunRequestedJobTest extends TestCase {

	/**
	 * An array argument is handed to the run service unchanged.
	 *
	 * @return void
	 */
	public function testArrayArgumentIsForwarded(): void {
		$service = $this->createMock(FlowAgentRunServiceInterface::class);
		$service->expects($this->once())
			->method('run')
			->with(['agentId' => 'a-1', 'input' => 'hello']);

		$job = new AgentRunRequestedJob($this->createStub(ITimeFactory::class), $service);
		$this->invokeRun($job, ['agentId' => 'a-1', 'input' => 'hello']);
	}

	/**
	 * A non-array argument is replaced by an empty payload.
	 *
	 * @return void
	 */
	public function testNonArrayArgumentBecomesEmptyPayload(): void {
		$service = $this->createMock(FlowAgentRunServiceInterface::class);
		$service->expects($this->once())
			->method('run')
			->with([]);

		$job = new AgentRunRequestedJob($this->createStub(ITimeFactory::class), $service);
		$this->invokeRun($job, 'not-an-array');
	}

	/**
	 * Call the protected run() the way the job list does, without a Nextcloud server.
	 *
	 * @param AgentRunRequestedJob $job      The job under test.
	 * @param mixed                $argument The job argument.
	 *
	 * @return void
	 */
	private function invokeRun(AgentRunRequestedJob $job, mixed $argument): void {
		$run = new ReflectionMethod($job, 'run');
		$run->invoke($job, $argument);
	}
}
