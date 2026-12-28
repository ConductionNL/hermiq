<?php

/**
 * Hermiq LiteracyLessonVersionListener.
 *
 * Clears the `current` flag on the completions of a lesson when the lesson's
 * version rises, so the literacy report template can count current completions.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Listener
 * @package  OCA\Hermiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Listener;

use OCA\Hermiq\Service\ObjectSaver;
use OCA\Hermiq\Service\Literacy\LiteracyCourse;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * When a lesson's version rises, the completions of the older versions stop being current.
 *
 * Never throws: saving a lesson must not fail because a completion could not be updated.
 *
 * @listener-placement inline write — an administrator saves a lesson rarely; the flag must be right before the next report reads it.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/literacy-report-on-engine/design.md
 */
class LiteracyLessonVersionListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param ObjectService   $objects        OpenRegister's object service.
	 * @param LoggerInterface $logger         PSR-3 logger.
	 * @param SchemaMapper    $schemaMapper   Tells a lesson from other objects.
	 * @param RegisterMapper  $registerMapper Tells hermiq's register from others.
	 */
	public function __construct(
		private readonly ObjectService $objects,
		private readonly LoggerInterface $logger,
		private readonly SchemaMapper $schemaMapper,
		private readonly RegisterMapper $registerMapper,
	) {
	}//end __construct()

	/**
	 * Clear `current` on the completions of the lesson when its version rose.
	 *
	 * @param Event $event The dispatched OpenRegister object event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/literacy-report-on-engine/design.md
	 */
	public function handle(Event $event): void {
		$lesson = $this->risenLesson(event: $event);
		if ($lesson === null) {
			return;
		}

		try {
			$this->clearCurrent(lesson: $lesson);
		} catch (Throwable $e) {
			$this->logger->warning('[LiteracyLessonVersionListener] completions not cleared: ' . $e->getMessage());
		}
	}//end handle()

	/**
	 * The lesson an update gave a higher version, or null for any other event.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return ObjectEntity|null
	 */
	private function risenLesson(Event $event): ?ObjectEntity {
		if (($event instanceof ObjectUpdatedEvent) === false) {
			return null;
		}

		$new = $event->getNewObject();
		$old = $event->getOldObject();
		if ($old === null) {
			return null;
		}

		if ($this->isRisenLesson(new: $new, old: $old) === true) {
			return $new;
		}

		return null;
	}//end risenLesson()

	/**
	 * Whether the new object is a lesson of a higher version than the old one.
	 *
	 * @param ObjectEntity $new The object after the update.
	 * @param ObjectEntity $old The object before it.
	 *
	 * @return bool
	 */
	private function isRisenLesson(ObjectEntity $new, ObjectEntity $old): bool {
		return $this->isLesson(object: $new) === true && $this->versionOf(object: $new) > $this->versionOf(object: $old);
	}//end isRisenLesson()

	/**
	 * Whether an object is a literacy lesson.
	 *
	 * @param ObjectEntity $object The written object.
	 *
	 * @return bool
	 */
	private function isLesson(ObjectEntity $object): bool {
		$schemaId = (string)$object->getSchema();
		if (ctype_digit($schemaId) === true) {
			return $this->lessonById(object: $object, schemaId: (int)$schemaId);
		}

		return $schemaId === LiteracyCourse::LESSON_SCHEMA;
	}//end isLesson()

	/**
	 * Whether a numeric schema id is the lesson schema of hermiq's register.
	 *
	 * @param ObjectEntity $object   The written object.
	 * @param int          $schemaId Its schema id.
	 *
	 * @return bool
	 */
	private function lessonById(ObjectEntity $object, int $schemaId): bool {
		try {
			$schema = (string)$this->schemaMapper->find($schemaId)->getSlug();
			$register = (string)$this->registerMapper->find((int)$object->getRegister())->getSlug();
		} catch (Throwable $e) {
			return false;
		}

		return $schema === LiteracyCourse::LESSON_SCHEMA && $register === LiteracyCourse::REGISTER_SLUG;
	}//end lessonById()

	/**
	 * A lesson's version, 1 when unset.
	 *
	 * @param ObjectEntity $object The lesson.
	 *
	 * @return int
	 */
	private function versionOf(ObjectEntity $object): int {
		return max(1, (int)($object->getObject()['version'] ?? 1));
	}//end versionOf()

	/**
	 * Set `current` to false on every current completion of the lesson that is older than its version.
	 *
	 * @param ObjectEntity $lesson The lesson whose version rose.
	 *
	 * @return void
	 */
	private function clearCurrent(ObjectEntity $lesson): void {
		foreach ($this->outdatedCompletions(lesson: $lesson) as $completion) {
			$data = $completion->getObject();
			$data['current'] = false;
			(new ObjectSaver())->save(
				objectService: $this->objects,
				object: $data,
				target: new ObjectFindTarget(register: LiteracyCourse::REGISTER_SLUG, schema: LiteracyCourse::COMPLETION_SCHEMA),
				options: ['uuid' => (string)$completion->getUuid(), 'rbac' => false, 'multitenancy' => false]
			);
		}
	}//end clearCurrent()

	/**
	 * The current completions of the lesson, in its language, of an older version.
	 *
	 * @param ObjectEntity $lesson The lesson.
	 *
	 * @return array<int, ObjectEntity>
	 */
	private function outdatedCompletions(ObjectEntity $lesson): array {
		$data = $lesson->getObject();
		if (($data['slug'] ?? '') === '') {
			return [];
		}

		$filters = ['lessonSlug' => (string)$data['slug'], 'locale' => (string)($data['locale'] ?? ''), 'current' => true];
		$found = $this->objects->setRegister(LiteracyCourse::REGISTER_SLUG)->setSchema(LiteracyCourse::COMPLETION_SCHEMA)
			->findAll(config: ['filters' => $filters, 'limit' => 1000], _rbac: false, _multitenancy: false);

		return array_values(array_filter($found, fn (mixed $completion): bool => $this->isOutdated(completion: $completion, lesson: $lesson)));
	}//end outdatedCompletions()

	/**
	 * Whether a stored completion is of the same lesson and language and of an older version.
	 *
	 * @param mixed        $completion A stored object.
	 * @param ObjectEntity $lesson     The lesson.
	 *
	 * @return bool
	 */
	private function isOutdated(mixed $completion, ObjectEntity $lesson): bool {
		if (($completion instanceof ObjectEntity) === false) {
			return false;
		}

		$data = $completion->getObject();
		$mine = $lesson->getObject();
		$same = ($data['lessonSlug'] ?? '') === ($mine['slug'] ?? '') && ($data['locale'] ?? '') === ($mine['locale'] ?? '');

		return $same && (int)($data['lessonVersion'] ?? 0) < $this->versionOf(object: $lesson);
	}//end isOutdated()
}//end class
