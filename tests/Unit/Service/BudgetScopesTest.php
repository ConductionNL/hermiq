<?php

/**
 * Tests the budget scope matching.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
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
 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-4-budgetcontroller-routes-crud-status-estimate
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetScopes;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Covers organisation and agent scope matching and the "last wins" lookups.
 */
class BudgetScopesTest extends TestCase {

	/**
	 * Build a budget object.
	 *
	 * @param array<string, mixed> $data         The object payload.
	 * @param string|null          $organisation The owning organisation.
	 *
	 * @return ObjectEntity
	 */
	private function budget(array $data, ?string $organisation=null): ObjectEntity {
		$budget = new ObjectEntity();
		$budget->setObject($data);
		if ($organisation !== null) {
			$budget->setOrganisation($organisation);
		}

		return $budget;
	}//end budget()

	/**
	 * An organisation-scoped budget matches its own organisation only.
	 *
	 * @return void
	 */
	public function testOrganisationBudgetMatchesItsOrganisation(): void {
		$scopes = new BudgetScopes();
		$budget = $this->budget(['scope' => 'organisation'], 'org-1');

		$this->assertTrue($scopes->matches($budget, 'org-1', null));
		$this->assertFalse($scopes->matches($budget, 'org-2', null));
	}//end testOrganisationBudgetMatchesItsOrganisation()

	/**
	 * An empty organisation matches no organisation-scoped budget.
	 *
	 * @return void
	 */
	public function testEmptyOrganisationMatchesNothing(): void {
		$scopes = new BudgetScopes();

		$this->assertFalse($scopes->matches($this->budget(['scope' => 'organisation'], ''), '', null));
		$this->assertFalse($scopes->matches($this->budget(['scope' => 'organisation']), '', null));
	}//end testEmptyOrganisationMatchesNothing()

	/**
	 * An agent-scoped budget matches its own agent id and rejects null, empty and other ids.
	 *
	 * @return void
	 */
	public function testAgentBudgetMatchesItsAgentOnly(): void {
		$scopes = new BudgetScopes();
		$budget = $this->budget(['scope' => 'agent', 'agentId' => 'agent-1']);

		$this->assertTrue($scopes->matches($budget, '', 'agent-1'));
		$this->assertFalse($scopes->matches($budget, '', 'agent-2'));
		$this->assertFalse($scopes->matches($budget, '', null));
		$this->assertFalse($scopes->matches($budget, '', ''));
	}//end testAgentBudgetMatchesItsAgentOnly()

	/**
	 * A budget with no scope, or an unknown one, matches nothing.
	 *
	 * @return void
	 */
	public function testBudgetWithoutKnownScopeMatchesNothing(): void {
		$scopes = new BudgetScopes();

		$this->assertFalse($scopes->matches($this->budget([], 'org-1'), 'org-1', 'agent-1'));
		$this->assertFalse($scopes->matches($this->budget(['scope' => 'team', 'agentId' => 'agent-1'], 'org-1'), 'org-1', 'agent-1'));
	}//end testBudgetWithoutKnownScopeMatchesNothing()

	/**
	 * The last agent budget for the agent in read order wins.
	 *
	 * @return void
	 */
	public function testLastAgentBudgetReturnsTheLastMatch(): void {
		$scopes = new BudgetScopes();
		$first  = $this->budget(['scope' => 'agent', 'agentId' => 'agent-1']);
		$other  = $this->budget(['scope' => 'agent', 'agentId' => 'agent-2']);
		$last   = $this->budget(['scope' => 'agent', 'agentId' => 'agent-1']);
		$org    = $this->budget(['scope' => 'organisation'], 'org-1');

		$this->assertSame($last, $scopes->lastAgentBudget([$first, $other, $last, $org], 'agent-1'));
		$this->assertSame($other, $scopes->lastAgentBudget([$first, $other, $last, $org], 'agent-2'));
		$this->assertNull($scopes->lastAgentBudget([$first, $other], 'agent-3'));
		$this->assertNull($scopes->lastAgentBudget([$first], null));
		$this->assertNull($scopes->lastAgentBudget([], 'agent-1'));
	}//end testLastAgentBudgetReturnsTheLastMatch()

	/**
	 * The last organisation-scoped budget in the list wins, whichever organisation it names.
	 *
	 * @return void
	 */
	public function testLastOrganisationBudgetReturnsTheLastOrganisationScoped(): void {
		$scopes = new BudgetScopes();
		$first  = $this->budget(['scope' => 'organisation'], 'org-1');
		$last   = $this->budget(['scope' => 'organisation'], 'org-2');
		$agent  = $this->budget(['scope' => 'agent', 'agentId' => 'agent-1']);

		$this->assertSame($last, $scopes->lastOrganisationBudget([$first, $last, $agent]));
		$this->assertNull($scopes->lastOrganisationBudget([$agent]));
		$this->assertNull($scopes->lastOrganisationBudget([]));
	}//end testLastOrganisationBudgetReturnsTheLastOrganisationScoped()
}//end class
