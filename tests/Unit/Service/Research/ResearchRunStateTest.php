<?php

/**
 * ResearchRunState: the working state of one research run read from its hand-off record.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use DateTimeImmutable;
use OCA\Hermiq\Service\Research\ResearchRunState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResearchRunState::class)]
#[UsesClass(\OCA\Hermiq\Service\Research\ResearchCaps::class)]
#[UsesClass(\OCA\Hermiq\Service\Research\SourceLedger::class)]
class ResearchRunStateTest extends TestCase {

	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable('2026-12-27T12:00:00+00:00');
	}

	public function testTheHandoffFieldsAreReadAsStrings(): void {
		$state = new ResearchRunState(
			handoffId: 'h-1',
			handoff: [
				'label' => 'What changed in the Woo?',
				'requestedBy' => 'sanne',
				'agentId' => 'agent-1',
				'conversationId' => 'conv-1',
				'organisation' => 'org-1',
			],
			now: self::now()
		);

		self::assertSame('h-1', $state->handoffId);
		self::assertSame('What changed in the Woo?', $state->question);
		self::assertSame('sanne', $state->userId);
		self::assertSame('agent-1', $state->agentId);
		self::assertSame('conv-1', $state->conversationId);
		self::assertSame('org-1', $state->organisation);
	}

	public function testAnEmptyHandoffReadsAsEmptyStringsAndAPlanPhase(): void {
		$state = new ResearchRunState(handoffId: 'h-2', handoff: [], now: self::now());

		self::assertSame('', $state->question);
		self::assertSame('', $state->userId);
		self::assertSame('plan', $state->phase);
		self::assertSame(0, $state->toolCalls);
		self::assertSame(0, $state->tokens);
		self::assertNull($state->capReason);
		self::assertSame([], $state->plan);
	}

	public function testTheRunStartsWhenItWasRequested(): void {
		$state = new ResearchRunState(handoffId: 'h-3', handoff: ['requestedAt' => '2026-12-27T11:58:30+00:00'], now: self::now());

		self::assertSame(90, $state->elapsedSeconds(now: self::now()));
	}

	public function testAMissingRequestTimeStartsTheRunNow(): void {
		$state = new ResearchRunState(handoffId: 'h-4', handoff: [], now: self::now());

		self::assertSame(0, $state->elapsedSeconds(now: self::now()));
		self::assertSame(45, $state->elapsedSeconds(now: self::now()->modify('+45 seconds')));
	}

	public function testAnUnparseableRequestTimeStartsTheRunNow(): void {
		$state = new ResearchRunState(handoffId: 'h-5', handoff: ['requestedAt' => 'not a date'], now: self::now());

		self::assertSame(0, $state->elapsedSeconds(now: self::now()));
	}

	public function testElapsedTimeNeverGoesNegative(): void {
		$state = new ResearchRunState(handoffId: 'h-6', handoff: ['requestedAt' => '2026-12-27T12:10:00+00:00'], now: self::now());

		self::assertSame(0, $state->elapsedSeconds(now: self::now()));
	}

	public function testOnlyStringPlanStepsAreKeptAndReindexed(): void {
		$state = new ResearchRunState(handoff: ['plan' => [5, 'search the register', null, 'compare the sources', ['x']]], handoffId: 'h-7', now: self::now());

		self::assertSame(['search the register', 'compare the sources'], $state->plan);
	}

	public function testProgressReportsThePhaseCountsAndSources(): void {
		$state = new ResearchRunState(handoffId: 'h-8', handoff: [], now: self::now());
		$state->phase = 'gather';
		$state->toolCalls = 4;
		$state->tokens = 1200;

		self::assertSame(['phase' => 'gather', 'toolCalls' => 4, 'sources' => 0, 'tokens' => 1200], $state->progress());
	}
}
