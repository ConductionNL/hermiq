<?php

/**
 * Hermiq EvalGate unit tests (an eval run obeys the kill switch and the budget).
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
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Hermiq\Kernel\Contracts\BudgetHardCapInterface;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\EvalGate;
use OCA\Hermiq\Service\EvalRunTrigger;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for EvalGate.
 */
class EvalGateTest extends TestCase {

	/**
	 * Budget mock.
	 *
	 * @var BudgetHardCapInterface&MockObject
	 */
	private BudgetHardCapInterface&MockObject $budget;

	/**
	 * Schedule service mock.
	 *
	 * @var ScheduleServiceInterface&MockObject
	 */
	private ScheduleServiceInterface&MockObject $schedules;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->budget    = $this->createMock(BudgetHardCapInterface::class);
		$this->schedules = $this->createMock(ScheduleServiceInterface::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The gate under test.
	 *
	 * @return EvalGate
	 */
	private function gate(): EvalGate {
		return new EvalGate(budgetService: $this->budget, scheduleService: $this->schedules, logger: $this->logger);
	}//end gate()

	/**
	 * A trigger for an organisation and agent.
	 *
	 * @param string $organisation The organisation.
	 *
	 * @return EvalRunTrigger
	 */
	private function trigger(string $organisation): EvalRunTrigger {
		$trigger = new EvalRunTrigger(dataset: new ObjectEntity(), startedAt: new DateTimeImmutable());
		$trigger->organisation = $organisation;
		$trigger->agentId      = 'agent-1';
		return $trigger;
	}//end trigger()

	/**
	 * An engaged kill switch blocks the run before the budget is asked.
	 *
	 * @return void
	 * @spec openspec/specs/agent-evals/spec.md#scenario-engaged-kill-switch-blocks-the-whole-eval-run
	 */
	public function testEngagedKillSwitchBlocksFirst(): void {
		$this->schedules->method('isOrganisationEngaged')->with('org-a')->willReturn(true);
		$this->budget->expects(self::never())->method('isBlocked');

		self::assertSame('blocked_killswitch', $this->gate()->gateBlockedStatus($this->trigger('org-a')));
		self::assertSame('blocked_killswitch', $this->gate()->draftComparisonGateStatus($this->trigger('org-a')));
	}//end testEngagedKillSwitchBlocksFirst()

	/**
	 * An exhausted budget blocks the run; warnings are delivered first on a normal run only.
	 *
	 * @return void
	 */
	public function testExhaustedBudgetBlocks(): void {
		$this->schedules->method('isOrganisationEngaged')->willReturn(false);
		$this->budget->method('isBlocked')->with('org-a', 'agent-1')->willReturn(true);
		$this->budget->expects(self::once())->method('checkAndDeliverWarnings')->with('org-a', 'agent-1');

		self::assertSame('blocked_budget', $this->gate()->gateBlockedStatus($this->trigger('org-a')));
		self::assertSame('blocked_budget', $this->gate()->draftComparisonGateStatus($this->trigger('org-a')));
	}//end testExhaustedBudgetBlocks()

	/**
	 * Without an organisation the kill switch is not consulted, and an open budget lets the run through.
	 *
	 * @return void
	 */
	public function testOpenGateWithoutOrganisation(): void {
		$this->schedules->expects(self::never())->method('isOrganisationEngaged');
		$this->budget->method('isBlocked')->willReturn(false);

		self::assertNull($this->gate()->gateBlockedStatus($this->trigger('')));
		self::assertNull($this->gate()->draftComparisonGateStatus($this->trigger('')));
	}//end testOpenGateWithoutOrganisation()

	/**
	 * A failing soft-threshold check is logged and never blocks the run.
	 *
	 * @return void
	 */
	public function testFailingWarningCheckIsLoggedNotFatal(): void {
		$this->schedules->method('isOrganisationEngaged')->willReturn(false);
		$this->budget->method('checkAndDeliverWarnings')->willThrowException(new RuntimeException('mail down'));
		$this->budget->method('isBlocked')->willReturn(false);
		$this->logger->expects(self::once())->method('warning')->with(self::stringContains('mail down'));

		self::assertNull($this->gate()->gateBlockedStatus($this->trigger('org-a')));
	}//end testFailingWarningCheckIsLoggedNotFatal()
}//end class
