<?php

/**
 * TalkRoomRecorder tests (talk-agent-sessions): what happens to a session
 * after a created room was reported as not recorded.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Service\Talk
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
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-creating-a-chat-session-creates-and-owns-its-talk-room
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Talk;

use OCA\Hermiq\Service\Talk\TalkRoomRecorder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The failure path of recording a room on its session.
 */
#[CoversClass(\OCA\Hermiq\Service\Talk\TalkRoomRecorder::class)]
class TalkRoomRecorderTest extends TestCase {

	/**
	 * The object service the recorder reads through.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * Build the recorder over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
	}//end setUp()

	/**
	 * A session as it was in hand.
	 *
	 * @return ObjectEntity
	 */
	private function session(): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('session-uuid');
		$entity->setObject(['title' => 'A session']);

		return $entity;
	}//end session()

	/**
	 * A failed record answers with the stored session, not the copy in hand.
	 *
	 * @return void
	 */
	public function testAfterFailureAnswersTheStoredSession(): void {
		$stored = $this->session();
		$this->objects->method('find')->willReturn($stored);
		$recorder = new TalkRoomRecorder(objectService: $this->objects, logger: $this->createMock(LoggerInterface::class));

		$answer = $recorder->afterFailure(conversation: $this->session(), error: new RuntimeException('listener failed'));

		$this->assertSame($stored, $answer);
	}//end testAfterFailureAnswersTheStoredSession()

	/**
	 * When the session cannot be read either, the copy in hand is returned and the failure is logged.
	 *
	 * @return void
	 */
	public function testAfterFailureFallsBackToTheCopyInHand(): void {
		$inHand = $this->session();
		$this->objects->method('find')->willThrowException(new RuntimeException('gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$recorder = new TalkRoomRecorder(objectService: $this->objects, logger: $logger);

		$answer = $recorder->afterFailure(conversation: $inHand, error: new RuntimeException('listener failed'));

		$this->assertSame($inHand, $answer);
	}//end testAfterFailureFallsBackToTheCopyInHand()
}//end class
