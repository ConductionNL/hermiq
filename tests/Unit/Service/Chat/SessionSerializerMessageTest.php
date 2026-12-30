<?php

/**
 * SessionSerializer: how a stored turn is answered, who counts as owner and the provenance sentences.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use DateTime;
use OCA\Hermiq\Kernel\Contracts\AnswerProvenanceWriterInterface;
use OCA\Hermiq\Service\Chat\SessionSerializer;
use OCA\Hermiq\Service\Chat\SessionSubject;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionSerializer::class)]
class SessionSerializerMessageTest extends TestCase {

	private function serializer(?AnswerProvenanceWriterInterface $writer = null): SessionSerializer {
		return new SessionSerializer(
			participation: $this->createMock(ConversationParticipation::class),
			subject: $this->createMock(SessionSubject::class),
			provenanceWriter: $writer
		);
	}

	/**
	 * @param array<string, mixed> $data The stored turn.
	 */
	private static function message(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('m-1');
		$entity->setObject($data);

		return $entity;
	}

	public function testATurnIsAnsweredWithItsStoredFields(): void {
		$answer = $this->serializer()->serializeMessage(message: self::message([
			'sessionId' => 's-1',
			'role' => 'user',
			'content' => 'Hello',
			'sources' => [['title' => 'A']],
			'authorId' => 'sanne',
			'authorDisplayName' => 'Sanne',
			'channel' => 'talk',
			'attachments' => [['id' => 'f-1']],
			'reasoning' => 'because',
			'retrievalScope' => ['agent'],
		]));

		self::assertSame('m-1', $answer['id']);
		self::assertSame('m-1', $answer['uuid']);
		self::assertSame('s-1', $answer['sessionId']);
		self::assertSame('user', $answer['role']);
		self::assertSame('Hello', $answer['content']);
		self::assertSame([['title' => 'A']], $answer['sources']);
		self::assertSame('sanne', $answer['authorId']);
		self::assertSame('Sanne', $answer['authorDisplayName']);
		self::assertSame('talk', $answer['channel']);
		self::assertSame([['id' => 'f-1']], $answer['attachments']);
		self::assertSame('because', $answer['reasoning']);
		self::assertSame(['agent'], $answer['retrievalScope']);
	}

	public function testTheSessionIdIsAnsweredUnderBothKeys(): void {
		$answer = $this->serializer()->serializeMessage(message: self::message(['sessionId' => 's-2']));

		self::assertSame('s-2', $answer['sessionId']);
		self::assertSame('s-2', $answer['conversationId']);
	}

	public function testATurnStoredBeforeTheRenameStillReadsItsConversationId(): void {
		$answer = $this->serializer()->serializeMessage(message: self::message(['conversationId' => 'old-1']));

		self::assertSame('old-1', $answer['sessionId']);
		self::assertSame('old-1', $answer['conversationId']);
	}

	public function testANewSessionIdWinsOverTheOldField(): void {
		$answer = $this->serializer()->serializeMessage(message: self::message(['sessionId' => 'new', 'conversationId' => 'old']));

		self::assertSame('new', $answer['sessionId']);
	}

	public function testAnEmptyTurnAnswersNullsAndEmptyLists(): void {
		$answer = $this->serializer()->serializeMessage(message: self::message([]));

		self::assertNull($answer['sessionId']);
		self::assertNull($answer['role']);
		self::assertNull($answer['content']);
		self::assertSame([], $answer['sources']);
		self::assertSame([], $answer['attachments']);
		self::assertNull($answer['authorId']);
		self::assertNull($answer['channel']);
		self::assertNull($answer['provenance']);
		self::assertSame([], $answer['provenanceAccount']);
		self::assertFalse($answer['reasoningWithheld']);
		self::assertFalse($answer['fromCache']);
	}

	public function testTheReasoningIsWithheldOnlyWhenTheFlagIsExactlyTrue(): void {
		self::assertTrue($this->serializer()->serializeMessage(message: self::message(['reasoningWithheld' => true]))['reasoningWithheld']);
		self::assertFalse($this->serializer()->serializeMessage(message: self::message(['reasoningWithheld' => 'yes']))['reasoningWithheld']);
	}

	public function testAnAnswerCacheEntryMarksTheAnswerAsFromCache(): void {
		$cached = $this->serializer()->serializeMessage(message: self::message(['answerCache' => ['entryId' => 'e-1']]));
		$blank = $this->serializer()->serializeMessage(message: self::message(['answerCache' => ['entryId' => '']]));

		self::assertTrue($cached['fromCache']);
		self::assertFalse($blank['fromCache']);
	}

	public function testTheCreatedTimeIsAnsweredInIso8601(): void {
		$entity = self::message(['content' => 'x']);
		$entity->setCreated(new DateTime('2026-12-27T10:00:00+00:00'));

		self::assertSame('2026-12-27T10:00:00+00:00', $this->serializer()->serializeMessage(message: $entity)['created']);
	}

	public function testTheProvenanceSentencesComeFromTheWriter(): void {
		$writer = $this->createMock(AnswerProvenanceWriterInterface::class);
		$writer->expects(self::once())->method('sentences')->with(['agent' => 'a-1'])->willReturn(['It used your agent.']);

		$answer = $this->serializer($writer)->serializeMessage(message: self::message(['provenance' => ['agent' => 'a-1']]));

		self::assertSame(['agent' => 'a-1'], $answer['provenance']);
		self::assertSame(['It used your agent.'], $answer['provenanceAccount']);
	}

	public function testWithoutAWriterThereAreNoProvenanceSentences(): void {
		self::assertSame([], $this->serializer()->provenanceAccount(record: ['agent' => 'a-1']));
	}

	public function testAnotherUsersSessionMakesYouAParticipant(): void {
		$serializer = $this->serializer();

		self::assertSame('participant', $serializer->roleOf(data: ['userId' => 'sanne'], userId: 'joris'));
		self::assertSame('owner', $serializer->roleOf(data: ['userId' => 'sanne'], userId: 'sanne'));
	}

	public function testWithoutAUserTheRoleIsOwner(): void {
		self::assertSame('owner', $this->serializer()->roleOf(data: ['userId' => 'sanne'], userId: ''));
	}
}
