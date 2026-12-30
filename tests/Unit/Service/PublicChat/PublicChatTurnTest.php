<?php

/**
 * A public chat turn is answered as a body and an HTTP status.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\PublicChat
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
 * @spec openspec/specs/public-chat-channel/spec.md#requirement-the-public-endpoint-is-limited-and-origin-bound-req-pubchat-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\PublicAnswer;
use OCA\Hermiq\Service\PublicChat\PublicChatRefusedException;
use OCA\Hermiq\Service\PublicChat\PublicChatService;
use OCA\Hermiq\Service\PublicChat\PublicChatTurn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The answer, a refusal with its own status, and a broken turn each give the
 * body and status the public endpoint returns.
 */
#[CoversClass(PublicChatTurn::class)]
#[UsesClass(PublicAnswer::class)]
#[UsesClass(PublicChatRefusedException::class)]
final class PublicChatTurnTest extends TestCase {

	/**
	 * The service that runs the turn.
	 *
	 * @var PublicChatService&MockObject
	 */
	private PublicChatService $chat;

	/**
	 * The logger that records a failed turn.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the turn under test over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->chat   = $this->createMock(type: PublicChatService::class);
		$this->logger = $this->createMock(type: LoggerInterface::class);
	}//end setUp()

	/**
	 * A turn that is answered returns the answer with status 200.
	 *
	 * @return void
	 */
	public function testAnsweredTurnReturnsTheAnswerWithStatus200(): void {
		$answer = new PublicAnswer(answer: 'Hello', sources: [], conversationToken: 'token-1', disclosure: 'AI answer');
		$this->chat->expects($this->once())
			->method('answer')
			->with(
				['id' => 'channel-1'],
				'What are your hours?',
				'nl',
				null,
				'token-0'
			)
			->willReturn($answer);

		$turn = new PublicChatTurn(chat: $this->chat, logger: $this->logger);

		self::assertSame(
			expected: [$answer->toArray(), 200],
			actual: $turn->run(channel: ['id' => 'channel-1'], question: 'What are your hours?', locale: 'nl', conversationToken: 'token-0')
		);
	}//end testAnsweredTurnReturnsTheAnswerWithStatus200()

	/**
	 * A refusal keeps its own status, and a stopped channel is reported unavailable.
	 *
	 * @return void
	 */
	public function testRefusalKeepsItsStatusAndSaysWhetherTheChannelIsStopped(): void {
		$this->chat->method('answer')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new PublicChatRefusedException(message: PublicChatRefusedException::LIMIT_REACHED, status: 429)),
			$this->throwException(exception: new PublicChatRefusedException(message: 'Question is empty.', status: 400))
		);
		$turn = new PublicChatTurn(chat: $this->chat, logger: $this->logger);

		self::assertSame(
			expected: [['message' => PublicChatRefusedException::LIMIT_REACHED, 'available' => false], 429],
			actual: $turn->run(channel: [], question: 'q', locale: 'en', conversationToken: null)
		);
		self::assertSame(
			expected: [['message' => 'Question is empty.', 'available' => true], 400],
			actual: $turn->run(channel: [], question: '', locale: 'en', conversationToken: null)
		);
	}//end testRefusalKeepsItsStatusAndSaysWhetherTheChannelIsStopped()

	/**
	 * A turn that breaks is logged and answered as unavailable with status 503.
	 *
	 * @return void
	 */
	public function testBrokenTurnIsLoggedAndAnsweredAsUnavailable(): void {
		$this->chat->method('answer')->willThrowException(new RuntimeException('engine down'));
		$this->logger->expects($this->once())
			->method('error')
			->with(
				$this->stringContains(string: 'A public chat turn failed'),
				$this->callback(callback: static fn (array $context): bool => ($context['error'] ?? null) === 'engine down')
			);
		$turn = new PublicChatTurn(chat: $this->chat, logger: $this->logger);

		self::assertSame(
			expected: [['message' => PublicChatRefusedException::NOT_AVAILABLE, 'available' => false], 503],
			actual: $turn->run(channel: [], question: 'q', locale: 'en', conversationToken: null)
		);
	}//end testBrokenTurnIsLoggedAndAnsweredAsUnavailable()
}//end class
