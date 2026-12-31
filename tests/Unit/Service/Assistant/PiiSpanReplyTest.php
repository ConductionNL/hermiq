<?php

/**
 * Unit tests for PiiSpanReply.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Assistant
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-4
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Assistant;

use Exception;
use OCA\Hermiq\Service\Assistant\PiiSpanReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The detector's reply becomes a list of valid spans, or fails loud.
 */
#[CoversClass(PiiSpanReply::class)]
final class PiiSpanReplyTest extends TestCase {

	/**
	 * A fenced reply is unwrapped, malformed spans are dropped and confidence defaults to medium.
	 *
	 * @return void
	 */
	public function testParseKeepsValidSpansOnly(): void {
		$reply = "```json\n" . json_encode(
			[
				'spans' => [
					['start' => 0, 'end' => 5, 'category' => 'person', 'confidence' => 'high'],
					['start' => 10, 'end' => 19, 'category' => 'bsn'],
					['start' => '3', 'end' => 4, 'category' => 'person'],
					['start' => 1, 'end' => 2],
					'not a span',
				],
			]
		) . "\n```";

		$this->assertSame(
			[
				['start' => 0, 'end' => 5, 'category' => 'person', 'confidence' => 'high'],
				['start' => 10, 'end' => 19, 'category' => 'bsn', 'confidence' => 'medium'],
			],
			(new PiiSpanReply())->parse(reply: $reply)
		);
	}//end testParseKeepsValidSpansOnly()

	/**
	 * An empty span list is a valid answer.
	 *
	 * @return void
	 */
	public function testParseAcceptsNoSpans(): void {
		$this->assertSame([], (new PiiSpanReply())->parse(reply: '{"spans":[]}'));
	}//end testParseAcceptsNoSpans()

	/**
	 * Replies that are not the expected shape.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function malformedReplies(): array {
		return [
			'prose' => ['Here are the spans you asked for.'],
			'no spans key' => ['{"items":[]}'],
			'spans not a list' => ['{"spans":"none"}'],
		];
	}//end malformedReplies()

	/**
	 * A reply that is not the expected shape fails with code 502.
	 *
	 * @param string $reply The reply.
	 *
	 * @return void
	 */
	#[DataProvider('malformedReplies')]
	public function testParseRefusesMalformedReplies(string $reply): void {
		$this->expectException(Exception::class);
		$this->expectExceptionCode(502);

		(new PiiSpanReply())->parse(reply: $reply);
	}//end testParseRefusesMalformedReplies()

	/**
	 * The prompt asks for strict JSON in the shape parse() reads.
	 *
	 * @return void
	 */
	public function testSystemPromptAsksForTheParsedShape(): void {
		$prompt = (new PiiSpanReply())->systemPrompt();

		$this->assertStringContainsString('STRICT JSON ONLY', $prompt);
		$this->assertStringContainsString('{"spans":[]}', $prompt);
	}//end testSystemPromptAsksForTheParsedShape()
}//end class
