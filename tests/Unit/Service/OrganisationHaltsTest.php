<?php

/**
 * OrganisationHalts unit tests.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\OrganisationHalts;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Hermiq's kill switch engages, releases and reads OpenRegister's organisation halt.
 */
class OrganisationHaltsTest extends TestCase {

	private const SERVICE = 'OCA\OpenRegister\Service\Flow\Oversight\OrganisationHaltServiceInterface';

	/**
	 * A fake of OpenRegister's halt service, keeping its halts in memory.
	 *
	 * @return object The fake.
	 */
	private function haltService(): object {
		return new class {
			public array $halts = [];

			public function engage(object $request): array {
				$halt = ['id' => 'h' . (count($this->halts) + 1), 'organisation' => $request->organisation, 'app' => $request->app, 'nodeTypePrefix' => $request->app . '.', 'reason' => $request->reason];
				$this->halts[] = $halt;
				return $halt;
			}

			public function release(string $id): bool {
				$before = count($this->halts);
				$this->halts = array_values(array_filter($this->halts, static fn (array $halt): bool => $halt['id'] !== $id));
				return count($this->halts) < $before;
			}

			public function list(?string $organisation = null): array {
				return array_values(array_filter($this->halts, static fn (array $halt): bool => $organisation === null || $halt['organisation'] === $organisation));
			}
		};
	}

	/**
	 * A container holding the given services.
	 *
	 * @param array<string, object> $services Service id to instance.
	 *
	 * @return ContainerInterface The container.
	 */
	private function container(array $services): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
		$container->method('get')->willReturnCallback(static fn (string $id): object => ($services[$id] ?? throw new \RuntimeException('No service ' . $id)));
		return $container;
	}

	public function testEngageWritesOneHermiqHaltWithADefaultReason(): void {
		$service = $this->haltService();
		$halts = new OrganisationHalts($this->container([self::SERVICE => $service]), new NullLogger());

		$this->assertTrue($halts->engage('org-a', null));
		$this->assertTrue($halts->engage('org-a', 'again'));

		$this->assertCount(1, $service->halts);
		$this->assertSame('hermiq', $service->halts[0]['app']);
		$this->assertSame(OrganisationHalts::DEFAULT_REASON, $service->halts[0]['reason']);
		$this->assertSame(['org-a'], $halts->haltedOrganisations());
	}

	public function testReleaseLeavesAnotherAppsHaltAlone(): void {
		$service = $this->haltService();
		$service->halts[] = ['id' => 'x1', 'organisation' => 'org-a', 'app' => 'dossiq', 'nodeTypePrefix' => 'dossiq.', 'reason' => 'audit'];
		$halts = new OrganisationHalts($this->container([self::SERVICE => $service]), new NullLogger());
		$halts->engage('org-a', 'incident');

		$this->assertSame(1, $halts->release('org-a'));
		$this->assertSame(['x1'], array_column($service->halts, 'id'));
		$this->assertSame([], $halts->haltedOrganisations());
	}

	public function testAnOpenRegisterWithoutHaltsChangesNothing(): void {
		$halts = new OrganisationHalts($this->container([]), new NullLogger());

		$this->assertFalse($halts->engage('org-a', 'incident'));
		$this->assertSame(0, $halts->release('org-a'));
		$this->assertSame([], $halts->haltedOrganisations());
	}

	public function testAFailingEngageIsLoggedAndReportsFalse(): void {
		$service = new class {
			public function engage(object $request): array {
				throw new \RuntimeException('db down');
			}

			public function list(?string $organisation = null): array {
				return [];
			}
		};
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[hermiq] could not engage the OpenRegister halt for org-a: db down');
		$halts = new OrganisationHalts($this->container([self::SERVICE => $service]), $logger);

		$this->assertFalse($halts->engage('org-a', 'incident'));
	}

	public function testAFailingReleaseIsLoggedAndNotCounted(): void {
		$service = new class {
			public function release(string $id): bool {
				if ($id === 'h1') {
					throw new \RuntimeException('locked');
				}

				return true;
			}

			public function list(?string $organisation = null): array {
				return [['id' => 'h1', 'app' => 'hermiq'], ['id' => 'h2', 'app' => 'hermiq'], 'junk'];
			}
		};
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[hermiq] could not release OpenRegister halt h1: locked');
		$halts = new OrganisationHalts($this->container([self::SERVICE => $service]), $logger);

		$this->assertSame(1, $halts->release('org-a'));
	}

	public function testUnreadableHaltsAreLoggedAndReadAsNone(): void {
		$service = new class {
			public function list(?string $organisation = null): array {
				throw new \RuntimeException('no table');
			}
		};
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('[hermiq] could not read OpenRegister halts: no table');
		$halts = new OrganisationHalts($this->container([self::SERVICE => $service]), $logger);

		$this->assertSame(0, $halts->release('org-a'));
	}
}
