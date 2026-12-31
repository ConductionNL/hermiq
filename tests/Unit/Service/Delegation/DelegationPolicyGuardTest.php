<?php

/**
 * DelegationPolicyGuard: a delegation outside the model policy or over budget is refused.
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
 * @spec openspec/specs/sub-agent-delegation/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Delegation;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Delegation\DelegationPolicyGuard;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The model-policy gate, the budget gate and the reach floor of a delegation.
 */
#[CoversClass(\OCA\Hermiq\Service\Delegation\DelegationPolicyGuard::class)]
final class DelegationPolicyGuardTest extends TestCase {

	/**
	 * The organisation's effective model policy.
	 *
	 * @var EffectiveModelPolicy&MockObject
	 */
	private EffectiveModelPolicy $policy;

	/**
	 * The budget authority.
	 *
	 * @var BudgetService&MockObject
	 */
	private BudgetService $budget;

	/**
	 * The guard under test.
	 *
	 * @var DelegationPolicyGuard
	 */
	private DelegationPolicyGuard $guard;

	/**
	 * Build the guard over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->policy = $this->createMock(type: EffectiveModelPolicy::class);
		$this->budget = $this->createMock(type: BudgetService::class);
		$this->guard = new DelegationPolicyGuard(modelPolicy: $this->policy, budgetService: $this->budget);
	}//end setUp()

	/**
	 * A target that does not set both provider and model is not checked: the policy is never asked.
	 *
	 * @return void
	 */
	public function testATargetWithoutBothProviderAndModelIsNotChecked(): void {
		$this->policy->expects(self::never())->method('isAllowed');

		self::assertNull($this->guard->checkModelPolicy(organisation: 'org-1', targetData: []));
		self::assertNull($this->guard->checkModelPolicy(organisation: 'org-1', targetData: ['provider' => 'openai']));
		self::assertNull($this->guard->checkModelPolicy(organisation: 'org-1', targetData: ['provider' => 'openai', 'model' => '  ']));
		self::assertNull($this->guard->checkModelPolicy(organisation: 'org-1', targetData: ['model' => 'gpt']));
	}//end testATargetWithoutBothProviderAndModelIsNotChecked()

	/**
	 * A provider and model the policy allows pass, asked with the trimmed values.
	 *
	 * @return void
	 */
	public function testAnAllowedProviderAndModelPass(): void {
		$this->policy->expects(self::once())
			->method('isAllowed')
			->with('org-1', 'openai', 'gpt-x')
			->willReturn(true);

		self::assertNull($this->guard->checkModelPolicy(organisation: 'org-1', targetData: ['provider' => ' openai ', 'model' => 'gpt-x ']));
	}//end testAnAllowedProviderAndModelPass()

	/**
	 * A provider and model outside the policy are refused with the model-policy code.
	 *
	 * @return void
	 */
	public function testAProviderOutsideThePolicyIsRefused(): void {
		$this->policy->method('isAllowed')->willReturn(false);

		$refusal = $this->guard->checkModelPolicy(organisation: 'org-1', targetData: ['provider' => 'openai', 'model' => 'gpt-x']);

		self::assertSame('delegation_model_policy', $refusal['error']['code']);
		self::assertStringContainsString('effective model policy', $refusal['error']['message']);
	}//end testAProviderOutsideThePolicyIsRefused()

	/**
	 * A scope over its hard cap is refused; one under it passes. The budget is asked for the target agent.
	 *
	 * @return void
	 */
	public function testABlockedBudgetRefusesAndAnOpenOneAllows(): void {
		$this->budget->expects(self::exactly(2))
			->method('isBlocked')
			->with('org-1', 'agent-7')
			->willReturnOnConsecutiveCalls(true, false);

		$refusal = $this->guard->checkBudget(organisation: 'org-1', targetAgentId: 'agent-7');

		self::assertSame('delegation_budget_exhausted', $refusal['error']['code']);
		self::assertStringContainsString('hard cap', $refusal['error']['message']);
		self::assertNull($this->guard->checkBudget(organisation: 'org-1', targetAgentId: 'agent-7'));
	}//end testABlockedBudgetRefusesAndAnOpenOneAllows()

	/**
	 * A target whose grants resolve to no tool keeps the delegation tool's own `instance` reach.
	 *
	 * @return void
	 */
	public function testATargetWithoutGrantedToolsKeepsTheDelegationToolReach(): void {
		$resolver = $this->createMock(type: ToolGrantResolver::class);
		$resolver->expects(self::once())->method('baseToolIds')->with([])->willReturn([]);

		self::assertSame(ToolReachResolver::REACH_INSTANCE, $this->guard->effectiveReachFor(targetData: [], grantResolver: $resolver));
	}//end testATargetWithoutGrantedToolsKeepsTheDelegationToolReach()

	/**
	 * A grant list that is not an array is never handed to the resolver.
	 *
	 * @return void
	 */
	public function testAGrantValueThatIsNotAnArrayIsIgnored(): void {
		$resolver = $this->createMock(type: ToolGrantResolver::class);
		$resolver->expects(self::never())->method('baseToolIds');

		self::assertSame(
			ToolReachResolver::REACH_INSTANCE,
			$this->guard->effectiveReachFor(targetData: ['tools' => 'hermiq.sendMail'], grantResolver: $resolver)
		);
	}//end testAGrantValueThatIsNotAnArrayIsIgnored()
}//end class
