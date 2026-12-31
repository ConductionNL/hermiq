<?php

/**
 * Unit tests for the SeedsOneObjectByName trait.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Repair helper, no functional requirement of its own.
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Repair\Support;

use Exception;
use OCA\Hermiq\Repair\FindsSeedObjectByName;
use OCA\Hermiq\Repair\Support\RunsUnderSystemIdentity;
use OCA\Hermiq\Repair\Support\SeedsOneObjectByName;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The trait seeds an object once by name and never fails the upgrade.
 */
class SeedsOneObjectByNameTest extends TestCase {

	/**
	 * The container.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface $container;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The repair output.
	 *
	 * @var IOutput&MockObject
	 */
	private IOutput $output;

	/**
	 * The OpenRegister object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $store;

	/**
	 * A host class that uses the trait with its two helper traits.
	 *
	 * @var object
	 */
	private object $host;

	/**
	 * Build the host on mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
		$this->output    = $this->createMock(IOutput::class);
		$this->store     = $this->createMock(ObjectService::class);
		$this->store->method('setRegister')->willReturnSelf();
		$this->store->method('setSchema')->willReturnSelf();
		// A mocked runAsSystem() runs nothing unless it invokes the callable it is given.
		$this->store->method('runAsSystem')->willReturnCallback(
			static function (callable $work): void {
				$work();
			}
		);

		$this->host = new class ($this->container, $this->logger) {
			use FindsSeedObjectByName;
			use RunsUnderSystemIdentity;
			use SeedsOneObjectByName;

			private const REGISTER_SLUG = 'hermiq';

			/**
			 * Constructor.
			 *
			 * @param ContainerInterface $container The container.
			 * @param LoggerInterface    $logger    The logger.
			 */
			public function __construct(
				private readonly ContainerInterface $container,
				private readonly LoggerInterface $logger,
			) {
			}

			/**
			 * Call the trait's private seeder.
			 *
			 * @param IOutput              $output The output.
			 * @param string               $schema The schema.
			 * @param array<string, mixed> $object The object.
			 *
			 * @return void
			 */
			public function seed(IOutput $output, string $schema, array $object): void {
				$this->seedOneByName(output: $output, schema: $schema, object: $object);
			}
		};
	}//end setUp()

	/**
	 * An object entity whose payload carries a name.
	 *
	 * @param string $name The name.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function entity(string $name): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['name' => $name]);

		return $entity;
	}//end entity()

	/**
	 * A missing OpenRegister is a warning and a log line, never a failure, and nothing is saved.
	 *
	 * @return void
	 */
	public function testAMissingOpenRegisterIsSkippedWithAWarning(): void {
		$this->container->method('get')->willThrowException(new Exception('no such service'));
		$this->output->expects(self::once())->method('warning')->with('OpenRegister not available, skipping the Planner seed.');
		$this->logger->expects(self::once())->method('warning')->with('[hermiq] Planner seed skipped: no such service');
		$this->store->expects(self::never())->method('saveObject');

		$this->host->seed($this->output, 'skill', ['name' => 'Planner']);
	}//end testAMissingOpenRegisterIsSkippedWithAWarning()

	/**
	 * An object whose name is free is saved into the schema and reported as seeded.
	 *
	 * @return void
	 */
	public function testAFreeNameIsSeeded(): void {
		$this->container->method('get')->willReturn($this->store);
		$this->store->method('findAll')->willReturn([]);
		$this->store->expects(self::once())->method('saveObject')->with(
			self::identicalTo(['name' => 'Planner', 'steps' => 3]),
			self::callback(
				static fn (ObjectSaveOptions $options): bool => $options->target->register === 'hermiq'
					&& $options->target->schema === 'skill'
			),
			false,
			false
		);
		$this->output->expects(self::once())->method('info')->with('Planner seeded.');

		$this->host->seed($this->output, 'skill', ['name' => 'Planner', 'steps' => 3]);
	}//end testAFreeNameIsSeeded()

	/**
	 * An existing name is left as it is, and nothing is saved.
	 *
	 * @return void
	 */
	public function testAnExistingNameIsLeftAlone(): void {
		$this->container->method('get')->willReturn($this->store);
		$this->store->method('findAll')->willReturn([$this->entity('Planner')]);
		$this->store->expects(self::never())->method('saveObject');
		$this->output->expects(self::once())->method('info')->with('Planner already present, left as it is.');

		$this->host->seed($this->output, 'skill', ['name' => 'Planner']);
	}//end testAnExistingNameIsLeftAlone()

	/**
	 * A failed write is a warning on the output and an error in the log, and does not escape.
	 *
	 * @return void
	 */
	public function testAFailedWriteIsReportedAndNeverThrown(): void {
		$this->container->method('get')->willReturn($this->store);
		$this->store->method('findAll')->willReturn([]);
		$this->store->method('saveObject')->willThrowException(new Exception('validation failed'));
		$this->output->expects(self::once())->method('warning')->with('Could not seed the Planner: validation failed');
		$this->logger->expects(self::once())->method('error')->with('[hermiq] Planner seed failed: validation failed');

		$this->host->seed($this->output, 'skill', ['name' => 'Planner']);
	}//end testAFailedWriteIsReportedAndNeverThrown()
}//end class
