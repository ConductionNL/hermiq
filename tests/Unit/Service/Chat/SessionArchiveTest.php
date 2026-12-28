<?php

/**
 * Unit tests for SessionArchive.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionArchive;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Archiving writes a marker onto the conversation, restoring clears it, and a permanent
 * delete removes feedback and turns before the conversation itself.
 *
 * @covers \OCA\Hermiq\Service\Chat\SessionArchive
 */
final class SessionArchiveTest extends TestCase {

	/**
	 * The object service the archive writes through.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The service under test.
	 *
	 * @var SessionArchive
	 */
	private SessionArchive $archive;

	/**
	 * Build the service over a mocked object service that answers its chained setters with itself.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->logger  = $this->createMock(LoggerInterface::class);
		$this->archive = new SessionArchive(objectService: $this->objects, logger: $this->logger);
	}//end setUp()

	/**
	 * A conversation entity with the given uuid and payload.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The payload.
	 *
	 * @return ObjectEntity
	 */
	private static function conversation(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end conversation()

	/**
	 * Only a non-empty deletedAt in an array of metadata counts as archived.
	 *
	 * @return void
	 */
	public function testAConversationIsArchivedOnlyWithADeletedAtMarker(): void {
		$this->assertTrue($this->archive->isArchived(self::conversation('a', ['metadata' => ['deletedAt' => '2026-12-27T10:00:00+00:00']])));
		$this->assertFalse($this->archive->isArchived(self::conversation('a', ['metadata' => ['deletedAt' => '']])));
		$this->assertFalse($this->archive->isArchived(self::conversation('a', ['metadata' => ['deletedBy' => 'alice']])));
		$this->assertFalse($this->archive->isArchived(self::conversation('a', ['metadata' => 'archived'])));
		$this->assertFalse($this->archive->isArchived(self::conversation('a', ['metadata' => null])));
		$this->assertFalse($this->archive->isArchived(self::conversation('a', [])));
	}//end testAConversationIsArchivedOnlyWithADeletedAtMarker()

	/**
	 * Archiving saves the conversation with who archived it and when, keeping its other metadata.
	 *
	 * @return void
	 */
	public function testSetArchiveMarkerSavesTheArchivingUserAndTime(): void {
		$entity = self::conversation('session-1', ['title' => 'Hello', 'metadata' => ['pinned' => true]]);

		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options): ObjectEntity {
				$this->assertSame('Hello', $object['title']);
				$this->assertTrue($object['metadata']['pinned']);
				$this->assertSame('alice', $object['metadata']['deletedBy']);
				$this->assertNotFalse(strtotime((string) $object['metadata']['deletedAt']));
				$this->assertSame('session-1', $options->uuid);
				$this->assertSame('hermiq', $options->target->register);
				$this->assertSame('agentsession', $options->target->schema);

				return new ObjectEntity();
			}
		);

		$this->archive->setArchiveMarker($entity, 'alice');
	}//end testSetArchiveMarkerSavesTheArchivingUserAndTime()

	/**
	 * A failed save is not swallowed: the caller must see that no marker was written.
	 *
	 * @return void
	 */
	public function testSetArchiveMarkerLetsASaveFailureThrough(): void {
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('down'));

		$this->expectException(RuntimeException::class);
		$this->archive->setArchiveMarker(self::conversation('session-1', []), 'alice');
	}//end testSetArchiveMarkerLetsASaveFailureThrough()

	/**
	 * Restoring removes the marker and keeps the rest of the metadata.
	 *
	 * @return void
	 */
	public function testClearArchiveMarkerKeepsOtherMetadata(): void {
		$entity = self::conversation(
			'session-1',
			['metadata' => ['deletedAt' => 'x', 'deletedBy' => 'alice', 'pinned' => true]]
		);

		$saved = new ObjectEntity();
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use ($saved): ObjectEntity {
				$this->assertSame(['pinned' => true], $object['metadata']);
				$this->assertSame('session-1', $options->uuid);

				return $saved;
			}
		);

		$this->assertSame($saved, $this->archive->clearArchiveMarker($entity, 'session-1'));
	}//end testClearArchiveMarkerKeepsOtherMetadata()

	/**
	 * When the marker was all the metadata held, the metadata is saved as null, not as an empty list.
	 *
	 * @return void
	 */
	public function testClearArchiveMarkerNullsEmptyMetadata(): void {
		$entity = self::conversation('session-1', ['metadata' => ['deletedAt' => 'x', 'deletedBy' => 'alice']]);

		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object): ObjectEntity {
				$this->assertArrayHasKey('metadata', $object);
				$this->assertNull($object['metadata']);

				return new ObjectEntity();
			}
		);

		$this->archive->clearArchiveMarker($entity, 'session-1');
	}//end testClearArchiveMarkerNullsEmptyMetadata()

	/**
	 * The confirmation is a 200 with the body as given and an info log line carrying the uuid.
	 *
	 * @return void
	 */
	public function testArchivedResponseConfirmsAndLogs(): void {
		$this->logger->expects($this->once())->method('info')->with(
			'[SessionController] Conversation archived (soft deleted)',
			$this->callback(static fn (array $context): bool => $context['uuid'] === 'session-1')
		);

		$response = $this->archive->archivedResponse('session-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(
			['message' => 'Conversation archived successfully', 'uuid' => 'session-1', 'archived' => true],
			$response->getData()
		);
	}//end testArchivedResponseConfirmsAndLogs()

	/**
	 * Feedback is found by conversationId and the turns by sessionId, and each match is deleted.
	 *
	 * @return void
	 */
	public function testDeleteRelatedObjectsFiltersEachSchemaByItsOwnParentKey(): void {
		$filters = [];
		$this->objects->method('findAll')->willReturnCallback(
			function (array $config) use (&$filters): array {
				$filters[] = $config;

				return [self::conversation('child-1', []), 'not an entity', self::conversation('child-2', [])];
			}
		);

		$deleted = [];
		$this->objects->method('deleteObject')->willReturnCallback(
			function (ObjectDeletion $deletion) use (&$deleted): bool {
				$deleted[] = [$deletion->uuid, $deletion->target->schema];

				return true;
			}
		);

		$this->archive->deleteRelatedObjects('feedback', 'conv-1');
		$this->archive->deleteRelatedObjects('agentsessionturn', 'conv-1');

		$this->assertSame(['conversationId' => 'conv-1'], $filters[0]['filters']);
		$this->assertSame(['sessionId' => 'conv-1'], $filters[1]['filters']);
		$this->assertSame(1000, $filters[0]['limit']);
		$this->assertSame(
			[['child-1', 'feedback'], ['child-2', 'feedback'], ['child-1', 'agentsessionturn'], ['child-2', 'agentsessionturn']],
			$deleted
		);
	}//end testDeleteRelatedObjectsFiltersEachSchemaByItsOwnParentKey()

	/**
	 * A permanent delete removes feedback, then turns, then the conversation, and says so.
	 *
	 * @return void
	 */
	public function testPurgeConversationDeletesChildrenBeforeTheConversation(): void {
		$this->objects->method('findAll')->willReturnCallback(
			static fn (array $config): array => [self::conversation('child-' . array_key_first($config['filters']), [])]
		);

		$order = [];
		$this->objects->method('deleteObject')->willReturnCallback(
			function (ObjectDeletion $deletion) use (&$order): bool {
				$order[] = $deletion->target->schema . ':' . $deletion->uuid;

				return true;
			}
		);

		$response = $this->archive->purgeConversation('conv-1');

		$this->assertSame(
			['feedback:child-conversationId', 'agentsessionturn:child-sessionId', 'agentsession:conv-1'],
			$order
		);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['message' => 'Conversation permanently deleted', 'uuid' => 'conv-1'], $response->getData());
	}//end testPurgeConversationDeletesChildrenBeforeTheConversation()

	/**
	 * When a child cannot be deleted the conversation is left in place and the failure is raised.
	 *
	 * @return void
	 */
	public function testPurgeConversationKeepsTheConversationWhenAChildFails(): void {
		$this->objects->method('findAll')->willReturn([self::conversation('child-1', [])]);
		$this->objects->expects($this->once())->method('deleteObject')->willThrowException(new RuntimeException('denied'));

		$this->expectException(RuntimeException::class);
		$this->archive->purgeConversation('conv-1');
	}//end testPurgeConversationKeepsTheConversationWhenAChildFails()

	/**
	 * The message count is the paginated total, as an integer, and 0 when there is none.
	 *
	 * @return void
	 */
	public function testCountMessagesReadsThePaginatedTotal(): void {
		$this->objects->expects($this->exactly(2))->method('searchObjectsPaginated')->willReturnOnConsecutiveCalls(
			['total' => '7', 'results' => []],
			[]
		);

		$this->assertSame(7, $this->archive->countMessages('conv-1'));
		$this->assertSame(0, $this->archive->countMessages('conv-2'));
	}//end testCountMessagesReadsThePaginatedTotal()

	/**
	 * A found session is returned, and an id OpenRegister does not know reads as none.
	 *
	 * @return void
	 */
	public function testFindSessionAnswersNullForAnUnknownSession(): void {
		$entity = self::conversation('session-1', []);
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$entity,
			$this->throwException(new DoesNotExistException('gone')),
			null
		);

		$this->assertSame($entity, $this->archive->findSession('session-1'));
		$this->assertNull($this->archive->findSession('missing'));
		$this->assertNull($this->archive->findSession('null-answer'));
	}//end testFindSessionAnswersNullForAnUnknownSession()

	/**
	 * Reading past the caller's rights answers null for any failure, not an error.
	 *
	 * @return void
	 */
	public function testFindUncheckedAnswersNullWhenTheReadFails(): void {
		$entity = self::conversation('session-1', []);
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$entity,
			$this->throwException(new RuntimeException('down'))
		);

		$this->assertSame($entity, $this->archive->findUnchecked('session-1'));
		$this->assertNull($this->archive->findUnchecked('session-1'));
	}//end testFindUncheckedAnswersNullWhenTheReadFails()
}//end class
