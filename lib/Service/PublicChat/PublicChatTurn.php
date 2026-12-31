<?php

/**
 * Hermiq PublicChatTurn
 *
 * One public chat turn as the visitor sees it: the answer, a refusal they may
 * read, or "not available" when the turn broke. A failed turn is logged and
 * never shows its cause to the visitor.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\PublicChat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/public-chat-channel/spec.md#requirement-the-public-endpoint-is-limited-and-origin-bound-req-pubchat-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\PublicChat;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs a public chat turn and answers it as a body and an HTTP status.
 *
 * @spec openspec/specs/public-chat-channel/spec.md#requirement-the-public-endpoint-is-limited-and-origin-bound-req-pubchat-003
 */
class PublicChatTurn {

	/**
	 * Constructor.
	 *
	 * @param PublicChatService $chat   Runs the turn.
	 * @param LoggerInterface   $logger Records a failed turn.
	 *
	 * @spec openspec/specs/public-chat-channel/spec.md#requirement-the-public-endpoint-is-limited-and-origin-bound-req-pubchat-003
	 */
	public function __construct(
		private readonly PublicChatService $chat,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer a visitor's question on a channel.
	 *
	 * @param array<string, mixed> $channel           The channel.
	 * @param string               $question          The visitor's question.
	 * @param string               $locale            The visitor's locale.
	 * @param string|null          $conversationToken The visit to continue, null for a new one.
	 *
	 * @return array{0: array<string, mixed>, 1: int} The body and its HTTP status: 200 with the answer,
	 *                                                the refusal's own status, or 503 when the turn broke.
	 *
	 * @spec openspec/specs/public-chat-channel/spec.md#requirement-a-visitor-chats-without-signing-in-and-gets-answers-only-from-public-content-req-pubchat-002
	 */
	public function run(array $channel, string $question, string $locale, ?string $conversationToken): array {
		try {
			$answer = $this->chat->answer(
				channel: $channel,
				question: $question,
				locale: $locale,
				sourceScope: null,
				conversationToken: $conversationToken
			);
			return [$answer->toArray(), 200];
		} catch (PublicChatRefusedException $e) {
			return [['message' => $e->getMessage(), 'available' => ($e->isUnavailable() === false)], $e->getStatus()];
		} catch (Throwable $e) {
			$this->logger->error(
				message: '[PublicChatController] A public chat turn failed',
				context: ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]
			);
			return [['message' => PublicChatRefusedException::NOT_AVAILABLE, 'available' => false], 503];
		}
	}//end run()
}//end class
