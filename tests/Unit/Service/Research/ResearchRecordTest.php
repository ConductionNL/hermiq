<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Research
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\MessageHistoryHandlerInterface;
use OCA\Hermiq\Service\Handoff\HandoffService;
use OCA\Hermiq\Service\Research\ResearchRecord;
use OCA\Hermiq\Service\Research\ResearchRunState;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The research run's record: when it counts as stopped, how it ends, and where it starts.
 */
#[CoversClass(\OCA\Hermiq\Service\Research\ResearchRecord::class)]
#[CoversClass(\OCA\Hermiq\Service\Research\ResearchRunState::class)]
#[UsesClass(\OCA\Hermiq\Service\Research\ResearchCaps::class)]
#[UsesClass(\OCA\Hermiq\Service\Research\SourceLedger::class)]
class ResearchRecordTest extends TestCase {

	/**
	 * A run whose handoff is no longer waiting counts as stopped.
	 *
	 * @return void
	 */
	public function testARunWhoseHandoffIsNotWaitingIsStopped(): void {
		$handoffs = $this->createMock(HandoffService::class);
		$handoffs->method('find')->willReturnOnConsecutiveCalls(
			['status' => 'done'],
			['status' => HandoffService::WAITING, 'stopRequested' => false],
			null
		);
		$record = $this->record(handoffs: $handoffs);
		$state = new ResearchRunState(handoffId: 'r-1', handoff: [], now: new DateTimeImmutable());

		$this->assertTrue($record->stopRequested(state: $state));
		$this->assertFalse($record->stopRequested(state: $state));
		$this->assertTrue($record->stopRequested(state: $state));
	}//end testARunWhoseHandoffIsNotWaitingIsStopped()

	/**
	 * Ending a run whose reason cannot be posted still closes the handoff, and logs why.
	 *
	 * @return void
	 */
	public function testEndingClosesTheHandoffEvenWhenThePostFails(): void {
		$handoffs = $this->createMock(HandoffService::class);
		$handoffs->expects($this->once())->method('close')
			->with('r-1', 'failed', $this->callback(static fn (array $result): bool => $result['reason'] === 'Gestopt.'));
		$messages = $this->createMock(MessageHistoryHandlerInterface::class);
		$messages->method('storeMessage')->willThrowException(new RuntimeException('conversation gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[ResearchRecord] The end of a research run could not be posted: conversation gone', ['handoffId' => 'r-1']);
		$record = $this->record(handoffs: $handoffs, messages: $messages, logger: $logger);

		$this->assertSame('ended', $record->end(state: new ResearchRunState(handoffId: 'r-1', handoff: ['conversationId' => 'c-1'], now: new DateTimeImmutable()), reason: 'Gestopt.'));
	}//end testEndingClosesTheHandoffEvenWhenThePostFails()

	/**
	 * The run starts when the handoff says, or now when it says nothing readable.
	 *
	 * @return void
	 */
	public function testTheStartIsTheRequestedMomentOrNow(): void {
		$now = new DateTimeImmutable('2026-12-01T10:00:00+00:00');

		$this->assertSame($now, (new ResearchRunState(handoffId: 'r', handoff: [], now: $now))->startedAt);
		$this->assertSame($now, (new ResearchRunState(handoffId: 'r', handoff: ['requestedAt' => 'no date at all'], now: $now))->startedAt);
		$state = new ResearchRunState(handoffId: 'r', handoff: ['requestedAt' => '2026-12-01T09:58:00+00:00'], now: $now);
		$this->assertSame(120, $state->elapsedSeconds(now: $now));
	}//end testTheStartIsTheRequestedMomentOrNow()

	/**
	 * A record over these collaborators.
	 *
	 * @param HandoffService                      $handoffs The handoff store.
	 * @param MessageHistoryHandlerInterface|null $messages The conversation.
	 * @param LoggerInterface|null                $logger   The logger.
	 *
	 * @return ResearchRecord
	 */
	private function record(HandoffService $handoffs, ?MessageHistoryHandlerInterface $messages = null, ?LoggerInterface $logger = null): ResearchRecord {
		return new ResearchRecord(
			handoffs: $handoffs,
			messages: ($messages ?? $this->createMock(MessageHistoryHandlerInterface::class)),
			time: $this->createMock(ITimeFactory::class),
			logger: ($logger ?? $this->createMock(LoggerInterface::class))
		);
	}//end record()
}//end class
