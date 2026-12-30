<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatErrorResponses;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The chat controller's JSON errors carry a short error, a message and the matching HTTP status.
 *
 * @covers \OCA\Hermiq\Controller\ChatErrorResponses
 */
final class ChatErrorResponsesTest extends TestCase {
	private ChatErrorResponses $responses;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$this->responses = new ChatErrorResponses($l10n);
	}

	public function testErrorCarriesTheGivenTextAndStatus(): void {
		$response = $this->responses->error('Boom', 'It broke', 418);

		$this->assertSame(418, $response->getStatus());
		$this->assertSame(['error' => 'Boom', 'message' => 'It broke'], $response->getData());
	}

	public function testAccessDeniedIsA403(): void {
		$response = $this->responses->accessDenied();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('Access denied', $response->getData()['error']);
		$this->assertSame('You do not have access to this conversation', $response->getData()['message']);
	}

	public function testAMissingConversationIsA400(): void {
		$response = $this->responses->missingConversation();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Missing conversationId', $response->getData()['error']);
		$this->assertSame('conversationId is required', $response->getData()['message']);
	}

	/**
	 * @return array<string, array{int, string, string}>
	 */
	public static function feedbackRefusals(): array {
		return [
			'invalid type' => [400, 'Invalid feedback type', 'type must be "positive" or "negative"'],
			'no access' => [403, 'Access denied', 'You do not have access to this conversation'],
			'message elsewhere' => [404, 'Message not found', 'Message does not belong to this conversation'],
		];
	}

	#[DataProvider('feedbackRefusals')]
	public function testFeedbackRefusalsUseTheirFixedTexts(int $status, string $error, string $message): void {
		$response = $this->responses->feedbackError($status);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['error' => $error, 'message' => $message], $response->getData());
	}

	public function testAFeedbackFailureReportsItsDetail(): void {
		$response = $this->responses->feedbackError(500, 'database is gone');

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to save feedback', 'message' => 'database is gone'], $response->getData());
	}
}
