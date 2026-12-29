<?php

/**
 * CaptureUsage unit tests
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\SkillLearnings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\SkillLearnings;

use Error;
use OCA\Hermiq\Service\SkillLearnings\CaptureUsage;
use PHPUnit\Framework\TestCase;

/**
 * The usage a learning capture reports names its schedule, agent and run, and counts its tokens.
 *
 * @covers \OCA\Hermiq\Service\SkillLearnings\CaptureUsage
 */
class CaptureUsageTest extends TestCase {

	/**
	 * Every value given to the constructor is read back unchanged.
	 *
	 * @return void
	 */
	public function testEveryValueGivenIsReadBack(): void {
		$usage = new CaptureUsage(
			scheduleUuid: 'sched-1',
			agentId: 'agent-7',
			runId: 'run-42',
			promptTokens: 1200,
			completionTokens: 350
		);

		$this->assertSame(
			['sched-1', 'agent-7', 'run-42', 1200, 350],
			[$usage->scheduleUuid, $usage->agentId, $usage->runId, $usage->promptTokens, $usage->completionTokens]
		);
	}//end testEveryValueGivenIsReadBack()

	/**
	 * The prompt and completion counts stay apart, so swapping them in the call changes what is read.
	 *
	 * @return void
	 */
	public function testPromptAndCompletionTokensAreNotMixedUp(): void {
		$usage = new CaptureUsage(
			scheduleUuid: 's',
			agentId: 'a',
			runId: 'r',
			promptTokens: 3,
			completionTokens: 9
		);

		$this->assertSame(3, $usage->promptTokens);
		$this->assertSame(9, $usage->completionTokens);
	}//end testPromptAndCompletionTokensAreNotMixedUp()

	/**
	 * A captured usage is fixed: changing a value after the fact is refused.
	 *
	 * @return void
	 */
	public function testACapturedUsageCannotBeChanged(): void {
		$usage = new CaptureUsage(scheduleUuid: 's', agentId: 'a', runId: 'r', promptTokens: 1, completionTokens: 2);

		$this->expectException(Error::class);
		$this->expectExceptionMessage('readonly');
		$usage->promptTokens = 99;
	}//end testACapturedUsageCannotBeChanged()
}//end class
