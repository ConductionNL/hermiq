<?php

/**
 * Unit tests for SessionBulk.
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
 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionArchive;
use OCA\Hermiq\Service\Chat\SessionBulk;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Alice archives, restores and deletes her own conversations in one action;
 * Bob's conversation reads as missing and a failed write reads as refused.
 */
#[CoversClass(\OCA\Hermiq\Service\Chat\SessionBulk::class)]
final class SessionBulkTest extends TestCase {

	/**
	 * The archive the service works through.
	 *
	 * @var SessionArchive&MockObject
	 */
	private SessionArchive&MockObject $archive;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The service under test.
	 *
	 * @var SessionBulk
	 */
	private SessionBulk $bulk;

	/**
	 * Build the service over a mocked archive.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->archive = $this->createMock(SessionArchive::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
		$this->bulk    = new SessionBulk(archive: $this->archive, logger: $this->logger);
	}//end setUp()

	/**
	 * A conversation owned by the given user.
	 *
	 * @param string $owner The owner.
	 *
	 * @return ObjectEntity
	 */
	private static function conversation(string $owner): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('session-1');
		$entity->setObject(['userId' => $owner]);

		return $entity;
	}//end conversation()

	/**
	 * An unknown action, an empty, oversized or malformed list are refused with a reason.
	 *
	 * @return void
	 */
	public function testABadRequestIsRefusedWithAReason(): void {
		$this->assertSame('action must be one of: archive, restore, delete', $this->bulk->bulkRefusal('wipe', ['a']));
		$this->assertSame('uuids must name 1 to 100 sessions', $this->bulk->bulkRefusal('archive', []));
		$this->assertSame('uuids must name 1 to 100 sessions', $this->bulk->bulkRefusal('archive', 'a'));
		$this->assertSame('uuids must name 1 to 100 sessions', $this->bulk->bulkRefusal('archive', array_fill(0, 101, 'a')));
		$this->assertSame('uuids must be non-empty strings', $this->bulk->bulkRefusal('delete', ['a', ' ']));
		$this->assertSame('uuids must be non-empty strings', $this->bulk->bulkRefusal('delete', [7]));
		$this->assertNull($this->bulk->bulkRefusal('restore', ['a', 'b']));
	}//end testABadRequestIsRefusedWithAReason()

	/**
	 * A missing session, one whose lookup fails and someone else's all read as not found.
	 *
	 * @return void
	 */
	public function testAnotherPersonsOrMissingSessionIsNotFound(): void {
		$this->archive->method('findSession')->willReturnOnConsecutiveCalls(
			null,
			self::conversation('bob'),
			$this->throwException(new RuntimeException('down'))
		);
		$this->archive->expects($this->never())->method('purgeConversation');

		$this->assertSame('not_found', $this->bulk->bulkOne('delete', 'missing', 'alice'));
		$this->assertSame('not_found', $this->bulk->bulkOne('delete', 'session-1', 'alice'));
		$this->assertSame('not_found', $this->bulk->bulkOne('delete', 'session-1', 'alice'));
	}//end testAnotherPersonsOrMissingSessionIsNotFound()

	/**
	 * Delete purges the conversation by its uuid.
	 *
	 * @return void
	 */
	public function testDeletePurgesTheConversation(): void {
		$this->archive->method('findSession')->willReturn(self::conversation('alice'));
		$this->archive->expects($this->once())->method('purgeConversation')->with('session-1');
		$this->archive->expects($this->never())->method('setArchiveMarker');

		$this->assertSame('ok', $this->bulk->bulkOne('delete', 'session-1', 'alice'));
	}//end testDeletePurgesTheConversation()

	/**
	 * Restore clears the archive marker.
	 *
	 * @return void
	 */
	public function testRestoreClearsTheArchiveMarker(): void {
		$conversation = self::conversation('alice');
		$this->archive->method('findSession')->willReturn($conversation);
		$this->archive->expects($this->once())->method('clearArchiveMarker')->with($conversation, 'session-1')->willReturn($conversation);
		$this->archive->expects($this->never())->method('purgeConversation');

		$this->assertSame('ok', $this->bulk->bulkOne('restore', 'session-1', 'alice'));
	}//end testRestoreClearsTheArchiveMarker()

	/**
	 * Archive marks a live session with the caller, and leaves an archived one alone.
	 *
	 * @return void
	 */
	public function testArchiveMarksOnlyALiveSession(): void {
		$conversation = self::conversation('alice');
		$this->archive->method('findSession')->willReturn($conversation);
		$this->archive->method('isArchived')->willReturnOnConsecutiveCalls(false, true);
		$this->archive->expects($this->once())->method('setArchiveMarker')->with($conversation, 'alice');

		$this->assertSame('ok', $this->bulk->bulkOne('archive', 'session-1', 'alice'));
		$this->assertSame('ok', $this->bulk->bulkOne('archive', 'session-1', 'alice'));
	}//end testArchiveMarksOnlyALiveSession()

	/**
	 * A failed write is logged and reads as refused.
	 *
	 * @return void
	 */
	public function testAFailedWriteIsLoggedAndRefused(): void {
		$this->archive->method('findSession')->willReturn(self::conversation('alice'));
		$this->archive->method('purgeConversation')->willThrowException(new RuntimeException('disk full'));
		$this->logger->expects($this->once())->method('error')->with(
			'[SessionController] Bulk action failed on a session',
			['action' => 'delete', 'uuid' => 'session-1', 'error' => 'disk full']
		);

		$this->assertSame('refused', $this->bulk->bulkOne('delete', 'session-1', 'alice'));
	}//end testAFailedWriteIsLoggedAndRefused()
}//end class
