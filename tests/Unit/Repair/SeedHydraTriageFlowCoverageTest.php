<?php

/**
 * SeedHydraTriageFlow: the triage agent's uuid lookup, the step name and a failing outcome breadcrumb.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\SeedHydraTriageFlow;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Repair\SeedHydraTriageFlow::class)]
final class SeedHydraTriageFlowCoverageTest extends TestCase {

	/**
	 * A container whose ObjectService finds the given agents.
	 *
	 * @param array<int, mixed> $agents What findAll returns.
	 *
	 * @return ContainerInterface
	 */
	private function containerFinding(array $agents): ContainerInterface {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn($agents);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(ObjectService::class)->willReturn($objects);
		return $container;
	}//end containerFinding()

	/**
	 * An agent entity.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private static function agent(string $uuid): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid($uuid);
		return $agent;
	}//end agent()

	/**
	 * The triage agent id of the flow's first node.
	 *
	 * @param SeedHydraTriageFlow $step The step.
	 *
	 * @return string
	 */
	private static function agentIdOf(SeedHydraTriageFlow $step): string {
		return $step->flowObject()['nodes'][0]['config']['agentId'];
	}//end agentIdOf()

	/**
	 * The first found agent with a uuid is the triage agent; non-entities and blank uuids are skipped.
	 *
	 * @return void
	 */
	public function testTheFirstAgentWithAUuidIsUsed(): void {
		$step = new SeedHydraTriageFlow(
			container: $this->containerFinding(['junk', self::agent('  '), self::agent('agent-9'), self::agent('agent-10')]),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame('agent-9', self::agentIdOf($step));
	}//end testTheFirstAgentWithAUuidIsUsed()

	/**
	 * Without a matching agent the step carries no agent.
	 *
	 * @return void
	 */
	public function testNoAgentLeavesTheStepEmpty(): void {
		$step = new SeedHydraTriageFlow(
			container: $this->containerFinding(['junk', self::agent('')]),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame('', self::agentIdOf($step));
	}//end testNoAgentLeavesTheStepEmpty()

	/**
	 * The repair step names itself.
	 *
	 * @return void
	 */
	public function testTheStepNamesItself(): void {
		$step = new SeedHydraTriageFlow(container: $this->createMock(ContainerInterface::class), logger: $this->createMock(LoggerInterface::class));

		$this->assertSame('Seed the Hydra Triage agentflow (hydra-console-agent-leaves)', $step->getName());
	}//end testTheStepNamesItself()

	/**
	 * A breadcrumb that cannot be written is logged and never breaks the run.
	 *
	 * @return void
	 */
	public function testAnUnwritableOutcomeIsLogged(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueString')->willThrowException(new RuntimeException('config locked'));
		$logger = $this->createMock(LoggerInterface::class);
		$messages = [];
		$logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$messages): void {
				$messages[] = $message;
			}
		);

		(new SeedHydraTriageFlow(container: $container, logger: $logger, appConfig: $config))->run($this->createMock(IOutput::class));

		$this->assertSame(
			['[hermiq] Hydra Triage flow seed skipped: no openregister', '[hermiq] Could not record the flow-seed outcome: config locked'],
			$messages
		);
	}//end testAnUnwritableOutcomeIsLogged()
}//end class
