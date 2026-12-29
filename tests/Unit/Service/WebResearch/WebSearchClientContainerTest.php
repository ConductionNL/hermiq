<?php

/**
 * WebSearchClient's container seam refuses when the client was built without a container.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\WebResearch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\WebResearch;

use OCA\Hermiq\Service\WebResearch\WebResearchEgressGuard;
use OCA\Hermiq\Service\WebResearch\WebResearchSettingsHandler;
use OCA\Hermiq\Service\WebResearch\WebSearchClient;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;

/**
 * The brokered path's container.
 */
#[CoversClass(\OCA\Hermiq\Service\WebResearch\WebSearchClient::class)]
final class WebSearchClientContainerTest extends TestCase {

	/**
	 * The client over doubles.
	 *
	 * @param ContainerInterface|null $container The container.
	 *
	 * @return WebSearchClient
	 */
	private function client(?ContainerInterface $container): WebSearchClient {
		return new WebSearchClient(
			$this->createMock(IClientService::class),
			$this->createMock(WebResearchSettingsHandler::class),
			$this->createMock(WebResearchEgressGuard::class),
			new NullLogger(),
			$container
		);
	}//end client()

	/**
	 * Without a container the broker cannot be resolved, and that is said plainly.
	 *
	 * @return void
	 */
	public function testNoContainerRefuses(): void {
		$client = $this->client(container: null);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('constructed without a container');
		(new ReflectionMethod($client, 'serviceContainer'))->invoke($client);
	}//end testNoContainerRefuses()

	/**
	 * An injected container is handed back as is.
	 *
	 * @return void
	 */
	public function testTheInjectedContainerIsReturned(): void {
		$container = $this->createMock(ContainerInterface::class);
		$client = $this->client(container: $container);

		$this->assertSame($container, (new ReflectionMethod($client, 'serviceContainer'))->invoke($client));
	}//end testTheInjectedContainerIsReturned()
}//end class
