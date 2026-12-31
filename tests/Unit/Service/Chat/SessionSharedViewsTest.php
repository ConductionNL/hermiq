<?php

/**
 * Unit tests for SessionSharedViews.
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
 * @spec openspec/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Service\Chat\SessionArchive;
use OCA\Hermiq\Service\Chat\SessionReadAccess;
use OCA\Hermiq\Service\Chat\SessionResponses;
use OCA\Hermiq\Service\Chat\SessionSerializer;
use OCA\Hermiq\Service\Chat\SessionSharedViews;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * A share recipient reads a shared session and lists the sessions shared with
 * them; a caller with no share is refused, and the owner falls through.
 */
#[CoversClass(SessionSharedViews::class)]
#[UsesClass(ConversationParticipation::class)]
#[UsesClass(SessionResponses::class)]
final class SessionSharedViewsTest extends TestCase {

	/**
	 * The read access that decides how the caller reads.
	 *
	 * @var SessionReadAccess&Stub
	 */
	private SessionReadAccess&Stub $readAccess;

	/**
	 * The serializer of a shared session.
	 *
	 * @var SessionSerializer&Stub
	 */
	private SessionSerializer&Stub $serializer;

	/**
	 * The archive state and message counts.
	 *
	 * @var SessionArchive&Stub
	 */
	private SessionArchive&Stub $archive;

	/**
	 * Set up the stubs.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->readAccess = $this->createStub(SessionReadAccess::class);
		$this->serializer = $this->createStub(SessionSerializer::class);
		$this->archive    = $this->createStub(SessionArchive::class);
		$this->serializer->method('serializeSharedConversation')->willReturnCallback(
			static fn (ObjectEntity $conversation, string $userId): array => ['uuid' => $conversation->getUuid(), 'for' => $userId]
		);
	}//end setUp()

	/**
	 * The views under test.
	 *
	 * @param SessionShareServiceInterface|null $shares The shares, or none.
	 *
	 * @return SessionSharedViews
	 */
	private function views(?SessionShareServiceInterface $shares = null): SessionSharedViews {
		return new SessionSharedViews(
			readAccess: $this->readAccess,
			serializer: $this->serializer,
			responses: new SessionResponses(),
			archive: $this->archive,
			participation: new ConversationParticipation(),
			shares: $shares
		);
	}//end views()

	/**
	 * A session entity.
	 *
	 * @param string              $uuid The uuid.
	 * @param array<string,mixed> $data The object payload.
	 *
	 * @return ObjectEntity
	 */
	private function session(string $uuid, array $data=[]): ObjectEntity {
		$session = new ObjectEntity();
		$session->setUuid($uuid);
		$session->setObject($data);

		return $session;
	}//end session()

	/**
	 * A caller the share check refuses gets the 404 answer.
	 *
	 * @return void
	 */
	public function testARefusedCallerGetsNotFound(): void {
		$this->readAccess->method('readThroughShare')->willReturn(['refused', null]);

		$response = $this->views()->show(uuid: 's-1', userId: 'carol');

		self::assertNotNull(actual: $response);
		self::assertSame(expected: 404, actual: $response->getStatus());
	}//end testARefusedCallerGetsNotFound()

	/**
	 * A share recipient gets the shared view with the message count.
	 *
	 * @return void
	 */
	public function testARecipientGetsTheSharedViewWithItsMessageCount(): void {
		$this->readAccess->method('readThroughShare')->willReturn(['recipient', $this->session(uuid: 's-1')]);
		$this->archive->method('countMessages')->willReturn(7);

		$response = $this->views()->show(uuid: 's-1', userId: 'bob');

		self::assertNotNull(actual: $response);
		self::assertSame(expected: 200, actual: $response->getStatus());
		self::assertSame(expected: ['uuid' => 's-1', 'for' => 'bob', 'messageCount' => 7], actual: $response->getData());
	}//end testARecipientGetsTheSharedViewWithItsMessageCount()

	/**
	 * The owner, who reads without a share, falls through to the owner path.
	 *
	 * @return void
	 */
	public function testTheOwnerFallsThrough(): void {
		$this->readAccess->method('readThroughShare')->willReturn(['owner', null]);

		self::assertNull(actual: $this->views()->show(uuid: 's-1', userId: 'alice'));
	}//end testTheOwnerFallsThrough()

	/**
	 * A caller who is not a recipient falls through even when a session came back with the answer.
	 *
	 * @return void
	 */
	public function testANonRecipientFallsThroughEvenWithASession(): void {
		$this->readAccess->method('readThroughShare')->willReturn(['owner', $this->session(uuid: 's-1')]);

		self::assertNull(actual: $this->views()->show(uuid: 's-1', userId: 'alice'));
	}//end testANonRecipientFallsThroughEvenWithASession()

	/**
	 * The shared list leaves out archived sessions and sessions the caller takes part in, and pages the rest.
	 *
	 * @return void
	 */
	public function testTheSharedListSkipsArchivedAndParticipatedSessionsAndPages(): void {
		$archived    = $this->session(uuid: 'archived');
		$taking      = $this->session(uuid: 'taking', data: ['participants' => ['bob']]);
		$first       = $this->session(uuid: 'first');
		$second      = $this->session(uuid: 'second');
		$third       = $this->session(uuid: 'third');
		$shares      = $this->createStub(SessionShareServiceInterface::class);
		$shares->method('sharedWith')->willReturn([$archived, $taking, $first, $second, $third]);
		$this->archive->method('isArchived')->willReturnCallback(
			static fn (ObjectEntity $conversation): bool => $conversation->getUuid() === 'archived'
		);

		$response = $this->views(shares: $shares)->index(userId: 'bob', limit: 1, offset: 1);
		$data     = $response->getData();

		self::assertSame(expected: 3, actual: $data['total']);
		self::assertSame(expected: [['uuid' => 'second', 'for' => 'bob']], actual: $data['results']);
		self::assertSame(expected: 1, actual: $data['limit']);
		self::assertSame(expected: 1, actual: $data['offset']);
	}//end testTheSharedListSkipsArchivedAndParticipatedSessionsAndPages()

	/**
	 * Without a share service the list is empty.
	 *
	 * @return void
	 */
	public function testWithoutAShareServiceTheListIsEmpty(): void {
		$data = $this->views()->index(userId: 'bob', limit: 10, offset: 0)->getData();

		self::assertSame(expected: 0, actual: $data['total']);
		self::assertSame(expected: [], actual: $data['results']);
	}//end testWithoutAShareServiceTheListIsEmpty()
}//end class
