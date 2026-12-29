<?php

/**
 * FeedbackTally: rated answers counted per agent, with the helpful rate.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\FeedbackTally;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The feedback tally.
 */
#[CoversClass(\OCA\Hermiq\Service\FeedbackTally::class)]
final class FeedbackTallyTest extends TestCase {

	/**
	 * An unrated row is skipped; a new agent without a name is labelled by its id.
	 *
	 * @return void
	 */
	public function testUnratedRowsAreSkippedAndANamelessAgentIsLabelledByItsId(): void {
		$tally = new FeedbackTally(visibleAgents: ['a-1' => '', 'a-2' => 'Clerk'], perAgent: []);
		$tally->add(row: ['agentId' => 'a-1', 'type' => 'neutral']);
		$tally->add(row: ['agentId' => 'a-1']);
		$this->assertSame(['feedback' => ['positive' => 0, 'negative' => 0, 'helpfulRate' => null], 'perAgent' => []], $tally->result());

		$tally->add(row: ['agentId' => 'a-1', 'type' => 'positive']);
		$tally->add(row: ['agentId' => 'a-2', 'type' => 'negative']);
		$tally->add(row: ['agentId' => 'a-2', 'type' => 'positive']);

		$this->assertSame(
			[
				'feedback' => ['positive' => 2, 'negative' => 1, 'helpfulRate' => 0.6667],
				'perAgent' => [
					'a-1' => ['agentId' => 'a-1', 'name' => 'a-1', 'runs' => 0, 'success' => 0, 'positive' => 1, 'negative' => 0],
					'a-2' => ['agentId' => 'a-2', 'name' => 'Clerk', 'runs' => 0, 'success' => 0, 'negative' => 1, 'positive' => 1],
				],
			],
			$tally->result()
		);
	}//end testUnratedRowsAreSkippedAndANamelessAgentIsLabelledByItsId()
}//end class
