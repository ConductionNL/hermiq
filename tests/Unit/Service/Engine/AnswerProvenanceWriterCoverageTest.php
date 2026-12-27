<?php

/**
 * Hermiq AnswerProvenanceWriter: the places, outcomes, refusals and filter sentences not covered elsewhere.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-can-read-how-an-answer-came-about-in-plain-language-req-atrn-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\AnswerProvenanceWriter;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\AnswerProvenanceWriter::class)]
final class AnswerProvenanceWriterCoverageTest extends TestCase {

	/**
	 * A writer over an IL10N that returns the source text.
	 *
	 * @return AnswerProvenanceWriter
	 */
	private function writer(): AnswerProvenanceWriter {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => vsprintf($text, (array)$parameters)
		);
		$l10n->method('n')->willReturnCallback(
			static function (string $singular, string $plural, int $count, array $parameters = []): string {
				return vsprintf(str_replace('%n', (string)$count, ($count === 1 ? $singular : $plural)), $parameters);
			}
		);
		return new AnswerProvenanceWriter(l10n: $l10n);
	}

	/**
	 * The first sentence for a model entry.
	 *
	 * @param array<string, mixed> $model The model entry.
	 *
	 * @return string
	 */
	private function modelLine(array $model): string {
		return $this->writer()->sentences(record: ['model' => ['model' => 'm', 'provider' => 'p'] + $model])[0];
	}

	public function testEachResidencyHasItsOwnPlace(): void {
		self::assertSame('Answered by m (p), which runs on this server.', $this->modelLine(model: ['residency' => 'on-premise']));
		self::assertSame('Answered by m (p), which runs outside the EU.', $this->modelLine(model: ['residency' => 'outside-eu']));
		self::assertSame('Answered by m (p), which runs at a place that has not been declared.', $this->modelLine(model: ['residency' => 'mars']));
	}

	public function testEachOutcomeAndRefusalReadsInWords(): void {
		$sentences = $this->writer()->sentences(
			record: [
				'steps' => [
					['type' => 'tool', 'name' => 'a', 'outcome' => 'error'],
					['type' => 'tool', 'name' => 'b', 'outcome' => 'dry_run'],
					['type' => 'tool', 'name' => 'c', 'outcome' => 'stopped'],
					['type' => 'tool', 'name' => 'd', 'outcome' => 'awaiting_approval'],
					['type' => 'tool', 'name' => 'e', 'outcome' => 'weird'],
					['type' => 'tool', 'name' => 'f', 'outcome' => 'refused'],
				],
			]
		);

		self::assertSame('Called 5 tools: a (failed), b (tried without effect), c (stopped), d (waiting for approval), e (weird).', $sentences[2]);
		self::assertSame('1 call was refused: f (a rule of the organisation does not allow it).', $sentences[3]);
	}

	public function testTheFilterSentences(): void {
		$sentences = $this->writer()->sentences(
			record: [
				'steps' => [
					['type' => 'guardrail', 'name' => 'Input filter', 'outcome' => 'blocked'],
					['type' => 'guardrail', 'name' => 'Input filter', 'outcome' => 'redacted'],
					['type' => 'guardrail', 'name' => 'Output filter', 'outcome' => 'redacted'],
				],
			]
		);

		self::assertSame(
			[
				'The organisation\'s input filter blocked part of the question.',
				'The organisation\'s input filter masked part of the question.',
				'The organisation\'s output filter masked part of the answer.',
			],
			array_slice($sentences, 3, 3)
		);
	}
}
