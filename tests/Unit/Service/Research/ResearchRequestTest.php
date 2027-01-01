<?php

/**
 * A research request trims its question and refuses a missing part or an unknown depth.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/deep-research/spec.md#requirement-a-user-can-start-deep-research-and-sees-the-plan-req-research-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use InvalidArgumentException;
use OCA\Hermiq\Service\Research\ResearchRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Research\ResearchRequest::class)]
final class ResearchRequestTest extends TestCase {

	public function testTheQuestionIsTrimmedAndTheDepthDefaultsToThorough(): void {
		$request = new ResearchRequest('agent-1', 'conv-1', "  What changed in 2026?\n");

		self::assertSame('What changed in 2026?', $request->question);
		self::assertSame('agent-1', $request->agentId);
		self::assertSame('conv-1', $request->conversationId);
		self::assertSame('thorough', $request->depth);
	}

	public function testBothKnownDepthsAreAccepted(): void {
		foreach (ResearchRequest::DEPTHS as $depth) {
			self::assertSame($depth, (new ResearchRequest('a', 'c', 'q', $depth))->depth);
		}
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function missingParts(): array {
		return [
			'blank question' => ['a', 'c', "   \t"],
			'no agent' => ['', 'c', 'q'],
			'no conversation' => ['a', '', 'q'],
		];
	}

	#[DataProvider('missingParts')]
	public function testAMissingPartIsRefused(string $agentId, string $conversationId, string $question): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('needs a question, an agent and a conversation');

		new ResearchRequest($agentId, $conversationId, $question);
	}

	public function testAnUnknownDepthIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('quick or thorough');

		new ResearchRequest('a', 'c', 'q', 'exhaustive');
	}
}
