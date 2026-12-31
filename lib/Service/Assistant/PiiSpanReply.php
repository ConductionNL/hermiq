<?php

/**
 * Hermiq: the PII-span detector's system prompt and the parsing of its reply.
 *
 * Split out of AssistantService, which keeps the detection flow.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Assistant
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-4
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Assistant;

use Exception;

/**
 * The PII-span detector's system prompt and the parsing of its reply.
 *
 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-4
 */
class PiiSpanReply {

	/**
	 * System prompt for the PII-span-detector agent — instructs strict
	 * JSON-only output so `parse()` can parse a structured
	 * span list instead of prose.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-3
	 */
	public function systemPrompt(): string {
		return 'You are a precise PII and redaction-span detector for Dutch government Woo '
			. '(Wet open overheid) document disclosure review. You are given a block of document text. '
			. 'Identify every span that should be considered for redaction before public disclosure: '
			. 'persons\' names, BSN (burgerservicenummer), postal addresses, phone numbers, email '
			. 'addresses, signatures, and medical or financial mentions about an identifiable natural '
			. 'person. Respond with STRICT JSON ONLY, no prose, no markdown code fence, in exactly this '
			. 'shape: {"spans":[{"start":<int>,"end":<int>,"category":'
			. '"<person|bsn|address|contact|signature|medical|financial>","confidence":"<low|medium|high>"}]}. '
			. '`start`/`end` are character offsets into the EXACT text you were given (0-indexed, `end` '
			. 'exclusive). Do NOT repeat the matched substring anywhere in your response — offsets and a '
			. 'category label are sufficient. If nothing should be redacted, respond with {"spans":[]}.';
	}//end systemPrompt()

	/**
	 * Parse a `detectPii()` model reply into a validated spans array.
	 *
	 * Strips a leading/trailing markdown code fence (models routinely wrap
	 * JSON in ```json even when instructed not to), then requires the exact
	 * `{"spans": [...]}` shape — anything else fails loud rather than
	 * returning a partial/guessed result (design.md Decision 4).
	 *
	 * @param string $reply The raw model reply text.
	 *
	 * @return array<int, array<string, mixed>> The validated spans.
	 *
	 * @throws Exception (code 502) When the reply is not the expected JSON shape.
	 *
	 * @spec openspec/changes/archive/2026-07-16-woo-llm-anonymisation/design.md#decision-4
	 */
	public function parse(string $reply): array {
		$cleaned = trim($reply);
		$cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned) ?? $cleaned;
		$cleaned = preg_replace('/\s*```$/', '', $cleaned) ?? $cleaned;

		$decoded = json_decode(trim($cleaned), true);
		if (is_array($decoded) === false || array_key_exists('spans', $decoded) === false
			|| is_array($decoded['spans']) === false
		) {
			throw new Exception('AI response was not valid PII-span JSON', 502);
		}

		return array_values(array_filter(array_map([$this, 'validSpan'], $decoded['spans'])));
	}//end parse()

	/**
	 * One PII span of the model reply in its validated shape, or null when it is malformed.
	 *
	 * @param mixed $span One entry of the reply's `spans`.
	 *
	 * @return array<string, mixed>|null
	 */
	private function validSpan(mixed $span): ?array {
		if (is_array($span) === false || $this->hasSpanShape(span: $span) === false) {
			return null;
		}

		return [
			'start' => $span['start'],
			'end' => $span['end'],
			'category' => $span['category'],
			'confidence' => (string)($span['confidence'] ?? 'medium'),
		];
	}//end validSpan()

	/**
	 * Whether a PII span has integer `start` and `end` and a string `category`.
	 *
	 * @param array<mixed> $span The span.
	 *
	 * @return bool
	 */
	private function hasSpanShape(array $span): bool {
		$bounds = array_filter([($span['start'] ?? null), ($span['end'] ?? null)], 'is_int');

		return count($bounds) === 2 && is_string($span['category'] ?? null);
	}//end hasSpanShape()
}//end class
