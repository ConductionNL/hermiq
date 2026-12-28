<?php

/**
 * Tests for the literacy completion `current` backfill.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\BackfillLiteracyCompletionCurrent;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectPatch;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Rows with and without the flag, current and older versions, and a second run.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
class BackfillLiteracyCompletionCurrentTest extends TestCase {

	/**
	 * A stored object with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function stored(string $uuid, array $data) {
		$object = $this->createMock(ObjectEntity::class);
		$object->method('getUuid')->willReturn($uuid);
		$object->method('getObject')->willReturnCallback(static fn (): array => $data);

		return $object;
	}//end stored()

	/**
	 * A lesson of the given version.
	 *
	 * @param int $version The lesson version.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function lesson(int $version) {
		return $this->stored(uuid: 'lesson-1', data: ['slug' => 'prompts', 'locale' => 'en', 'version' => $version]);
	}//end lesson()

	/**
	 * A completion of the given lesson version, with the flag when given.
	 *
	 * @param string    $uuid    The uuid.
	 * @param int       $version The completed lesson version.
	 * @param bool|null $current The flag, or null for none.
	 * @param string    $slug    The lesson slug.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function completion(string $uuid, int $version, ?bool $current = null, string $slug = 'prompts') {
		$data = ['userId' => 'u', 'lessonSlug' => $slug, 'lessonVersion' => $version, 'locale' => 'en'];
		if ($current !== null) {
			$data['current'] = $current;
		}

		return $this->stored(uuid: $uuid, data: $data);
	}//end completion()

	/**
	 * An ObjectService serving the lessons and completions, recording the patches.
	 *
	 * @param array<int, ObjectEntity> $lessons     The stored lessons.
	 * @param array<int, ObjectEntity> $completions The stored completions.
	 * @param array<int, array>        $patches     Filled with [uuid, data] per patch.
	 *
	 * @return ObjectService&MockObject
	 */
	private function service(array $lessons, array $completions, array &$patches) {
		$service = $this->createMock(ObjectService::class);
		$service->method('runAsSystem')->willReturnCallback(static fn (callable $operation) => $operation());
		$service->method('setRegister')->willReturnSelf();
		$schema = '';
		$service->method('setSchema')->willReturnCallback(
			function (string $slug) use (&$schema, $service) {
				$schema = $slug;
				return $service;
			}
		);
		$service->method('findAll')->willReturnCallback(
			function (array $config) use (&$schema, $lessons, $completions): array {
				$all = $lessons;
				if ($schema === 'literacycompletion') {
					$all = $completions;
				}

				return array_slice($all, (int)($config['offset'] ?? 0), (int)($config['limit'] ?? 100));
			}
		);
		$service->method('patchObject')->willReturnCallback(
			function (ObjectPatch $patch) use (&$patches): ObjectEntity {
				$patches[] = [$patch->objectId, $patch->data];
				return $this->createMock(ObjectEntity::class);
			}
		);

		return $service;
	}//end service()

	/**
	 * Run the step against a service.
	 *
	 * @param ObjectService|null $service The service, or null when OpenRegister is missing.
	 *
	 * @return IOutput&MockObject
	 */
	private function runStep(?ObjectService $service) {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($service) {
				if ($service !== null && $id === ObjectService::class) {
					return $service;
				}

				throw new RuntimeException('not available: ' . $id);
			}
		);
		$output = $this->createMock(IOutput::class);
		(new BackfillLiteracyCompletionCurrent($container, $this->createMock(LoggerInterface::class)))->run($output);

		return $output;
	}//end runStep()

	/**
	 * A flagless completion of the current version counts; one of an older version does not.
	 *
	 * @return void
	 */
	public function testFlaglessCompletionsGetTheirFlagFromTheLessonVersion(): void {
		$patches = [];
		$service = $this->service(
			lessons: [$this->lesson(version: 2)],
			completions: [
				$this->completion(uuid: 'c-current', version: 2),
				$this->completion(uuid: 'c-newer', version: 3),
				$this->completion(uuid: 'c-older', version: 1),
			],
			patches: $patches
		);

		$this->runStep(service: $service);

		$this->assertSame(
			[['c-current', ['current' => true]], ['c-newer', ['current' => true]], ['c-older', ['current' => false]]],
			$patches
		);
	}//end testFlaglessCompletionsGetTheirFlagFromTheLessonVersion()

	/**
	 * A completion that has the flag, true or false, is never rewritten, so a second run changes nothing.
	 *
	 * @return void
	 */
	public function testACompletionWithTheFlagIsLeftAlone(): void {
		$patches = [];
		$service = $this->service(
			lessons: [$this->lesson(version: 2)],
			completions: [
				$this->completion(uuid: 'c-true', version: 1, current: true),
				$this->completion(uuid: 'c-false', version: 2, current: false),
			],
			patches: $patches
		);

		$output = $this->runStep(service: $service);

		$this->assertSame([], $patches);
		$output->expects($this->never())->method('warning');
	}//end testACompletionWithTheFlagIsLeftAlone()

	/**
	 * A completion whose lesson is gone does not count, as in the former report, which only counted existing lessons.
	 *
	 * @return void
	 */
	public function testACompletionOfAMissingLessonDoesNotCount(): void {
		$patches = [];
		$service = $this->service(
			lessons: [$this->lesson(version: 2)],
			completions: [$this->completion(uuid: 'c-orphan', version: 1, current: null, slug: 'retired')],
			patches: $patches
		);

		$this->runStep(service: $service);

		$this->assertSame([['c-orphan', ['current' => false]]], $patches);
	}//end testACompletionOfAMissingLessonDoesNotCount()

	/**
	 * Run twice against a store that keeps what the first run wrote: the second run changes nothing.
	 *
	 * @return void
	 */
	public function testASecondRunChangesNothing(): void {
		$store = [
			'c-1' => ['lessonSlug' => 'prompts', 'lessonVersion' => 2, 'locale' => 'en'],
			'c-2' => ['lessonSlug' => 'prompts', 'lessonVersion' => 1, 'locale' => 'en'],
		];
		$entities = [];
		foreach (array_keys($store) as $uuid) {
			$entity = $this->createMock(ObjectEntity::class);
			$entity->method('getUuid')->willReturn($uuid);
			$entity->method('getObject')->willReturnCallback(function () use (&$store, $uuid): array {
				return $store[$uuid];
			});
			$entities[] = $entity;
		}

		$patches = [];
		$service = $this->service(lessons: [$this->lesson(version: 2)], completions: $entities, patches: $patches);
		$writes = 0;
		$service->method('patchObject')->willReturnCallback(
			function (ObjectPatch $patch) use (&$store, &$writes): ObjectEntity {
				$store[$patch->objectId] = array_merge($store[$patch->objectId], $patch->data);
				$writes++;
				return $this->createMock(ObjectEntity::class);
			}
		);

		$this->runStep(service: $service);
		$afterFirst = $store;
		$writesAfterFirst = $writes;
		$this->runStep(service: $service);

		$this->assertSame(true, $afterFirst['c-1']['current']);
		$this->assertSame(false, $afterFirst['c-2']['current']);
		$this->assertSame(2, $writesAfterFirst);
		$this->assertSame($afterFirst, $store);
		$this->assertSame(2, $writes);
	}//end testASecondRunChangesNothing()

	/**
	 * More completions than one page are all read.
	 *
	 * @return void
	 */
	public function testEveryPageIsRead(): void {
		$patches = [];
		$completions = [];
		for ($i = 0; $i < (BackfillLiteracyCompletionCurrent::PAGE_SIZE + 3); $i++) {
			$completions[] = $this->completion(uuid: 'c-' . $i, version: 1);
		}

		$service = $this->service(lessons: [$this->lesson(version: 1)], completions: $completions, patches: $patches);

		$this->runStep(service: $service);

		$this->assertCount(BackfillLiteracyCompletionCurrent::PAGE_SIZE + 3, $patches);
	}//end testEveryPageIsRead()

	/**
	 * A repair step without OpenRegister warns and writes nothing.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterItWarns(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no OpenRegister'));
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning');

		(new BackfillLiteracyCompletionCurrent($container, $this->createMock(LoggerInterface::class)))->run($output);
	}//end testWithoutOpenRegisterItWarns()

	/**
	 * The step names itself.
	 *
	 * @return void
	 */
	public function testItNamesItself(): void {
		$step = new BackfillLiteracyCompletionCurrent($this->createMock(ContainerInterface::class), $this->createMock(LoggerInterface::class));

		$this->assertStringContainsString('literacy completions', $step->getName());
	}//end testItNamesItself()
}//end class
