<?php

/**
 * The turn envelope's timings, answer record and tool flag follow from the
 * finished turn alone.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/answer-transparency/spec.md#requirement-a-person-sees-how-full-the-models-context-is-req-atrn-004
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\TurnEnvelopeParts;
use PHPUnit\Framework\TestCase;

/**
 * Tests for TurnEnvelopeParts.
 */
final class TurnEnvelopePartsTest extends TestCase {
	/**
	 * Timings are rounded per part and totalled, history to three decimals.
	 *
	 * @return void
	 */
	public function testTimingsAreRoundedAndTotalled(): void {
		$this->assertSame(
			['context' => '0.12s', 'history' => '0.006s', 'llm' => '1.5s', 'total' => '1.63s'],
			(new TurnEnvelopeParts())->timings(timings: ['context' => 0.123, 'history' => 0.0055, 'llm' => 1.5])
		);
	}//end testTimingsAreRoundedAndTotalled()

	/**
	 * The answer record carries exactly the six fields of how the answer came about.
	 *
	 * @return void
	 */
	public function testAnswerRecordCarriesTheSixFields(): void {
		$turn = [
			'provenance' => ['steps' => []],
			'reasoning' => null,
			'reasoningWithheld' => true,
			'contextUsage' => ['tokens' => 10],
			'retrievalScope' => 'agent',
			'skillsUsed' => ['s-1'],
			'aiResponse' => 'not part of the record',
		];

		$this->assertSame(
			[
				'provenance' => ['steps' => []],
				'reasoning' => null,
				'reasoningWithheld' => true,
				'contextUsage' => ['tokens' => 10],
				'retrievalScope' => 'agent',
				'skillsUsed' => ['s-1'],
			],
			(new TurnEnvelopeParts())->answerRecord(turn: $turn)
		);
	}//end testAnswerRecordCarriesTheSixFields()

	/**
	 * Only a provenance step of type tool counts as a used tool.
	 *
	 * @return void
	 */
	public function testUsedToolsLooksForAToolStep(): void {
		$this->assertTrue((new TurnEnvelopeParts())->usedTools(turn: ['provenance' => ['steps' => [['type' => 'retrieval'], ['type' => 'tool']]]]));
		$this->assertFalse((new TurnEnvelopeParts())->usedTools(turn: ['provenance' => ['steps' => [['type' => 'retrieval'], 'tool']]]));
		$this->assertFalse((new TurnEnvelopeParts())->usedTools(turn: []));
	}//end testUsedToolsLooksForAToolStep()
}//end class
