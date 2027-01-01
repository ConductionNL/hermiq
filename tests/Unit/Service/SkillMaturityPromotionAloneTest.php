<?php

/**
 * Promoting learnings alone never reports the self-improvement level (L6) as passed.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skill-learnings/spec.md#scenario-promotion-alone-does-not-grant-l6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Hermiq\Service\SkillMaturityService;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * A skill with promoted learnings but no consolidation fails L6, and gains it only once consolidated.
 *
 * @spec openspec/specs/skill-learnings/spec.md#scenario-promotion-alone-does-not-grant-l6
 */
class SkillMaturityPromotionAloneTest extends TestCase {

	/**
	 * A learnings entry in the skill's level evidence.
	 *
	 * @param array<string, mixed> $l6 The `levelEvidence.l6` entry.
	 *
	 * @return array<string, mixed> The scorecard of an L4-attested skill carrying that entry.
	 */
	private function scorecardWith(array $l6): array {
		$skill = [
			'name'          => 'tender-summary',
			'description'   => 'Summarise a tender publication — use when the user pastes a TED notice.',
			'frontmatter'   => "name: tender-summary\ndescription: Summarise a tender publication — use when the user pastes a TED notice.\nversion: 0.1.0",
			'body'          => "# Tender Summary\n\n1. Extract essentials.\n2. Flag go/no-go signals.\n",
			'files'         => [],
			'state'         => 'active',
			'levelEvidence' => [
				'l4' => ['attestedBy' => 'admin', 'attestedAt' => '2026-01-15T09:00:00+00:00', 'note' => 'seeded'],
				'l6' => $l6,
			],
		];

		return (new SkillMaturityService($this->createMock(ObjectService::class)))->computeScorecard(data: $skill);
	}//end scorecardWith()

	/**
	 * Four promoted learnings, a promotion date and no consolidation: L6 fails with a learnings reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#scenario-promotion-alone-does-not-grant-l6
	 */
	public function testPromotionWithoutConsolidationFailsLevelSix(): void {
		$computed = $this->scorecardWith(['learningsCount' => 4, 'lastPromotedAt' => '2026-07-01T00:00:00+00:00']);

		$level = $computed['scorecard'][5];
		$this->assertFalse($level['passed']);
		$this->assertSame(['learnings not consolidated'], $level['reasons']);
		$this->assertLessThan(6, $computed['maturityLevel']);
	}//end testPromotionWithoutConsolidationFailsLevelSix()

	/**
	 * The same learnings once consolidated pass L6, so the failure above is the missing consolidation alone.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#scenario-promotion-alone-does-not-grant-l6
	 */
	public function testTheSameLearningsOnceConsolidatedPassLevelSix(): void {
		$computed = $this->scorecardWith(
			[
				'learningsCount'     => 4,
				'lastPromotedAt'     => '2026-07-01T00:00:00+00:00',
				'lastConsolidatedAt' => '2026-07-02T00:00:00+00:00',
			]
		);

		$level = $computed['scorecard'][5];
		$this->assertTrue($level['passed']);
		$this->assertSame([], $level['reasons']);
	}//end testTheSameLearningsOnceConsolidatedPassLevelSix()
}//end class
