<?php

/**
 * Unit tests for DelegationChecks.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Delegation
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Delegation;

use Exception;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Delegation\DelegationChecks;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers the model-policy and budget gates of a delegation.
 */
class DelegationChecksTest extends TestCase {

	private EffectiveModelPolicy&MockObject $policy;

	private BudgetService&MockObject $budget;

	private LoggerInterface&MockObject $logger;

	private DelegationChecks $checks;

	protected function setUp(): void {
		$this->policy = $this->createMock(EffectiveModelPolicy::class);
		$this->budget = $this->createMock(BudgetService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->checks = new DelegationChecks(
			appConfig: $this->createMock(IAppConfig::class),
			delegationContext: $this->createMock(DelegationContext::class),
			modelPolicy: $this->policy,
			budgetService: $this->budget,
			logger: $this->logger,
		);
	}//end setUp()

	public function testModelPolicyIsSkippedWithoutProviderAndModel(): void {
		$this->policy->expects(self::never())->method('isAllowed');

		self::assertNull($this->checks->checkModelPolicy(organisation: 'org', targetData: ['provider' => 'p']));
		self::assertNull($this->checks->checkModelPolicy(organisation: 'org', targetData: ['model' => 'm']));
	}//end testModelPolicyIsSkippedWithoutProviderAndModel()

	public function testModelPolicyAllowsAnAllowedModel(): void {
		$this->policy->method('isAllowed')->willReturn(true);

		self::assertNull($this->checks->checkModelPolicy(organisation: 'org', targetData: ['provider' => 'p', 'model' => 'm']));
	}//end testModelPolicyAllowsAnAllowedModel()

	public function testModelPolicyRefusesAForbiddenModel(): void {
		$this->policy->method('isAllowed')->willReturn(false);

		$refusal = $this->checks->checkModelPolicy(organisation: 'org', targetData: ['provider' => 'p', 'model' => 'm']);

		self::assertSame('delegation_model_policy', $refusal['error']['code']);
	}//end testModelPolicyRefusesAForbiddenModel()

	public function testBudgetRefusesWhenBlocked(): void {
		$this->budget->method('isBlocked')->willReturn(true);

		$refusal = $this->checks->checkBudget(organisation: 'org', targetAgentId: 'agent');

		self::assertSame('delegation_budget_exhausted', $refusal['error']['code']);
	}//end testBudgetRefusesWhenBlocked()

	public function testBudgetPassesWhenNotBlockedAndSurvivesAWarningFailure(): void {
		$this->budget->method('checkAndDeliverWarnings')->willThrowException(new Exception('mail down'));
		$this->budget->method('isBlocked')->willReturn(false);
		$this->logger->expects(self::once())->method('warning');

		self::assertNull($this->checks->checkBudget(organisation: 'org', targetAgentId: 'agent'));
	}//end testBudgetPassesWhenNotBlockedAndSurvivesAWarningFailure()
}//end class
