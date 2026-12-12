<?php

/**
 * Hermiq AgentPoolInvalidationListener: a grant change or an agent delete reaps
 * that agent's pooled CLI processes at once; an unchanged save, another object
 * or a failing runner does nothing visible.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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

namespace OCA\AppAPI {

	if (class_exists(PublicFunctions::class) === false) {
		/**
		 * Stand-in so the invalidator sees AppAPI's public interface.
		 */
		class PublicFunctions {
		}
	}
}

namespace OCA\Hermiq\Tests\Unit\Listener {
	use OCA\Hermiq\Listener\AgentPoolInvalidationListener;
	use OCA\Hermiq\Service\Agent\AgentObjectMatcher;
	use OCA\Hermiq\Service\Llm\CliPoolInvalidator;
	use OCA\OpenRegister\Db\ObjectEntity;
	use OCA\OpenRegister\Event\ObjectCreatedEvent;
	use OCA\OpenRegister\Event\ObjectDeletedEvent;
	use OCA\OpenRegister\Event\ObjectUpdatedEvent;
	use OCP\App\IAppManager;
	use PHPUnit\Framework\TestCase;
	use Psr\Container\ContainerInterface;
	use Psr\Log\LoggerInterface;
	use RuntimeException;

	/**
	 * Tests for AgentPoolInvalidationListener.
	 *
	 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
	 */
	final class AgentPoolInvalidationListenerTest extends TestCase {

		/**
		 * The runner requests made, as [route, params].
		 *
		 * @var array<int, array{0: string, 1: array}>
		 */
		private array $requests = [];

		/**
		 * Whether the runner request throws.
		 *
		 * @var bool
		 */
		private bool $runnerFails = false;

		/**
		 * The listener under test.
		 *
		 * @var AgentPoolInvalidationListener
		 */
		private AgentPoolInvalidationListener $listener;

		/**
		 * Build the listener over a real invalidator and a fake AppAPI.
		 *
		 * @return void
		 */
		protected function setUp(): void {
			$test = $this;
			$appApi = new class ($test) {
				/**
				 * Constructor.
				 *
				 * @param AgentPoolInvalidationListenerTest $test The test recording requests.
				 */
				public function __construct(private readonly AgentPoolInvalidationListenerTest $test) {
				}

				/**
				 * The runner ExApp.
				 *
				 * @param string $appId The ExApp id.
				 *
				 * @return array
				 */
				public function getExApp(string $appId): array {
					return ['appid' => $appId, 'enabled' => 1];
				}

				/**
				 * Record a request.
				 *
				 * @param string      $appId   The ExApp id.
				 * @param string      $route   The route.
				 * @param string|null $userId  The user.
				 * @param string      $method  The method.
				 * @param array       $params  The params.
				 * @param array       $options The options.
				 *
				 * @return object
				 */
				public function exAppRequest(string $appId, string $route, ?string $userId, string $method, array $params, array $options): object {
					return $this->test->recordRequest(route: $route, params: $params);
				}
			};

			$container = $this->createMock(originalClassName: ContainerInterface::class);
			$container->method('get')->willReturn($appApi);
			$appManager = $this->createMock(originalClassName: IAppManager::class);
			$appManager->method('isEnabledForAnyone')->willReturn(true);

			$matcher = $this->createMock(originalClassName: AgentObjectMatcher::class);
			$matcher->method('isAgent')->willReturnCallback(
				static fn (ObjectEntity $object): bool => ((string)$object->getSchema() === 'agent')
			);

			$this->listener = new AgentPoolInvalidationListener(
				new CliPoolInvalidator(appManager: $appManager, container: $container, logger: $this->createMock(originalClassName: LoggerInterface::class)),
				$matcher,
				$this->createMock(originalClassName: LoggerInterface::class)
			);
		}//end setUp()

		/**
		 * Record one runner request (called by the fake AppAPI).
		 *
		 * @param string $route  The route.
		 * @param array  $params The params.
		 *
		 * @return object A response stand-in.
		 */
		public function recordRequest(string $route, array $params): object {
			if ($this->runnerFails === true) {
				throw new RuntimeException('runner down');
			}

			$this->requests[] = [$route, $params];
			return new \stdClass();
		}//end recordRequest()

		/**
		 * An object with the given tools.
		 *
		 * @param array  $tools  The stored tools.
		 * @param string $schema The schema the matcher reads.
		 *
		 * @return ObjectEntity
		 */
		private function object(array $tools, string $schema = 'agent'): ObjectEntity {
			$entity = new ObjectEntity();
			$entity->setUuid('agent-1');
			$entity->setSchema($schema);
			$entity->setObject(['name' => 'Digest', 'tools' => $tools]);
			return $entity;
		}//end object()

		/**
		 * A revoked tool reaps the agent's pooled processes, by its hashed tag.
		 *
		 * @return void
		 */
		public function testARevokedToolReapsTheAgentsProcesses(): void {
			$before = $this->object(tools: ['files.listFiles', 'hermiq.sendMail']);
			$this->listener->handle(new ObjectUpdatedEvent($this->object(tools: ['files.listFiles']), $before));

			$this->assertSame(expected: [['/pool/invalidate', ['poolAgent' => hash('sha256', 'agent|agent-1')]]], actual: $this->requests);
		}//end testARevokedToolReapsTheAgentsProcesses()

		/**
		 * A deleted agent's processes are reaped too.
		 *
		 * @return void
		 */
		public function testADeletedAgentsProcessesAreReaped(): void {
			$this->listener->handle(new ObjectDeletedEvent($this->object(tools: ['files.listFiles'])));

			$this->assertCount(expectedCount: 1, haystack: $this->requests);
		}//end testADeletedAgentsProcessesAreReaped()

		/**
		 * A save that leaves the tools as they were, another object, or a create, reaps nothing.
		 *
		 * @return void
		 */
		public function testNothingAProcessHoldsChangedReapsNothing(): void {
			$this->listener->handle(new ObjectUpdatedEvent($this->object(tools: ['files.listFiles']), $this->object(tools: ['files.listFiles'])));
			$this->listener->handle(new ObjectUpdatedEvent($this->object(tools: ['a'], schema: 'note'), $this->object(tools: ['b'], schema: 'note')));
			$this->listener->handle(new ObjectDeletedEvent($this->object(tools: ['a'], schema: 'note')));
			$this->listener->handle(new ObjectCreatedEvent($this->object(tools: ['a'])));

			$this->assertSame(expected: [], actual: $this->requests);
		}//end testNothingAProcessHoldsChangedReapsNothing()

		/**
		 * A runner that fails never fails the agent save.
		 *
		 * @return void
		 */
		public function testAFailingRunnerNeverFailsTheSave(): void {
			$this->runnerFails = true;

			$this->listener->handle(new ObjectUpdatedEvent($this->object(tools: []), $this->object(tools: ['hermiq.sendMail'])));

			$this->assertSame(expected: [], actual: $this->requests);
		}//end testAFailingRunnerNeverFailsTheSave()
	}//end class
}
