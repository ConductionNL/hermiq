<?php

/**
 * Unit tests for LiteracyLessonVersionListener (literacy-report-on-engine).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\LiteracyLessonVersionListener;
use OCA\Hermiq\Service\ObjectSaver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\Hermiq\Listener\LiteracyLessonVersionListener
 */
#[UsesClass(ObjectSaver::class)]
class LiteracyLessonVersionListenerTest extends TestCase {

	/**
	 * A lesson object.
	 *
	 * @param int $version The lesson version.
	 *
	 * @return ObjectEntity
	 */
	private static function lesson(int $version): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid('lesson-1');
		$object->setSchema('literacylesson');
		$object->setRegister('hermiq');
		$object->setObject(['slug' => 'prompts', 'locale' => 'en', 'version' => $version]);
		return $object;
	}//end lesson()

	/**
	 * A completion object.
	 *
	 * @param int $version The completed version.
	 *
	 * @return ObjectEntity
	 */
	private static function completion(int $version): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid('completion-'.$version);
		$object->setObject(['userId' => 'u', 'lessonSlug' => 'prompts', 'locale' => 'en', 'lessonVersion' => $version, 'current' => true]);
		return $object;
	}//end completion()

	/**
	 * The listener over a stored set of completions; the list collects the saved payloads.
	 *
	 * @param array<int, ObjectEntity> $stored The completions found.
	 * @param array<int, array>        $saved  Receives each saved payload and uuid.
	 *
	 * @return LiteracyLessonVersionListener
	 */
	private function listener(array $stored, array &$saved): LiteracyLessonVersionListener {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn($stored);

		$objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saved) {
				$saved[] = ['object' => $object, 'uuid' => $options->uuid ?? null];
				return null;
			}
		);

		return new LiteracyLessonVersionListener(
			objects: $objects,
			schemaMapper: $this->createMock(originalClassName: SchemaMapper::class),
			registerMapper: $this->createMock(originalClassName: RegisterMapper::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end listener()

	/**
	 * A version rise clears `current` on the older completions only.
	 *
	 * @return void
	 */
	public function testAVersionRiseClearsTheFlagOfOlderCompletions(): void {
		$saved = [];
		$listener = $this->listener(stored: [self::completion(version: 1), self::completion(version: 2)], saved: $saved);

		$listener->handle(new ObjectUpdatedEvent(self::lesson(version: 2), self::lesson(version: 1)));

		self::assertCount(expectedCount: 1, haystack: $saved);
		self::assertSame(expected: 'completion-1', actual: $saved[0]['uuid']);
		self::assertFalse(condition: $saved[0]['object']['current']);
		self::assertSame(expected: 'u', actual: $saved[0]['object']['userId']);
	}//end testAVersionRiseClearsTheFlagOfOlderCompletions()

	/**
	 * An edit that keeps the version leaves every completion alone.
	 *
	 * @return void
	 */
	public function testAnEditWithoutAVersionRiseWritesNothing(): void {
		$saved = [];
		$listener = $this->listener(stored: [self::completion(version: 1)], saved: $saved);

		$listener->handle(new ObjectUpdatedEvent(self::lesson(version: 1), self::lesson(version: 1)));

		self::assertSame(expected: [], actual: $saved);
	}//end testAnEditWithoutAVersionRiseWritesNothing()

	/**
	 * Another event, or an object of another schema, is ignored.
	 *
	 * @return void
	 */
	public function testOtherEventsAndSchemasAreIgnored(): void {
		$saved = [];
		$listener = $this->listener(stored: [self::completion(version: 1)], saved: $saved);

		$listener->handle(new ObjectCreatedEvent(self::lesson(version: 2)));
		$other = self::lesson(version: 2);
		$other->setSchema('agent');
		$listener->handle(new ObjectUpdatedEvent($other, self::lesson(version: 1)));

		self::assertSame(expected: [], actual: $saved);
	}//end testOtherEventsAndSchemasAreIgnored()
}//end class
