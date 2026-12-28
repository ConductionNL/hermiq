<?php

/**
 * StageDispatchService's forge-token resolution and its container guard.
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
 * @spec openspec/changes/exapp-stage-workload/specs/exapp-stage-workload/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\Llm\BrokerHttpClient;
use OCA\Hermiq\Service\Llm\RunTokenService;
use OCA\Hermiq\Service\StageDispatchService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * A token the broker will not inject is a routing signal, never a fatal error.
 */
#[CoversClass(\OCA\Hermiq\Service\StageDispatchService::class)]
final class StageDispatchServiceCoverageTest extends TestCase {

	/**
	 * Call a protected method of the service.
	 *
	 * @param StageDispatchService $service The service.
	 * @param string               $method  The method.
	 * @param array<string, mixed> $args    Named arguments.
	 *
	 * @return mixed
	 */
	private function call(StageDispatchService $service, string $method, array $args): mixed {
		return (new ReflectionMethod($service, $method))->invoke($service, ...$args);
	}//end call()

	/**
	 * A service whose broker answers resolveInjectable() as given.
	 *
	 * @param mixed           $answer A token, null, or a Throwable to throw.
	 * @param LoggerInterface $logger The logger.
	 *
	 * @return StageDispatchService
	 */
	private function service(mixed $answer, LoggerInterface $logger): StageDispatchService {
		$broker = $this->createMock(originalClassName: CredentialBrokerService::class);
		$method = $broker->method('resolveInjectable')->with('cred-1', BrokerHttpClient::APP_ID, 'alice');
		if ($answer instanceof \Throwable) {
			$method->willThrowException($answer);
		} else {
			$method->willReturn($answer);
		}

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(BrokerHttpClient::BROKER_CLASS)->willReturn($broker);

		return new StageDispatchService(
			logger: $logger,
			runTokenService: $this->createMock(originalClassName: RunTokenService::class),
			container: $container
		);
	}//end service()

	/**
	 * An injectable credential's token is returned as is.
	 *
	 * @return void
	 */
	public function testAnInjectableTokenIsReturned(): void {
		$service = $this->service(answer: 'ghp_x', logger: $this->createMock(originalClassName: LoggerInterface::class));
		$this->assertSame('ghp_x', $this->call(service: $service, method: 'resolveForgeToken', args: ['credentialId' => 'cred-1', 'uid' => 'alice']));
	}//end testAnInjectableTokenIsReturned()

	/**
	 * A broker refusal is logged with its reason and reads as no token.
	 *
	 * @return void
	 */
	public function testABrokerRefusalReadsAsNoToken(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('would not inject'),
			$this->callback(static fn (array $c): bool => $c['reason'] === 'Request not permitted' && $c['credentialId'] === 'cred-1')
		);
		$service = $this->service(answer: new RuntimeException('Request not permitted'), logger: $logger);
		$this->assertNull($this->call(service: $service, method: 'resolveForgeToken', args: ['credentialId' => 'cred-1', 'uid' => 'alice']));
	}//end testABrokerRefusalReadsAsNoToken()

	/**
	 * A credential that is not injectable (null or '') reads as no token, logged at debug.
	 *
	 * @return void
	 */
	public function testANonInjectableCredentialReadsAsNoToken(): void {
		foreach ([null, ''] as $answer) {
			$logger = $this->createMock(originalClassName: LoggerInterface::class);
			$logger->expects($this->once())->method('debug');
			$logger->expects($this->never())->method('warning');
			$service = $this->service(answer: $answer, logger: $logger);
			$this->assertNull($this->call(service: $service, method: 'resolveForgeToken', args: ['credentialId' => 'cred-1', 'uid' => 'alice']));
		}
	}//end testANonInjectableCredentialReadsAsNoToken()

	/**
	 * Without a container the archive fetch fails soft: the container guard's error is logged, null returned.
	 *
	 * @return void
	 */
	public function testNoContainerFailsTheArchiveFetchSoftly(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not be fetched'),
			$this->callback(static fn (array $c): bool => str_contains($c['reason'], 'without a container'))
		);
		$service = new StageDispatchService(
			logger: $logger,
			runTokenService: $this->createMock(originalClassName: RunTokenService::class)
		);

		$this->assertNull(
			$this->call(
				service: $service,
				method: 'fetchToolArchive',
				args: ['credentialId' => 'c', 'uid' => 'alice', 'repo' => 'https://github.com/owner/name.git', 'ref' => 'main']
			)
		);
	}//end testNoContainerFailsTheArchiveFetchSoftly()
}//end class
