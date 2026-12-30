<?php

/**
 * A Talk message envelope is read down to the text a person typed.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Listener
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
 * @spec openspec/specs/talk-chat-bridge/spec.md#requirement-a-room-message-becomes-a-turn-on-the-bound-session-and-is-answered-in-the-room
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Listener;

use OCA\Hermiq\Listener\TalkMessageText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Plain text passes through, an envelope yields its message with mentions
 * replaced by display names, and anything unreadable degrades to the raw text.
 */
#[CoversClass(TalkMessageText::class)]
final class TalkMessageTextTest extends TestCase {

	/**
	 * Payloads that are returned untouched.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function rawPayloads(): array {
		return [
			'empty string'                     => [''],
			'plain sentence'                   => ['hello agent'],
			'not json despite the brace'       => ['{not json'],
			'json without a message'           => ['{"parameters":[]}'],
			'json with a non-string message'   => ['{"message":5}'],
			'empty json object'                => ['{}'],
		];
	}

	/**
	 * Anything that is not the expected envelope is returned as it came in.
	 *
	 * @param string $raw The payload.
	 *
	 * @return void
	 */
	#[DataProvider('rawPayloads')]
	public function testRawPayloadIsReturnedUnchanged(string $raw): void {
		self::assertSame(expected: $raw, actual: (new TalkMessageText())->plainText(raw: $raw));
	}

	/**
	 * The message of an envelope is returned when it has no parameters.
	 *
	 * @return void
	 */
	public function testEnvelopeYieldsItsMessage(): void {
		$raw = json_encode(value: ['message' => 'what is open today?', 'parameters' => []]);

		self::assertSame(expected: 'what is open today?', actual: (new TalkMessageText())->plainText(raw: $raw));
	}

	/**
	 * A parameters value that is not a list leaves the message as written.
	 *
	 * @return void
	 */
	public function testNonArrayParametersLeaveTheMessageAlone(): void {
		$raw = json_encode(value: ['message' => 'hi {mention-user1}', 'parameters' => 'oops']);

		self::assertSame(expected: 'hi {mention-user1}', actual: (new TalkMessageText())->plainText(raw: $raw));
	}

	/**
	 * Mention placeholders become the display name, falling back to the id.
	 *
	 * @return void
	 */
	public function testMentionPlaceholdersBecomeNames(): void {
		$raw = json_encode(
			value: [
				'message'    => '{mention-user1} and {mention-user2} please look, {file}',
				'parameters' => [
					'mention-user1' => ['name' => 'Anna', 'id' => 'anna'],
					'mention-user2' => ['id' => 'bob'],
					'file'          => ['name' => ''],
					'skipped'       => 'a plain string',
				],
			]
		);

		self::assertSame(
			expected: 'Anna and bob please look, {file}',
			actual: (new TalkMessageText())->plainText(raw: $raw)
		);
	}
}
