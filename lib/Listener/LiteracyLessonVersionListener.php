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
	 * @param SchemaMapper    $schemaMapper   Tells a lesson from other objects.
	 * @param RegisterMapper  $registerMapper Tells hermiq's register from others.
	 * @param LoggerInterface $logger         PSR-3 logger.
	 */
	public function __construct(
		private readonly ObjectService $objects,
		private readonly SchemaMapper $schemaMapper,
		private readonly RegisterMapper $registerMapper,
		private readonly LoggerInterface $logger,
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
		if (($event instanceof ObjectUpdatedEvent) === false) {
			return;
		}

		$new = $event->getNewObject();
		$old = $event->getOldObject();
		if ($old === null || $this->isLesson(object: $new) === false || $this->versionOf(object: $new) <= $this->versionOf(object: $old)) {
			return;
		}

		try {
			$data = $new->getObject();
			$this->clearCurrent(slug: (string)($data['slug'] ?? ''), locale: (string)($data['locale'] ?? ''), version: $this->versionOf(object: $new));
		} catch (Throwable $e) {
			$this->logger->warning('[LiteracyLessonVersionListener] completions not cleared: ' . $e->getMessage());
		}
	}//end handle()

	/**
	 * Whether an object is a literacy lesson.
	 *
	 * @param ObjectEntity $object The written object.
	 *
	 * @return bool
	 */
	private function isLesson(ObjectEntity $object): bool {
		$schemaId = (string)$object->getSchema();
		if ($schemaId === LiteracyCourse::LESSON_SCHEMA || ctype_digit($schemaId) === false) {
			return $schemaId === LiteracyCourse::LESSON_SCHEMA;
		}

		try {
			$slugs = [
				(string)$this->schemaMapper->find((int)$schemaId)->getSlug(),
				(string)$this->registerMapper->find((int)$object->getRegister())->getSlug(),
			];
		} catch (Throwable $e) {
			return false;
		}

		return $slugs === [LiteracyCourse::LESSON_SCHEMA, LiteracyCourse::REGISTER_SLUG];
	}//end isLesson()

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
	 * Set `current` to false on every current completion of the lesson that is older than the version.
	 *
	 * @param string $slug    The lesson.
	 * @param string $locale  Its language.
	 * @param int    $version The lesson's new version.
	 *
	 * @return void
	 */
	private function clearCurrent(string $slug, string $locale, int $version): void {
		if ($slug === '') {
			return;
		}

		$completions = $this->objects->setRegister(LiteracyCourse::REGISTER_SLUG)->setSchema(LiteracyCourse::COMPLETION_SCHEMA)
			->findAll(
				config: ['filters' => ['lessonSlug' => $slug, 'locale' => $locale, 'current' => true], 'limit' => 1000],
				_rbac: false,
				_multitenancy: false
			);
		foreach ($completions as $completion) {
			if (($completion instanceof ObjectEntity) === false) {
				continue;
			}

			$data = $completion->getObject();
			$sameLesson = (($data['lessonSlug'] ?? '') === $slug && ($data['locale'] ?? '') === $locale);
			if ($sameLesson === false || (int)($data['lessonVersion'] ?? 0) >= $version) {
				continue;
			}

			$data['current'] = false;
			(new ObjectSaver())->save(
				objectService: $this->objects,
				object: $data,
				target: new ObjectFindTarget(register: LiteracyCourse::REGISTER_SLUG, schema: LiteracyCourse::COMPLETION_SCHEMA),
				options: ['uuid' => (string)$completion->getUuid(), 'rbac' => false, 'multitenancy' => false]
			);
		}
	}//end clearCurrent()
}//end class
