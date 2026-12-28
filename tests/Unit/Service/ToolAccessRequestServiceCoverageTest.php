<?php

/**
 * ToolAccessRequestService: every lookup fails closed or soft, never with an exception.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://hermiq.conduction.nl
 *
 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-an-agent-must-be-able-to-request-access-and-must-not-be-able-to-grant-it
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ToolAccessRequestService;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Degraded paths of discovery, requests, approvals and notifications.
 */
#[CoversClass(\OCA\Hermiq\Service\ToolAccessRequestService::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolAccess\AccessMatchQuery::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolAccessApprovals::class)]
final class ToolAccessRequestServiceCoverageTest extends TestCase {

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The service over a container answering from the given map; a Throwable value is thrown.
	 *
	 * @param array<string, mixed>      $services      Services by id.
	 * @param INotificationManager|null $notifications The notification manager.
	 *
	 * @return ToolAccessRequestService
	 */
	private function service(array $services, ?INotificationManager $notifications = null): ToolAccessRequestService {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($services): mixed {
				$value = ($services[$id] ?? new RuntimeException('not wired: ' . $id));
				if ($value instanceof \Throwable) {
					throw $value;
				}

				return $value;
			}
		);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);

		return new ToolAccessRequestService(
			$container,
			new ToolGrantResolver(),
			($notifications ?? $this->createMock(originalClassName: INotificationManager::class)),
			$this->logger
		);
	}//end service()

	/**
	 * A tool registry facade over a catalogue.
	 *
	 * @param array<int, array<string, mixed>> $catalog The catalogue.
	 *
	 * @return object
	 */
	private function facade(array $catalog): object {
		return new class($catalog) {
			/**
			 * Constructor.
			 *
			 * @param array<int, array<string, mixed>> $catalog The catalogue.
			 */
			public function __construct(private readonly array $catalog) {
			}

			/**
			 * The tools.
			 *
			 * @param array<int, string> $toolWhitelist Ignored.
			 *
			 * @return array<int, array<string, mixed>>
			 */
			public function listTools(array $toolWhitelist = []): array {
				return $this->catalog;
			}
		};
	}//end facade()

	/**
	 * An object service whose find/findAll/saveObject answer as given (a Throwable is thrown).
	 *
	 * @param mixed $find    What find() answers.
	 * @param mixed $findAll What findAll() answers.
	 * @param mixed $save    What saveObject() answers.
	 *
	 * @return object
	 */
	private function objects(mixed $find, mixed $findAll = [], mixed $save = []): object {
		return new class($find, $findAll, $save) {
			/**
			 * Constructor.
			 *
			 * @param mixed $find    find() answer.
			 * @param mixed $findAll findAll() answer.
			 * @param mixed $save    saveObject() answer.
			 */
			public function __construct(private readonly mixed $find, private readonly mixed $findAll, private readonly mixed $save) {
			}

			/**
			 * Answer or throw.
			 *
			 * @param mixed $value The answer.
			 *
			 * @return mixed
			 */
			private function answer(mixed $value): mixed {
				if ($value instanceof \Throwable) {
					throw $value;
				}

				return $value;
			}

			/**
			 * Find one.
			 *
			 * @param mixed ...$args Ignored.
			 *
			 * @return mixed
			 */
			public function find(...$args): mixed {
				return $this->answer(value: $this->find);
			}

			/**
			 * Find all.
			 *
			 * @param mixed ...$args Ignored.
			 *
			 * @return mixed
			 */
			public function findAll(...$args): mixed {
				return $this->answer(value: $this->findAll);
			}

			/**
			 * Save.
			 *
			 * @param mixed ...$args Ignored.
			 *
			 * @return mixed
			 */
			public function saveObject(...$args): mixed {
				return $this->answer(value: $this->save);
			}
		};
	}//end objects()

	/**
	 * Malformed and duplicate ids are skipped, an app-less id is visible, and a foreign
	 * app is hidden when the user cannot be resolved.
	 *
	 * @return void
	 */
	public function testDiscoverySkipsBadIdsAndFailsClosedOnUnknownUsers(): void {
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturn(null);
		$service = $this->service(services: [
			'OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade' => $this->facade(catalog: [
				['mcpId' => 'plain'],
				['mcpId' => 'plain'],
				['mcpId' => ''],
				['mcpId' => 42],
				['mcpId' => 'files.read'],
			]),
			'OCA\OpenRegister\Service\ObjectService' => $this->objects(find: ['tools' => 'everything']),
			IAppManager::class => $this->createMock(originalClassName: IAppManager::class),
			IUserManager::class => $users,
		]);

		$result = $service->listAvailable(uid: 'ghost', agentId: 'agent-1');

		$this->assertSame(['plain'], array_column($result['tools'], 'id'));
		$this->assertSame('', $result['tools'][0]['app']);
		$this->assertFalse($result['tools'][0]['held']);
		$this->assertSame(2, $result['totalInCatalog']);
	}//end testDiscoverySkipsBadIdsAndFailsClosedOnUnknownUsers()

	/**
	 * A failing app manager hides foreign tools; a missing or failing agent holds nothing.
	 *
	 * @return void
	 */
	public function testDiscoveryFailsClosedWhenAppsOrTheAgentCannotBeRead(): void {
		$facade = $this->facade(catalog: [['mcpId' => 'files.read'], ['mcpId' => 'hermiq.x']]);
		foreach ([null, new RuntimeException('register down')] as $find) {
			$service = $this->service(services: [
				'OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade' => $facade,
				'OCA\OpenRegister\Service\ObjectService' => $this->objects(find: $find),
			]);
			$result = $service->listAvailable(uid: 'alice', agentId: 'agent-1');
			$this->assertSame(['hermiq.x'], array_column($result['tools'], 'id'));
			$this->assertFalse($result['tools'][0]['held']);
		}

		$service = $this->service(services: ['OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade' => $facade]);
		$this->assertSame(['hermiq.x'], array_column($service->listAvailable(uid: 'alice', agentId: null)['tools'], 'id'));
	}//end testDiscoveryFailsClosedWhenAppsOrTheAgentCannotBeRead()

	/**
	 * A failed lookup and a failed save still answer "pending"; a failed notification is logged.
	 *
	 * @return void
	 */
	public function testARequestSurvivesFailingStorageAndNotification(): void {
		$notifications = $this->createMock(originalClassName: INotificationManager::class);
		$notifications->method('createNotification')->willThrowException(new RuntimeException('bus down'));
		$service = $this->service(
			services: [
				'OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade' => $this->facade(catalog: [['mcpId' => 'hermiq.x']]),
				'OCA\OpenRegister\Service\ObjectService' => $this->objects(
					find: ['owner' => 'bob'],
					findAll: new RuntimeException('lookup down'),
					save: new RuntimeException('save down')
				),
			],
			notifications: $notifications
		);
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $m) use (&$warnings): void {
			$warnings[] = $m;
		});
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('could not save request: save down'));

		$result = $service->request(uid: 'alice', agentId: 'agent-1', toolId: 'hermiq.x', reason: 'need it');

		$this->assertSame('pending', $result['status']);
		$this->assertNull($result['requestId']);
		$this->assertCount(2, $warnings);
		$this->assertStringContainsString('request lookup failed: lookup down', $warnings[0]);
		$this->assertStringContainsString('notification failed: bus down', $warnings[1]);
	}//end testARequestSurvivesFailingStorageAndNotification()

	/**
	 * Without an app manager, OpenRegister reads as absent and nothing is pending.
	 *
	 * @return void
	 */
	public function testPendingApprovalsAreEmptyWhenAvailabilityCannotBeEstablished(): void {
		$this->assertSame([], $this->service(services: [])->pendingApprovals(agentId: 'agent-1'));
	}//end testPendingApprovalsAreEmptyWhenAvailabilityCannotBeEstablished()
}//end class
