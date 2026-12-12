<?php

/**
 * GitHubBrokerClient: a broker answer decoded, a failure or non-2xx answer read as null.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BrokerCredential;
use OCA\Hermiq\Service\GitHubBrokerClient;
use OCA\Hermiq\Service\GitHubCall;
use OCA\Hermiq\Service\GitHubPublishRun;
use OCA\Hermiq\Service\GitHubRepoTarget;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The GitHub broker client.
 *
 * @covers \OCA\Hermiq\Service\GitHubBrokerClient
 * @uses   \OCA\Hermiq\Service\BrokerCredential
 * @uses   \OCA\Hermiq\Service\GitHubCall
 * @uses   \OCA\Hermiq\Service\GitHubPublishRun
 * @uses   \OCA\Hermiq\Service\GitHubRepoTarget
 */
final class GitHubBrokerClientTest extends TestCase {

	/**
	 * A client whose broker answers with the given response.
	 *
	 * @param array<string, mixed> $response The broker's answer.
	 * @param LoggerInterface|null $logger   The logger.
	 *
	 * @return GitHubBrokerClient
	 */
	private function client(array $response, ?LoggerInterface $logger = null): GitHubBrokerClient {
		$broker = new class($response) {
			/**
			 * @param array<string, mixed> $response The answer.
			 */
			public function __construct(private array $response) {
			}

			/**
			 * @return array<string, mixed>
			 */
			public function request(string $credentialId, string $appId, string $method, string $path, array $headers, ?string $body, ?string $actingUserId): array {
				return $this->response + ['seen' => [$credentialId, $appId, $method, $path, $actingUserId]];
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(GitHubBrokerClient::BROKER_CLASS)->willReturn($broker);

		return new GitHubBrokerClient(logger: ($logger ?? $this->createMock(LoggerInterface::class)), container: $container);
	}//end client()

	/**
	 * The publish run.
	 *
	 * @return GitHubPublishRun
	 */
	private static function publishRun(): GitHubPublishRun {
		return new GitHubPublishRun(target: new GitHubRepoTarget(owner: 'conduction', repo: 'catalog'), credential: new BrokerCredential(credentialId: 'cred-1', actingUserId: 'anne'));
	}//end publishRun()

	/**
	 * A JSON object body decodes; a body that is not a JSON object decodes to nothing.
	 *
	 * @return void
	 */
	public function testASuccessfulAnswerIsDecoded(): void {
		$call = new GitHubCall(method: 'GET', path: '/repos/conduction/catalog');
		$this->assertSame(['name' => 'catalog'], $this->client(['status' => 200, 'body' => '{"name":"catalog"}'])->call(run: self::publishRun(), call: $call));
		$this->assertSame([], $this->client(['status' => 204, 'body' => 'not json'])->call(run: self::publishRun(), call: $call));
	}//end testASuccessfulAnswerIsDecoded()

	/**
	 * A non-2xx answer is null and warns with the method, path and status.
	 *
	 * @return void
	 */
	public function testAFailedStatusIsNull(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('GET /repos/conduction/catalog returned HTTP 404'));

		$this->assertNull($this->client(['status' => 404, 'body' => '{}'], $logger)->call(run: self::publishRun(), call: new GitHubCall(method: 'GET', path: '/repos/conduction/catalog')));
	}//end testAFailedStatusIsNull()
}//end class
