<?php

/**
 * Coverage tests for CodeSandboxClient: workspace runs, a malformed file list,
 * and the paths without a container or without a usable AppAPI.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CodeSandbox
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CodeSandbox;

use OCA\Hermiq\Service\CodeSandbox\CodeSandboxClient;
use OCA\Hermiq\Service\CodeSandbox\CodeSandboxSettings;
use OCA\Hermiq\Service\CodeSandbox\CodeSandboxUnavailableException;
use OCA\Hermiq\Service\CodeSandbox\HostedSandboxDispatch;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use stdClass;

#[CoversClass(\OCA\Hermiq\Service\CodeSandbox\CodeSandboxClient::class)]
#[UsesClass(\OCA\Hermiq\Service\CodeSandbox\CodeSandboxSettings::class)]
#[UsesClass(\OCA\Hermiq\Service\CodeSandbox\CodeSandboxUnavailableException::class)]
class CodeSandboxClientCoverageTest extends TestCase {

	/**
	 * Settings that read the given stored JSON.
	 *
	 * @param string $stored The stored choice.
	 *
	 * @return CodeSandboxSettings
	 */
	private function settings(string $stored=''): CodeSandboxSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn($stored);

		return new CodeSandboxSettings(appConfig: $config);
	}//end settings()

	/**
	 * A workspace run sends the workspace flag, and a malformed file list comes back empty.
	 *
	 * @return void
	 */
	public function testAWorkspaceRunFlagsThePayloadAndDropsMalformedFiles(): void {
		$response = new class {

			/**
			 * The status.
			 *
			 * @return int
			 */
			public function getStatusCode(): int {
				return 200;
			}//end getStatusCode()

			/**
			 * The body.
			 *
			 * @return string
			 */
			public function getBody(): string {
				return '{"exitCode":0,"stdout":"hi","files":"not-a-list"}';
			}//end getBody()
		};
		$appApi = new class ($response) {

			/**
			 * The recorded payloads.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $payloads = [];

			/**
			 * Constructor.
			 *
			 * @param object $response The answer.
			 */
			public function __construct(private readonly object $response) {
			}//end __construct()

			/**
			 * Record and answer.
			 *
			 * @param string      $appId   The ExApp.
			 * @param string      $route   The route.
			 * @param string|null $uid     The user.
			 * @param string      $method  The method.
			 * @param array       $payload The payload.
			 * @param array       $options The options.
			 *
			 * @return object
			 */
			public function exAppRequest(string $appId, string $route, ?string $uid, string $method, array $payload, array $options): object {
				$this->payloads[] = $payload;
				return $this->response;
			}//end exAppRequest()
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($appApi);
		$client = new CodeSandboxClient(settings: $this->settings(), logger: $this->createMock(LoggerInterface::class), container: $container);

		$result = $client->runOnWorkspace(language: 'python', code: 'print(1)', stdin: '', files: [], limits: [], uid: 'alice');

		$this->assertSame(0, $result['exitCode']);
		$this->assertSame('hi', $result['stdout']);
		$this->assertSame([], $result['files']);
		$this->assertCount(1, $appApi->payloads);
		$this->assertTrue($appApi->payloads[0]['workspace']);
	}//end testAWorkspaceRunFlagsThePayloadAndDropsMalformedFiles()

	/**
	 * A hosted run without a container refuses before anything is sent.
	 *
	 * @return void
	 */
	public function testAHostedRunWithoutAContainerRefuses(): void {
		$client = new CodeSandboxClient(
			settings: $this->settings(stored: '{"backend":"hosted","hostedSource":"src-1"}'),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertFalse($client->isAvailable());
		$this->expectException(CodeSandboxUnavailableException::class);
		$this->expectExceptionMessage(HostedSandboxDispatch::SOURCE_MISSING);
		$client->run(language: 'python', code: 'print(1)');
	}//end testAHostedRunWithoutAContainerRefuses()

	/**
	 * Without a container, or with a container whose AppAPI cannot make requests, the sandbox is not there.
	 *
	 * @return void
	 */
	public function testWithoutAUsableAppApiTheSandboxIsNotAvailable(): void {
		$bare = new CodeSandboxClient(settings: $this->settings(), logger: $this->createMock(LoggerInterface::class));
		$this->assertFalse($bare->isAvailable());

		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with(CodeSandboxClient::APP_API_PUBLIC_FUNCTIONS)->willReturn(new stdClass());
		$wrong = new CodeSandboxClient(settings: $this->settings(), logger: $this->createMock(LoggerInterface::class), container: $container);
		$this->assertFalse($wrong->isAvailable());

		$this->expectException(CodeSandboxUnavailableException::class);
		$this->expectExceptionMessage(CodeSandboxUnavailableException::NOT_INSTALLED);
		$bare->run(language: 'python', code: 'print(1)');
	}//end testWithoutAUsableAppApiTheSandboxIsNotAvailable()
}//end class
