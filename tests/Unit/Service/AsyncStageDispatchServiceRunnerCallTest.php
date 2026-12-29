<?php

/**
 * AsyncStageDispatchService: the one call to the runner ExApp through AppAPI.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AsyncStageDispatchService;
use OCA\Hermiq\Service\Llm\RunTokenService;
use OCA\Hermiq\Tests\Unit\Support\InMemoryRunTokenStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\AsyncStageDispatchService::class)]
#[UsesClass(\OCA\Hermiq\Service\StageDispatchService::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\RunTokenService::class)]
final class AsyncStageDispatchServiceRunnerCallTest extends TestCase {

	/**
	 * collect() asks the runner ExApp through AppAPI with the job route, the user and the slack timeout;
	 * an unreachable ExApp (an array answer) is refused.
	 *
	 * @return void
	 */
	public function testCollectCallsTheRunnerThroughAppApi(): void {
		$appApi = new class {
			/**
			 * The arguments of the last call.
			 *
			 * @var array<int, mixed>
			 */
			public array $calls = [];

			/**
			 * Record the call and answer like an unreachable ExApp.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return array<string, string>
			 */
			public function exAppRequest(mixed ...$args): array {
				$this->calls[] = $args;
				return ['error' => 'ExApp not found'];
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\\AppAPI\\PublicFunctions')->willReturn($appApi);

		$service = new AsyncStageDispatchService(
			$this->createMock(LoggerInterface::class),
			new RunTokenService(new InMemoryRunTokenStore(), $this->createMock(ISecureRandom::class), $this->createMock(ITimeFactory::class)),
			$container
		);

		try {
			$service->collect(jobId: 'job 1', uid: 'alice');
			$this->fail('expected the unreachable ExApp to be refused');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('could not reach the "hermiq-llm-runner" ExApp', $e->getMessage());
		}

		$this->assertSame([['hermiq-llm-runner', '/stage?jobId=job%201', 'alice', 'GET', [], ['timeout' => 60]]], $appApi->calls);
	}//end testCollectCallsTheRunnerThroughAppApi()
}//end class
