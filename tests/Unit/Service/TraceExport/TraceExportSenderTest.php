<?php

/**
 * TraceExportSender: a missing or unresolvable credential is final, an unreachable collector is retried.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\TraceExport
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\TraceExport;

use OCA\Hermiq\Kernel\Contracts\WebResearchEgressGuardInterface;
use OCA\Hermiq\Service\TraceExport\TraceExportSender;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Delivery outcomes of one trace batch.
 */
#[CoversClass(\OCA\Hermiq\Service\TraceExport\TraceExportSender::class)]
final class TraceExportSenderTest extends TestCase {

	/**
	 * A sender whose broker answers as given and whose client post throws.
	 *
	 * @param mixed $secret A secret, or a Throwable the broker throws.
	 * @param array $brokerArgs Captured broker arguments (by reference).
	 *
	 * @return TraceExportSender
	 */
	private function sender(mixed $secret, array &$brokerArgs = []): TraceExportSender {
		$guard = $this->createMock(originalClassName: WebResearchEgressGuardInterface::class);
		$guard->method('assertSafe')->willReturn(['allowed' => true]);

		$broker = $this->createMock(originalClassName: CredentialBrokerService::class);
		$broker->method('resolveInjectable')->willReturnCallback(
			static function (...$args) use ($secret, &$brokerArgs): ?string {
				$brokerArgs = $args;
				if ($secret instanceof \Throwable) {
					throw $secret;
				}

				return $secret;
			}
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(TraceExportSender::BROKER_CLASS)->willReturn($broker);

		$client = $this->createMock(originalClassName: IClient::class);
		$client->method('post')->willThrowException(new RuntimeException('connection refused'));
		$clients = $this->createMock(originalClassName: IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return new TraceExportSender(clientService: $clients, egressGuard: $guard, container: $container);
	}//end sender()

	/**
	 * Without a credential id nothing is sent and the batch is not retried.
	 *
	 * @return void
	 */
	public function testNoCredentialIsFinal(): void {
		$result = $this->sender(secret: 'x')->send(payload: [], settings: ['endpoint' => 'https://c.example/v1/traces']);

		$this->assertFalse($result['ok']);
		$this->assertFalse($result['retry']);
		$this->assertStringContainsString('could not be resolved', $result['message']);
	}//end testNoCredentialIsFinal()

	/**
	 * A broker that refuses is final, and the organisation is passed as the acting organisation.
	 *
	 * @return void
	 */
	public function testABrokerRefusalIsFinal(): void {
		$args = [];
		$result = $this->sender(secret: new RuntimeException('denied'), brokerArgs: $args)->send(
			payload: [],
			settings: ['endpoint' => 'https://c.example', 'credentialId' => 'cred-1', 'organisation' => 'org-1']
		);

		$this->assertFalse($result['retry']);
		$this->assertSame(['cred-1', 'hermiq', null, 'org-1'], $args);
	}//end testABrokerRefusalIsFinal()

	/**
	 * An unreachable collector is retried, with the reason.
	 *
	 * @return void
	 */
	public function testAnUnreachableCollectorIsRetried(): void {
		$args = [];
		$result = $this->sender(secret: 'sec', brokerArgs: $args)->send(
			payload: ['a' => 1],
			settings: ['endpoint' => 'https://c.example', 'credentialId' => 'cred-1']
		);

		$this->assertSame(['ok' => false, 'retry' => true, 'status' => 0, 'message' => 'The collector could not be reached: connection refused'], $result);
		$this->assertNull($args[3]);
	}//end testAnUnreachableCollectorIsRetried()
}//end class
