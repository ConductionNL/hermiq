<?php

/**
 * Hermiq ResearchAuthor: the model call of a research run and its token count.
 *
 * The model and the agent lookup are doubles; the gate is the real one over
 * doubles for the budget and the tenant controls.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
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

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use DateTimeImmutable;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Research\ResearchAuthor;
use OCA\Hermiq\Service\Research\ResearchGate;
use OCA\Hermiq\Service\Research\ResearchModel;
use OCA\Hermiq\Service\Research\ResearchObjects;
use OCA\Hermiq\Service\Research\ResearchRunState;
use OCA\Hermiq\Service\TenantKillSwitch;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for ResearchAuthor.
 */
class ResearchAuthorTest extends TestCase {

	/**
	 * A run state for agent a-1 of alice in org-1.
	 *
	 * @return ResearchRunState The state.
	 */
	private static function state(): ResearchRunState {
		return new ResearchRunState(
			handoffId: 'r-1',
			handoff: ['requestedBy' => 'alice', 'agentId' => 'a-1', 'organisation' => 'org-1'],
			now: new DateTimeImmutable()
		);
	}//end state()

	/**
	 * A gate over a budget that blocks or not and no engaged tenant controls.
	 *
	 * @param bool $budgetBlocks Whether the budget has reached its limit.
	 *
	 * @return ResearchGate The gate.
	 */
	private function gate(bool $budgetBlocks): ResearchGate {
		$budgets = $this->createStub(type: BudgetService::class);
		$budgets->method('isBlocked')->willReturn($budgetBlocks);
		$controls = $this->createStub(type: ObjectService::class);
		$controls->method('setRegister')->willReturnSelf();
		$controls->method('setSchema')->willReturnSelf();
		$controls->method('findAll')->willReturn([]);

		return new ResearchGate(budgets: $budgets, killSwitch: new TenantKillSwitch(objectService: $controls, logger: new NullLogger()));
	}//end gate()

	/**
	 * The agent's own prompt goes before the step prompt, and the call runs as the requester in their organisation.
	 *
	 * @return void
	 */
	public function testTheAgentPromptGoesFirstAndTheCallRunsAsTheRequester(): void {
		$objects = $this->createMock(type: ResearchObjects::class);
		$objects->expects($this->once())->method('agentPrompt')->with('a-1')->willReturn('You are careful.');
		$model = $this->createMock(type: ResearchModel::class);
		$model->expects($this->once())->method('generate')
			->with("You are careful.\n\nFind sources.", 'alice', 'org-1')
			->willReturn('answer');

		$author = new ResearchAuthor(model: $model, gate: $this->gate(budgetBlocks: false), objects: $objects);

		$this->assertSame(expected: 'answer', actual: $author->generate(state: self::state(), prompt: 'Find sources.'));
	}//end testTheAgentPromptGoesFirstAndTheCallRunsAsTheRequester()

	/**
	 * Without an agent prompt the step prompt goes alone, and the tokens grow by a quarter of the characters, rounded up.
	 *
	 * @return void
	 */
	public function testTheTokensGrowByAQuarterOfTheCharacters(): void {
		$objects = $this->createStub(type: ResearchObjects::class);
		$objects->method('agentPrompt')->willReturn('');
		$model = $this->createMock(type: ResearchModel::class);
		$model->expects($this->exactly(count: 2))->method('generate')->with('abcde', 'alice', 'org-1')->willReturn('xé');

		$author = new ResearchAuthor(model: $model, gate: $this->gate(budgetBlocks: false), objects: $objects);
		$state  = self::state();
		$state->tokens = 10;

		$author->generate(state: $state, prompt: 'abcde');
		$this->assertSame(expected: 12, actual: $state->tokens);
		$author->generate(state: $state, prompt: 'abcde');
		$this->assertSame(expected: 14, actual: $state->tokens);
	}//end testTheTokensGrowByAQuarterOfTheCharacters()

	/**
	 * The run is blocked by a stop, by a spent budget, and not otherwise.
	 *
	 * @return void
	 */
	public function testBlockedAsksTheGateForTheRunsOrganisationAndAgent(): void {
		$objects = $this->createStub(type: ResearchObjects::class);
		$model   = $this->createStub(type: ResearchModel::class);

		$open  = new ResearchAuthor(model: $model, gate: $this->gate(budgetBlocks: false), objects: $objects);
		$spent = new ResearchAuthor(model: $model, gate: $this->gate(budgetBlocks: true), objects: $objects);

		$this->assertNull(actual: $open->blocked(state: self::state(), stopRequested: false));
		$this->assertSame(expected: ResearchGate::STOPPED, actual: $open->blocked(state: self::state(), stopRequested: true));
		$this->assertSame(expected: ResearchGate::BUDGET, actual: $spent->blocked(state: self::state(), stopRequested: false));
	}//end testBlockedAsksTheGateForTheRunsOrganisationAndAgent()
}//end class
