<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Kernel\Contracts\MessageHistoryHandlerInterface;
use OCA\Hermiq\Service\Chat\SessionTurns;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * A chat session is guarded (404 unknown, 403 for a stranger) and a request and its answer are stored as two turns.
 *
 * @covers \OCA\Hermiq\Service\Chat\SessionTurns
 */
final class SessionTurnsTest extends TestCase {
	private ObjectService $objectService;

	private MessageHistoryHandlerInterface $history;

	private SessionTurns $turns;

	protected function setUp(): void {
		$this->objectService = $this->createStub(ObjectService::class);
		$this->history = $this->createMock(MessageHistoryHandlerInterface::class);
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$this->turns = new SessionTurns($this->objectService, $this->history, new ConversationParticipation(), $l10n);
	}

	private function entity(string $uuid, array $data = []): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}

	public function testAnUnknownSessionIsRefusedWithA404(): void {
		$this->objectService->method('find')->willReturn(null);

		$refusal = $this->turns->refusalFor('missing', 'alice');

		$this->assertSame(404, $refusal->getStatus());
		$this->assertSame(['error' => 'This session does not exist.', 'code' => 'not_found'], $refusal->getData());
	}

	public function testAStrangerIsRefusedWithA403(): void {
		$this->objectService->method('find')->willReturn($this->entity('s1', ['userId' => 'alice']));

		$refusal = $this->turns->refusalFor('s1', 'mallory');

		$this->assertSame(403, $refusal->getStatus());
		$this->assertSame(['error' => 'You cannot add to this session.', 'code' => 'forbidden'], $refusal->getData());
	}

	public function testTheOwnerIsNotRefused(): void {
		$this->objectService->method('find')->willReturn($this->entity('s1', ['userId' => 'alice']));

		$this->assertNull($this->turns->refusalFor('s1', 'alice'));
	}

	public function testTheRequestAndTheAnswerAreStoredAsTwoTurnsInThatOrder(): void {
		$stored = [];
		$this->history->expects($this->exactly(2))->method('storeMessage')->willReturnCallback(
			function (string $conversationId, string $role, string $content, ?string $authorId = null, ?string $authorDisplayName = null, ?string $channel = null, ?string $reasoning = null, bool $reasoningWithheld = false, array $extras = []) use (&$stored): ObjectEntity {
				$stored[] = ['conversationId' => $conversationId, 'role' => $role, 'content' => $content, 'authorId' => $authorId, 'authorDisplayName' => $authorDisplayName, 'extras' => $extras];
				return $this->entity('turn-' . count($stored));
			}
		);

		$this->turns->store(
			's1',
			['content' => 'Translate this', 'authorId' => 'alice', 'authorDisplayName' => 'Alice'],
			['content' => 'Vertaal dit', 'attachments' => ['a.mp3'], 'translation' => ['to' => 'nl']]
		);

		$this->assertSame(['user', 'assistant'], array_column($stored, 'role'));
		$this->assertSame(['s1', 's1'], array_column($stored, 'conversationId'));
		$this->assertSame(['Translate this', 'Vertaal dit'], array_column($stored, 'content'));
		$this->assertSame('alice', $stored[0]['authorId']);
		$this->assertSame('Alice', $stored[0]['authorDisplayName']);
		$this->assertSame(['attachments' => ['a.mp3'], 'translation' => ['to' => 'nl']], $stored[1]['extras']);
	}

	public function testTheTurnsAreReturnedTheWayTheChatPageReadsThem(): void {
		$this->history->method('storeMessage')->willReturnOnConsecutiveCalls($this->entity('turn-1'), $this->entity('turn-2'));

		$result = $this->turns->store(
			's1',
			['content' => 'Hello', 'authorId' => 'alice', 'authorDisplayName' => 'Alice'],
			['content' => 'Hi there', 'attachments' => []]
		);

		$this->assertSame(['id' => 'turn-1', 'role' => 'user', 'content' => 'Hello', 'attachments' => []], $result['userTurn']);
		$this->assertSame('turn-2', $result['assistantTurn']['id']);
		$this->assertSame('assistant', $result['assistantTurn']['role']);
		$this->assertSame('Hi there', $result['assistantTurn']['content']);
	}

	public function testAnAnswerWithoutATranslationStoresNull(): void {
		$extras = null;
		$this->history->method('storeMessage')->willReturnCallback(
			function (string $conversationId, string $role, string $content, ?string $authorId = null, ?string $authorDisplayName = null, ?string $channel = null, ?string $reasoning = null, bool $reasoningWithheld = false, array $extrasGiven = []) use (&$extras): ObjectEntity {
				if ($role === 'assistant') {
					$extras = $extrasGiven;
				}
				return $this->entity('t');
			}
		);

		$this->turns->store('s1', ['content' => 'q', 'authorId' => 'alice', 'authorDisplayName' => 'Alice'], ['content' => 'a', 'attachments' => []]);

		$this->assertSame(['attachments' => [], 'translation' => null], $extras);
	}
}
