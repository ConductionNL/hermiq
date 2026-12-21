<?php

/**
 * Unit tests for the SeedComplianceControls repair step (compliance-control-packs).
 *
 * Covers the fresh-install seed (3 ControlFramework rows + their Control rows) and
 * idempotency: a re-run does not duplicate an already-seeded framework (matched by
 * `slug`) or control (matched by `frameworkSlug`+`controlId`).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\SeedComplianceControls;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Contract\ObjectSaveOptions as PublishedObjectSaveOptions;

/**
 * Tests for the compliance-control-packs SeedComplianceControls repair step.
 *
 * @spec openspec/changes/compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
 */
class SeedComplianceControlsTest extends TestCase {

	/**
	 * A stateful ObjectService test double keyed by schema, recording every
	 * saveObject() call (mirrors SeedBudgetsTest/SeedAiFeatures's precedent).
	 *
	 * @param array<string, array<int, ObjectEntity>> $bySchema Schema slug → objects.
	 *
	 * @return ObjectService
	 */
	private function objectService(array $bySchema): ObjectService {
		return new class($bySchema) extends ObjectService {
			private ?string $schema = null;

			/**
			 * @var array<int, array{schema: string, object: array}>
			 */
			public array $saved = [];

			/**
			 * Schema whose saves fail, or null.
			 *
			 * @var string|null
			 */
			public ?string $failSchema = null;

			/**
			 * @param array<string, array<int, ObjectEntity>> $bySchema Schema slug → objects.
			 */
			public function __construct(
				private array $bySchema,
			) {
			}

			public function setRegister(mixed $register): static {
				return $this;
			}

			public function setSchema(mixed $schema): static {
				$this->schema = (string)$schema;
				return $this;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return ($this->bySchema[$this->schema] ?? []);
			}

			public function saveObject(
				array|ObjectEntity $object,
				ObjectSaveOptions|PublishedObjectSaveOptions $options = new ObjectSaveOptions(),
				bool $_rbac = true,
				bool $_multitenancy = true
			): ObjectEntity {
				$extend = $options->extend ?? [];
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$silent = $options->policy->silent ?? false;
				$_validation = $options->policy->validation ?? true;
				$uploadedFiles = $options->uploadedFiles;
				$currentUser = $options->actor->currentUser;
				$failIfExists = $options->policy->failIfExists ?? false;
				$_unowned = $options->actor->unowned ?? false;
				$_dedupOverride = $options->policy->dedupOverride ?? false;
				$_owner = $options->actor->owner;
				if ((string)$schema === $this->failSchema) {
					throw new \RuntimeException('register is read-only');
				}

				$payload = is_array($object) ? $object : $object->getObject();
				$this->saved[] = ['schema' => (string)$schema, 'object' => $payload];

				$entity = new ObjectEntity();
				$entity->setUuid('new-' . count($this->saved));
				$entity->setObject($payload);
				return $entity;
			}
		};

	}//end objectService()

	/**
	 * An object with the given payload.
	 *
	 * @param string $uuid The uuid.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return ObjectEntity
	 */
	private function object(string $uuid, array $payload): ObjectEntity {
		$e = new ObjectEntity();
		$e->setUuid($uuid);
		$e->setObject($payload);
		return $e;
	}//end object()

	/**
	 * A container resolving ObjectService to the given double.
	 *
	 * @param ObjectService $objectService The object service double.
	 *
	 * @return ContainerInterface
	 */
	private function container(ObjectService $objectService): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $class) => match ($class) {
				ObjectService::class => $objectService,
				default => throw new \RuntimeException("Unexpected service: {$class}"),
			}
		);

		return $container;
	}//end container()

	/**
	 * A fresh install seeds all 3 ControlFramework rows and all 11 Control rows (compliance-ai-literacy added art.4).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
	 */
	public function testFreshInstallSeedsFrameworksAndControls(): void {
		$objectService = $this->objectService(['agentcontrolframework' => [], 'agentcompliancecontrol' => []]);

		$step = new SeedComplianceControls(
			container: $this->container(objectService: $objectService),
			logger: $this->createMock(LoggerInterface::class),
		);

		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method(constraint: 'info')
			->with($this->stringContains(string: '(3 framework(s), 13 control(s) new)'));
		$step->run(output: $output);

		$frameworks = array_filter($objectService->saved, static fn (array $s) => $s['schema'] === 'agentcontrolframework');
		$controls = array_filter($objectService->saved, static fn (array $s) => $s['schema'] === 'agentcompliancecontrol');

		$this->assertCount(3, $frameworks, 'EU AI Act, ISO/IEC 42001, and NIST AI RMF must all be seeded.');
		$this->assertCount(expectedCount: 13, haystack: $controls, message: 'All 13 seeded controls must be created.');

		$slugs = array_map(static fn (array $s) => $s['object']['slug'], $frameworks);
		$this->assertSame(['eu-ai-act', 'iso-42001', 'nist-ai-rmf'], array_values($slugs));

	}//end testFreshInstallSeedsFrameworksAndControls()

	/**
	 * A re-run does not duplicate an already-seeded framework (matched by slug) or
	 * control (matched by frameworkSlug+controlId).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-2-seed-the-catalogue-idempotently
	 */
	public function testReRunIsIdempotent(): void {
		$existingFramework = $this->object('fw-eu', ['slug' => 'eu-ai-act', 'name' => 'EU AI Act']);
		$existingControl = $this->object('ctrl-1', ['frameworkSlug' => 'eu-ai-act', 'controlId' => 'art.12']);

		$objectService = $this->objectService(
			[
				'agentcontrolframework' => [$existingFramework],
				'agentcompliancecontrol' => [$existingControl],
			]
		);

		$step = new SeedComplianceControls(
			container: $this->container(objectService: $objectService),
			logger: $this->createMock(LoggerInterface::class),
		);

		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method(constraint: 'info')
			->with($this->stringContains(string: '(2 framework(s), 12 control(s) new)'));
		$step->run(output: $output);

		$frameworks = array_filter($objectService->saved, static fn (array $s) => $s['schema'] === 'agentcontrolframework');
		$controls = array_filter($objectService->saved, static fn (array $s) => $s['schema'] === 'agentcompliancecontrol');

		// The eu-ai-act framework and its art.12 control are skipped (already exist);
		// the remaining 2 frameworks and 12 controls are still created.
		$this->assertCount(2, $frameworks);
		$this->assertCount(expectedCount: 12, haystack: $controls);

		$newFrameworkSlugs = array_map(static fn (array $s) => $s['object']['slug'], $frameworks);
		$this->assertNotContains('eu-ai-act', $newFrameworkSlugs);

		$newControlIds = array_map(static fn (array $s) => $s['object']['controlId'], $controls);
		$this->assertNotContains('art.12', $newControlIds);

	}//end testReRunIsIdempotent()

	/**
	 * A failing save is reported per row and does not stop the rest; rows that
	 * are not objects never count as an existing seed.
	 *
	 * @return void
	 */
	public function testFailedSavesAreWarnedAndNonObjectRowsIgnored(): void {
		$objectService = $this->objectService(
			[
				'agentcontrolframework' => [['slug' => 'eu-ai-act']],
				'agentcompliancecontrol' => [['frameworkSlug' => 'eu-ai-act', 'controlId' => 'art.12']],
			]
		);
		$objectService->failSchema = 'agentcontrolframework';

		$warnings = [];
		$output = $this->createMock(IOutput::class);
		$output->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('error');

		$step = new SeedComplianceControls(container: $this->container(objectService: $objectService), logger: $logger);
		$step->run(output: $output);

		$this->assertSame(
			[
				'Could not seed control framework "eu-ai-act": register is read-only',
				'Could not seed control framework "iso-42001": register is read-only',
				'Could not seed control framework "nist-ai-rmf": register is read-only',
			],
			$warnings
		);
		$controls = array_filter($objectService->saved, static fn (array $s) => $s['schema'] === 'agentcompliancecontrol');
		$this->assertCount(expectedCount: 13, haystack: $controls, message: 'An array row is not a stored control, so art.12 is still seeded.');

		$objectService->failSchema = 'agentcompliancecontrol';
		$objectService->saved = [];
		$warnings = [];
		$quiet = new SeedComplianceControls(container: $this->container(objectService: $objectService), logger: $this->createMock(LoggerInterface::class));
		$quiet->run(output: $output);

		$this->assertCount(expectedCount: 13, haystack: $warnings);
		$this->assertContains('Could not seed control "eu-ai-act/art.12": register is read-only', $warnings);
	}//end testFailedSavesAreWarnedAndNonObjectRowsIgnored()
}//end class
