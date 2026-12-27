<?php

/**
 * Coverage tests for BudgetScopes: scope matching and the last-of-scope lookups.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetScopes;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\BudgetScopes::class)]
class BudgetScopesCoverageTest extends TestCase {

	/**
	 * A budget with the given data and organisation.
	 *
	 * @param array<string, mixed> $data         The budget data.
	 * @param string|null          $organisation The organisation.
	 *
	 * @return ObjectEntity
	 */
	private static function budget(array $data, ?string $organisation = null): ObjectEntity {
		$budget = new ObjectEntity();
		$budget->setObject($data);
		$budget->setOrganisation($organisation);
		return $budget;
	}//end budget()

	/**
	 * Agent-scoped budgets match their agent only, and an unknown scope matches nothing.
	 *
	 * @return void
	 */
	public function testAgentAndUnknownScopes(): void {
		$scopes = new BudgetScopes();
		$agent  = self::budget(data: ['scope' => 'agent', 'agentId' => 'a-1']);

		$this->assertTrue($scopes->matches(budget: $agent, organisation: 'org', agentId: 'a-1'));
		$this->assertFalse($scopes->matches(budget: $agent, organisation: 'org', agentId: 'a-2'));
		$this->assertFalse($scopes->matches(budget: $agent, organisation: 'org', agentId: ''));
		$this->assertFalse($scopes->matches(budget: $agent, organisation: 'org', agentId: null));
		$this->assertFalse($scopes->matches(budget: self::budget(data: ['scope' => 'agent']), organisation: 'org', agentId: ''));
		$this->assertFalse($scopes->matches(budget: self::budget(data: ['scope' => 'team'], organisation: 'org'), organisation: 'org', agentId: 'a-1'));
	}//end testAgentAndUnknownScopes()

	/**
	 * The last budget of each scope wins.
	 *
	 * @return void
	 */
	public function testTheLastBudgetOfEachScopeWins(): void {
		$scopes = new BudgetScopes();
		$first  = self::budget(data: ['scope' => 'agent', 'agentId' => 'a-1']);
		$other  = self::budget(data: ['scope' => 'agent', 'agentId' => 'a-2']);
		$org1   = self::budget(data: ['scope' => 'organisation'], organisation: 'org');
		$second = self::budget(data: ['scope' => 'agent', 'agentId' => 'a-1']);
		$org2   = self::budget(data: ['scope' => 'organisation'], organisation: 'org');
		$list   = [$first, $other, $org1, $second, $org2];

		$this->assertSame($second, $scopes->lastAgentBudget(budgets: $list, agentId: 'a-1'));
		$this->assertNull($scopes->lastAgentBudget(budgets: $list, agentId: null));
		$this->assertSame($org2, $scopes->lastOrganisationBudget(budgets: $list));
		$this->assertNull($scopes->lastOrganisationBudget(budgets: [$first, $other]));
	}//end testTheLastBudgetOfEachScopeWins()
}//end class
