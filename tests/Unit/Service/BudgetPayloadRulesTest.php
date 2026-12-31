<?php

/**
 * The stateless budget rules: payload validation, period windows, value coercion and run reads.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-2-budgetservice-status-hard-cap-check-soft-threshold-warn-estimate
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Hermiq\Service\BudgetPayloadRules;
use OCA\OpenRegister\Db\AuditTrail;
use PHPUnit\Framework\TestCase;

/**
 * Each rule on its own, with the edge that breaks it.
 *
 * @covers \OCA\Hermiq\Service\BudgetPayloadRules
 */
class BudgetPayloadRulesTest extends TestCase {
	/**
	 * The rules under test.
	 *
	 * @var BudgetPayloadRules
	 */
	private BudgetPayloadRules $rules;

	/**
	 * Build the rules.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->rules = new BudgetPayloadRules();
	}//end setUp()

	/**
	 * A moment in UTC.
	 *
	 * @param string $moment The moment, as DateTimeImmutable reads it.
	 *
	 * @return DateTimeImmutable
	 */
	private static function at(string $moment): DateTimeImmutable {
		return new DateTimeImmutable($moment, new DateTimeZone('UTC'));
	}//end at()

	/**
	 * A run entry created at a moment, with an optional usage record.
	 *
	 * @param string     $created The creation moment.
	 * @param array|null $usage   The usage record, or null for none.
	 *
	 * @return AuditTrail
	 */
	private static function runAt(string $created, ?array $usage=null): AuditTrail {
		$run = new AuditTrail();
		$run->setCreated(new DateTime($created, new DateTimeZone('UTC')));
		if ($usage !== null) {
			$run->setChanged(['usage' => $usage]);
		}

		return $run;
	}//end runAt()

	/**
	 * A valid organisation payload with a token limit passes.
	 *
	 * @return void
	 */
	public function testAValidPayloadPasses(): void {
		$this->rules->validate(payload: ['scope' => 'organisation', 'period' => 'monthly', 'tokenLimit' => 1000]);
		$this->rules->validate(payload: ['scope' => 'agent', 'agentId' => 'a1', 'period' => 'daily', 'eurLimit' => 0]);

		$this->addToAssertionCount(count: 1);
	}//end testAValidPayloadPasses()

	/**
	 * A scope other than organisation or agent is refused.
	 *
	 * @return void
	 */
	public function testAnUnknownScopeIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'scope must be "organisation" or "agent"');
		$this->rules->validateScope(payload: ['scope' => 'team']);
	}//end testAnUnknownScopeIsRefused()

	/**
	 * A missing scope is refused like an unknown one.
	 *
	 * @return void
	 */
	public function testAMissingScopeIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'scope must be');
		$this->rules->validateScope(payload: []);
	}//end testAMissingScopeIsRefused()

	/**
	 * An agent scope needs an agent id that is not blank.
	 *
	 * @return void
	 */
	public function testAnAgentScopeNeedsAnAgentId(): void {
		$this->rules->validateScope(payload: ['scope' => 'agent', 'agentId' => 'a1']);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'agentId is required when scope=agent');
		$this->rules->validateScope(payload: ['scope' => 'agent', 'agentId' => '   ']);
	}//end testAnAgentScopeNeedsAnAgentId()

	/**
	 * An organisation scope needs no agent id.
	 *
	 * @return void
	 */
	public function testAnOrganisationScopeNeedsNoAgentId(): void {
		$this->rules->validateScope(payload: ['scope' => 'organisation']);

		$this->addToAssertionCount(count: 1);
	}//end testAnOrganisationScopeNeedsNoAgentId()

	/**
	 * Daily, weekly and monthly are accepted; anything else is refused.
	 *
	 * @return void
	 */
	public function testOnlyDailyWeeklyAndMonthlyArePeriods(): void {
		foreach (['daily', 'weekly', 'monthly'] as $period) {
			$this->rules->validatePeriod(payload: ['period' => $period]);
		}

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'period must be "daily", "weekly" or "monthly"');
		$this->rules->validatePeriod(payload: ['period' => 'yearly']);
	}//end testOnlyDailyWeeklyAndMonthlyArePeriods()

	/**
	 * A payload with neither limit is refused; either one is enough.
	 *
	 * @return void
	 */
	public function testAtLeastOneLimitIsRequired(): void {
		$this->rules->validateLimits(payload: ['tokenLimit' => 5]);
		$this->rules->validateLimits(payload: ['eurLimit' => 2.5]);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'At least one of tokenLimit or eurLimit is required');
		$this->rules->validateLimits(payload: ['tokenLimit' => null, 'eurLimit' => '']);
	}//end testAtLeastOneLimitIsRequired()

	/**
	 * Zero is a limit; null and the empty string are not.
	 *
	 * @return void
	 */
	public function testZeroCountsAsASetLimit(): void {
		$this->assertTrue(condition: $this->rules->isLimitSet(limit: 0));
		$this->assertTrue(condition: $this->rules->isLimitSet(limit: '0'));
		$this->assertFalse(condition: $this->rules->isLimitSet(limit: null));
		$this->assertFalse(condition: $this->rules->isLimitSet(limit: ''));
	}//end testZeroCountsAsASetLimit()

	/**
	 * A daily window is the UTC day, key included.
	 *
	 * @return void
	 */
	public function testTheDailyWindowIsTheUtcDay(): void {
		$window = $this->rules->periodWindow(period: 'daily', now: self::at(moment: '2026-12-27 14:36:10'));

		$this->assertSame(expected: '2026-12-27 00:00:00', actual: $window['start']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2026-12-28 00:00:00', actual: $window['end']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2026-12-27', actual: $window['key']);
	}//end testTheDailyWindowIsTheUtcDay()

	/**
	 * A weekly window runs Monday to Monday and is keyed by ISO week; a Sunday belongs to the week before it.
	 *
	 * @return void
	 */
	public function testTheWeeklyWindowRunsMondayToMonday(): void {
		// 27 December 2026 is a Sunday: its week started on Monday 21 December.
		$window = $this->rules->periodWindow(period: 'weekly', now: self::at(moment: '2026-12-27 23:59:59'));

		$this->assertSame(expected: '2026-12-21 00:00:00', actual: $window['start']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2026-12-28 00:00:00', actual: $window['end']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2026-W52', actual: $window['key']);
	}//end testTheWeeklyWindowRunsMondayToMonday()

	/**
	 * The ISO week key follows the ISO year at the turn of the year.
	 *
	 * @return void
	 */
	public function testTheWeeklyKeyUsesTheIsoYear(): void {
		$window = $this->rules->periodWindow(period: 'weekly', now: self::at(moment: '2027-01-01 10:00:00'));

		$this->assertSame(expected: '2026-W53', actual: $window['key']);
		$this->assertSame(expected: '2026-12-28 00:00:00', actual: $window['start']->format('Y-m-d H:i:s'));
	}//end testTheWeeklyKeyUsesTheIsoYear()

	/**
	 * Monthly, and any other value, gives the calendar month.
	 *
	 * @return void
	 */
	public function testTheMonthlyWindowIsTheCalendarMonth(): void {
		$window = $this->rules->periodWindow(period: 'monthly', now: self::at(moment: '2026-12-27 14:36:10'));

		$this->assertSame(expected: '2026-12-01 00:00:00', actual: $window['start']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2027-01-01 00:00:00', actual: $window['end']->format('Y-m-d H:i:s'));
		$this->assertSame(expected: '2026-12', actual: $window['key']);
		$this->assertSame(expected: '2026-12', actual: $this->rules->periodWindow(period: 'nonsense', now: self::at(moment: '2026-12-02 00:00:00'))['key']);
	}//end testTheMonthlyWindowIsTheCalendarMonth()

	/**
	 * Empty and absent values coerce to null; others to the number.
	 *
	 * @return void
	 */
	public function testValuesCoerceToNumbersOrNull(): void {
		$this->assertNull(actual: $this->rules->intOrNull(value: null));
		$this->assertNull(actual: $this->rules->intOrNull(value: ''));
		$this->assertSame(expected: 0, actual: $this->rules->intOrNull(value: '0'));
		$this->assertSame(expected: 42, actual: $this->rules->intOrNull(value: '42'));
		$this->assertNull(actual: $this->rules->floatOrNull(value: null));
		$this->assertNull(actual: $this->rules->floatOrNull(value: ''));
		$this->assertSame(expected: 2.5, actual: $this->rules->floatOrNull(value: '2.5'));
		$this->assertSame(expected: 0.0, actual: $this->rules->floatOrNull(value: 0));
	}//end testValuesCoerceToNumbersOrNull()

	/**
	 * A run is in the window from its start up to, not including, its end.
	 *
	 * @return void
	 */
	public function testARunIsInTheWindowFromStartUpToButNotIncludingEnd(): void {
		$window = $this->rules->periodWindow(period: 'daily', now: self::at(moment: '2026-12-27 12:00:00'));

		$this->assertTrue(condition: $this->rules->isInWindow(log: self::runAt(created: '2026-12-27 00:00:00'), window: $window));
		$this->assertTrue(condition: $this->rules->isInWindow(log: self::runAt(created: '2026-12-27 23:59:59'), window: $window));
		$this->assertFalse(condition: $this->rules->isInWindow(log: self::runAt(created: '2026-12-28 00:00:00'), window: $window));
		$this->assertFalse(condition: $this->rules->isInWindow(log: self::runAt(created: '2026-12-26 23:59:59'), window: $window));
		$this->assertFalse(condition: $this->rules->isInWindow(log: new AuditTrail(), window: $window));
	}//end testARunIsInTheWindowFromStartUpToButNotIncludingEnd()

	/**
	 * A run's tokens are prompt plus completion; none without a usage record.
	 *
	 * @return void
	 */
	public function testARunsTokensArePromptPlusCompletion(): void {
		$both = self::runAt(created: 'now', usage: ['promptTokens' => 100, 'completionTokens' => 50]);
		$this->assertSame(expected: 150, actual: $this->rules->runTokens(log: $both));
		$this->assertSame(expected: 70, actual: $this->rules->runTokens(log: self::runAt(created: 'now', usage: ['promptTokens' => '70'])));
		$this->assertSame(expected: 0, actual: $this->rules->runTokens(log: self::runAt(created: 'now')));
		$this->assertSame(expected: 0, actual: $this->rules->runTokens(log: self::runAt(created: 'now', usage: [])));
	}//end testARunsTokensArePromptPlusCompletion()
}//end class
