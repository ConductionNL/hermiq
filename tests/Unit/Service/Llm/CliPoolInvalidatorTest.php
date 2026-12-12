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
		$this->assertSame(expected: hash('sha256', 'agent|agent-1'), actual: CliPoolInvalidator::agentTag(agentId: 'agent-1'));
		$this->assertStringNotContainsString(needle: 'agent-1', haystack: CliPoolInvalidator::agentTag(agentId: 'agent-1'));
		$this->assertSame(expected: '', actual: CliPoolInvalidator::agentTag(agentId: ''));
	}//end testTheAgentTagCarriesNoIdentifier()

	/**
	 * Without AppAPI, without an agent, or without the runner ExApp, nothing is asked.
	 *
	 * @return void
	 */
	public function testWithoutTheRunnerNothingIsAsked(): void {
		$disabled = $this->createMock(originalClassName: IAppManager::class);
		$disabled->method('isEnabledForAnyone')->willReturn(false);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$withoutAppApi = new CliPoolInvalidator(appManager: $disabled, container: $container, logger: $logger);
		$this->assertFalse(condition: $withoutAppApi->invalidateAgent(agentId: 'agent-1'));

		$enabled = $this->createMock(originalClassName: IAppManager::class);
		$enabled->method('isEnabledForAnyone')->willReturn(true);
		$withAppApi = new CliPoolInvalidator(appManager: $enabled, container: $container, logger: $logger);
		$this->assertFalse(condition: $withAppApi->invalidateAgent(agentId: ''));
	}//end testWithoutTheRunnerNothingIsAsked()

	/**
	 * An invalidator with AppAPI enabled whose public functions are the given object.
	 *
	 * @param object          $appApi The AppAPI public functions.
	 * @param LoggerInterface $logger The logger.
	 *
	 * @return CliPoolInvalidator
	 */
	private function withAppApi(object $appApi, LoggerInterface $logger): CliPoolInvalidator {
		if (class_exists('OCA\\AppAPI\\PublicFunctions') === false) {
			class_alias(\stdClass::class, 'OCA\\AppAPI\\PublicFunctions');
		}

		$enabled = $this->createMock(originalClassName: IAppManager::class);
		$enabled->method('isEnabledForAnyone')->willReturn(true);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with('OCA\\AppAPI\\PublicFunctions')->willReturn($appApi);
		return new CliPoolInvalidator(appManager: $enabled, container: $container, logger: $logger);
	}//end withAppApi()

	/**
	 * Without the runner ExApp nothing is posted.
	 *
	 * @return void
	 */
	public function testWithoutTheRunnerExAppNothingIsPosted(): void {
		$appApi = new class {
			public int $requests = 0;

			public function getExApp(string $appId): ?array {
				return null;
			}

			public function exAppRequest(string $appId, string $route, ?string $userId, string $method, array $params, array $options): mixed {
				$this->requests++;
				return null;
			}
		};
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->assertFalse(condition: $this->withAppApi(appApi: $appApi, logger: $logger)->invalidateAgent(agentId: 'agent-1'));
		$this->assertSame(expected: 0, actual: $appApi->requests);
	}//end testWithoutTheRunnerExAppNothingIsPosted()

	/**
	 * A runner AppAPI cannot reach is logged with its error and reads as not asked.
	 *
	 * @return void
	 */
	public function testAnUnreachableRunnerIsLoggedAndNotAsked(): void {
		$appApi = new class {
			public array $params = [];

			public function getExApp(string $appId): ?array {
				return ['appid' => $appId, 'enabled' => true];
			}

			public function exAppRequest(string $appId, string $route, ?string $userId, string $method, array $params, array $options): mixed {
				$this->params = $params;
				return ['error' => 'connection refused'];
			}
		};
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not be asked'),
			['reason' => 'connection refused']
		);

		$this->assertFalse(condition: $this->withAppApi(appApi: $appApi, logger: $logger)->invalidateAgent(agentId: 'agent-1'));
		$this->assertSame(expected: ['poolAgent' => CliPoolInvalidator::agentTag(agentId: 'agent-1')], actual: $appApi->params);
	}//end testAnUnreachableRunnerIsLoggedAndNotAsked()
}//end class
