<?php

/**
 * SessionLinks: the lookups that fail and an object without a name field.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/session-entity-links/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\Chat\SessionLinks::class)]
final class SessionLinksCoverageTest extends TestCase {

	/**
	 * An object entity.
	 *
	 * @param string               $uuid    Its uuid.
	 * @param array<string, mixed> $payload Its payload.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		$entity->setRegister('docudesk');
		$entity->setSchema('letter');

		return $entity;
	}

	/**
	 * The service.
	 *
	 * @param ObjectService $objects The object service.
	 * @param IRootFolder   $root    The file tree.
	 *
	 * @return SessionLinks
	 */
	private function service(ObjectService $objects, IRootFolder $root): SessionLinks {
		return new SessionLinks($objects, $root, new NullLogger());
	}

	/**
	 * A file tree where alice can read file 7 as `a.txt`.
	 *
	 * @return IRootFolder
	 */
	private function tree(): IRootFolder {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('a.txt');
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->willReturn($file);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($folder);
		return $root;
	}

	public function testATurnInASessionThatIsGoneRecordsNothing(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');

		self::assertSame([], $this->service($objects, $this->tree())->recordTurn(sessionUuid: 's-gone', context: ['fileId' => '7'], userId: 'alice'));
	}

	public function testNoUserOrNoFileIdGivesNoFileLinkWithoutReadingTheTree(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->never())->method('getUserFolder');
		$service = $this->service($this->createMock(ObjectService::class), $root);

		self::assertSame([], $service->fromContext(context: ['fileId' => '7'], userId: ''));
		self::assertSame([], $service->fromContext(context: ['fileId' => '0'], userId: 'alice'));
	}

	public function testAFileTreeThatThrowsGivesNoFileLink(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willThrowException(new RuntimeException('no folder'));

		self::assertSame([], $this->service($this->createMock(ObjectService::class), $root)->fromContext(context: ['fileId' => '7'], userId: 'alice'));
	}

	public function testAnObjectLookupThatThrowsGivesNoObjectLink(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willThrowException(new RuntimeException('denied'));

		self::assertSame([], $this->service($objects, $this->tree())->fromContext(context: ['objectUuid' => 'o-1'], userId: 'alice'));
	}

	public function testAnObjectWithoutANameIsLabelledWithItsSchema(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn(self::entity(uuid: 'o-1', payload: ['amount' => 12]));

		self::assertSame(
			[['type' => 'object', 'id' => 'o-1', 'schema' => 'docudesk/letter', 'label' => 'letter']],
			$this->service($objects, $this->tree())->fromContext(context: ['objectUuid' => 'o-1', 'register' => 'docudesk'], userId: 'alice')
		);
	}
}
