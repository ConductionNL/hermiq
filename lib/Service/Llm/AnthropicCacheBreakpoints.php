<?php

/**
 * Hermiq AnthropicCacheBreakpoints
 *
 * Where an Anthropic Messages request marks its prompt-cache breakpoints.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Llm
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
 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Llm;

/**
 * Marks the three prompt-cache breakpoints of an Anthropic request.
 *
 * Anthropic caches the request prefix up to each `cache_control` breakpoint and
 * accepts at most four. Hermiq sets three: the last tool definition, the
 * stable system block, and the end of the conversation so far. In a tool round
 * the conversation ends in the last tool result, so the third breakpoint sits
 * there. A breakpoint changes cost and speed, never the answer.
 *
 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
 */
final class AnthropicCacheBreakpoints {

	/**
	 * The lifetimes Anthropic accepts; anything else falls back to the default.
	 */
	public const TTLS = ['5m', '1h'];

	/**
	 * Build the marker for one lifetime.
	 *
	 * @param string $ttl `5m` (the default) or `1h`.
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
	 */
	public function __construct(
		private readonly string $ttl='5m',
	) {
	}//end __construct()

	/**
	 * The marker the admin's Anthropic settings ask for, or null when caching is off.
	 *
	 * Caching is on unless `promptCaching` is exactly false.
	 *
	 * @param array<string, mixed> $anthropicConfig The `anthropicConfig` settings.
	 *
	 * @return self|null
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
	 */
	public static function fromConfig(array $anthropicConfig): ?self {
		if (($anthropicConfig['promptCaching'] ?? true) === false) {
			return null;
		}

		$ttl = (string)($anthropicConfig['promptCacheTtl'] ?? '5m');
		if (in_array($ttl, self::TTLS, true) === false) {
			$ttl = '5m';
		}

		return new self(ttl: $ttl);
	}//end fromConfig()

	/**
	 * The request with its breakpoints.
	 *
	 * @param array<string, mixed> $payload The Messages request body.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
	 */
	public function apply(array $payload): array {
		if (is_array($payload['tools'] ?? null) === true && $payload['tools'] !== []) {
			$last = array_key_last($payload['tools']);
			$payload['tools'][$last]['cache_control'] = $this->cacheControl();
		}

		if (array_key_exists('system', $payload) === true) {
			$payload['system'] = $this->markSystem(system: $payload['system']);
		}

		if (is_array($payload['messages'] ?? null) === true) {
			$payload['messages'] = $this->markConversation(messages: $payload['messages']);
		}

		return $payload;
	}//end apply()

	/**
	 * The breakpoint itself.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md#requirement-anthropic-requests-carry-cache-breakpoints-by-default-req-pcache-001
	 */
	public function cacheControl(): array {
		if ($this->ttl === '1h') {
			return ['type' => 'ephemeral', 'ttl' => '1h'];
		}

		return ['type' => 'ephemeral'];
	}//end cacheControl()

	/**
	 * The system prompt with a breakpoint on its stable (first) block.
	 *
	 * @param mixed $system A string, or a list of text blocks with the stable one first.
	 *
	 * @return mixed
	 */
	private function markSystem(mixed $system): mixed {
		if (is_string($system) === true) {
			return $this->markedText(text: $system);
		}

		if ($this->opensWithBlock(system: $system) === true) {
			$system[0]['cache_control'] = $this->cacheControl();
		}

		return $system;
	}//end markSystem()

	/**
	 * A text as one block carrying a breakpoint; the empty text stays as it is.
	 *
	 * @param string $text The text.
	 *
	 * @return string|array<int, array<string, mixed>>
	 */
	private function markedText(string $text): string|array {
		if ($text === '') {
			return $text;
		}

		return [['type' => 'text', 'text' => $text, 'cache_control' => $this->cacheControl()]];
	}//end markedText()

	/**
	 * Whether a system prompt is a list whose first entry is a block.
	 *
	 * @param mixed $system The system prompt.
	 *
	 * @return bool
	 */
	private function opensWithBlock(mixed $system): bool {
		return is_array($system) === true && isset($system[0]) === true && is_array($system[0]) === true;
	}//end opensWithBlock()

	/**
	 * The messages with a breakpoint at the end of the conversation so far: on
	 * the last tool result in a tool round, else on the message before the
	 * newest user message.
	 *
	 * @param array<int, mixed> $messages The messages, oldest first.
	 *
	 * @return array<int, mixed>
	 */
	private function markConversation(array $messages): array {
		$messages = array_values($messages);
		$newest   = (count($messages) - 1);
		if ($newest < 0) {
			return $messages;
		}

		$toolResult = $this->lastToolResultIndex(message: $messages[$newest]);
		if ($toolResult !== null) {
			$messages[$newest]['content'][$toolResult]['cache_control'] = $this->cacheControl();
			return $messages;
		}

		return $this->withPreviousMarked(messages: $messages);
	}//end markConversation()

	/**
	 * The messages with a breakpoint on the one before the newest, when that one is a message.
	 *
	 * @param array<int, mixed> $messages The messages, oldest first, re-indexed and not empty.
	 *
	 * @return array<int, mixed>
	 */
	private function withPreviousMarked(array $messages): array {
		$previous = (count($messages) - 2);
		if ($previous < 0 || is_array($messages[$previous]) === false) {
			return $messages;
		}

		$messages[$previous] = $this->markMessage(message: $messages[$previous]);
		return $messages;
	}//end withPreviousMarked()

	/**
	 * The index of the last tool result block of a user message, if any.
	 *
	 * @param mixed $message The message.
	 *
	 * @return int|string|null
	 */
	private function lastToolResultIndex(mixed $message): int|string|null {
		if ($this->isUserWithBlocks(message: $message) === false) {
			return null;
		}

		$found = null;
		foreach ($message['content'] as $index => $block) {
			if ($this->isToolResult(block: $block) === true) {
				$found = $index;
			}
		}

		return $found;
	}//end lastToolResultIndex()

	/**
	 * Whether a message is a user message whose content is a list of blocks.
	 *
	 * @param mixed $message The message.
	 *
	 * @return bool
	 */
	private function isUserWithBlocks(mixed $message): bool {
		return is_array($message) === true && ($message['role'] ?? '') === 'user' && is_array($message['content'] ?? null) === true;
	}//end isUserWithBlocks()

	/**
	 * Whether a content block is a tool result.
	 *
	 * @param mixed $block The content block.
	 *
	 * @return bool
	 */
	private function isToolResult(mixed $block): bool {
		return is_array($block) === true && ($block['type'] ?? '') === 'tool_result';
	}//end isToolResult()

	/**
	 * A message with a breakpoint on its last content block.
	 *
	 * @param array<string, mixed> $message The message.
	 *
	 * @return array<string, mixed>
	 */
	private function markMessage(array $message): array {
		$content = ($message['content'] ?? null);
		if (is_string($content) === true) {
			$message['content'] = $this->markedText(text: $content);
			return $message;
		}

		if ($this->endsWithBlock(content: $content) === true) {
			$message['content'][array_key_last($content)]['cache_control'] = $this->cacheControl();
		}

		return $message;
	}//end markMessage()

	/**
	 * Whether message content is a non-empty list whose last entry is a block.
	 *
	 * @param mixed $content The message content.
	 *
	 * @return bool
	 */
	private function endsWithBlock(mixed $content): bool {
		return is_array($content) === true && $content !== [] && is_array($content[array_key_last($content)]) === true;
	}//end endsWithBlock()
}//end class
