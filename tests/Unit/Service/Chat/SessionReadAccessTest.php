<?php

/**
 * Unit tests for SessionReadAccess.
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
 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use DateTime;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\Chat\SessionArchive;
use OCA\Hermiq\Service\Chat\SessionReadAccess;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Alice lists the sessions she owns or takes part in, newest first; Bob reads
 * Alice's session through a share and Carol, who has no share, is refused.
 */
#[UsesClass(\OCA\Hermiq\Service\Talk\ConversationParticipation::class)]
#[CoversClass(SessionReadAccess::class)]
#[UsesClass(\OCA\Hermiq\Service\Talk\ConversationParticipation::class)]
final class SessionReadAccessTest extends TestCase {

	/**
	 * The object service the sessions come from.
	 *
	 * @var ObjectService&Stub
	 */
	private ObjectService&Stub $objectService;

	/**
	 * The archive that finds a session without the permission check.
	 *
	 * @var SessionArchive&Stub
	 */
	private SessionArchive&Stub $archive;

	/**
	 * Set up the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createStub(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->archive = $this->createStub(SessionArchive::class);
	}//end setUp()

	/**
	 * A session stub.
	 *
	 * @param string              $uuid    The uuid.
	 * @param array<string,mixed> $data    The object payload.
	 * @param int                 $updated The update timestamp.
	 *
	 * @return ObjectEntity
	 */
	private function session(string $uuid, array $data, int $updated = 0): ObjectEntity {
		$session = new ObjectEntity();
		$session->setUuid($uuid);
		$session->setObject($data);
		$session->setUpdated((new DateTime())->setTimestamp($updated));

		return $session;
	}//end session()

	/**
	 * The access under test.
	 *
	 * @param SessionShareServiceInterface|null $shares The shares, or none.
	 *
	 * @return SessionReadAccess
	 */
	private function access(?SessionShareServiceInterface $shares = null): SessionReadAccess {
		return new SessionReadAccess(
			objectService: $this->objectService,
			participation: new ConversationParticipation(),
			archive: $this->archive,
			shares: $shares
		);
	}//end access()

	/**
	 * Owned and participated sessions are merged once each, newest first, and a
	 * wider match the user may not read is dropped.
	 *
	 * @return void
	 */
	public function testListReadableMergesOwnedAndParticipatedNewestFirst(): void {
		$owned = $this->session('s-owned', ['userId' => 'alice'], 100);
		$joined = $this->session('s-joined', ['userId' => 'bob', 'participants' => ['alice']], 300);
		$foreign = $this->session('s-foreign', ['userId' => 'bob'], 500);

		$this->objectService->method('findAll')->willReturnCallback(
			static function (array $config) use ($owned, $joined, $foreign): array {
				if (isset($config['filters']['userId']) === true) {
					return [$owned, $foreign];
				}

				return [$joined, $owned];
			}
		);

		$uuids = array_map(
			static fn (ObjectEntity $s): string => (string) $s->getUuid(),
			$this->access()->listReadable(userId: 'alice')
		);

		$this->assertSame(['s-joined', 's-owned'], $uuids);
	}//end testListReadableMergesOwnedAndParticipatedNewestFirst()

	/**
	 * Without a share service every caller takes the owner path.
	 *
	 * @return void
	 */
	public function testWithoutSharesEveryoneTakesTheOwnerPath(): void {
		$archive = $this->createMock(SessionArchive::class);
		$archive->expects($this->never())->method('findUnchecked');
		$this->archive = $archive;

		$this->assertSame(['owner', null], $this->access()->readThroughShare(uuid: 's1', userId: 'carol'));
	}//end testWithoutSharesEveryoneTakesTheOwnerPath()

	/**
	 * An unreadable session and the owner both take the owner path.
	 *
	 * @return void
	 */
	public function testMissingSessionAndOwnerTakeTheOwnerPath(): void {
		$shares = $this->createStub(SessionShareServiceInterface::class);
		$this->archive->method('findUnchecked')->willReturnOnConsecutiveCalls(
			null,
			$this->session('s1', ['userId' => 'alice'])
		);

		$this->assertSame(['owner', null], $this->access($shares)->readThroughShare(uuid: 's1', userId: 'alice'));
		$this->assertSame(['owner', null], $this->access($shares)->readThroughShare(uuid: 's1', userId: 'alice'));
	}//end testMissingSessionAndOwnerTakeTheOwnerPath()

	/**
	 * A share recipient reads the session; anyone else is refused.
	 *
	 * @return void
	 */
	public function testRecipientReadsAndOthersAreRefused(): void {
		$session = $this->session('s1', ['userId' => 'alice']);
		$this->archive->method('findUnchecked')->willReturn($session);
		$shares = $this->createStub(SessionShareServiceInterface::class);
		$shares->method('shareFor')->willReturnCallback(
			static fn (array $sessionData, string $uid): ?array => $uid === 'bob' ? ['uid' => 'bob'] : null
		);

		$this->assertSame(['recipient', $session], $this->access($shares)->readThroughShare(uuid: 's1', userId: 'bob'));
		$this->assertSame(['refused', null], $this->access($shares)->readThroughShare(uuid: 's1', userId: 'carol'));
	}//end testRecipientReadsAndOthersAreRefused()
}//end class
