<?php

/**
 * Unit tests for ResearchAuthor: the gate check and the model call of a research run.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/deep-research/spec.md#requirement-a-research-run-stops-at-its-caps-the-budget-the-kill-switch-or-the-user-req-research-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use DateTimeImmutable;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Research\ResearchAuthor;
use OCA\Hermiq\Service\Research\ResearchGate;
use OCA\Hermiq\Service\Research\ResearchObjects;
use OCA\Hermiq\Service\Research\ResearchRunState;
use OCA\Hermiq\Service\TenantKillSwitch;
use OCA\Hermiq\Tests\Unit\Service\Research\Fakes\ScriptedResearchModel;
use PHPUnit\Framework\MockObject\MockObject;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ResearchAuthorTest extends TestCase {

	private ResearchObjects&MockObject $objects;

	private BudgetService&MockObject $budgets;

	private ObjectService&MockObject $controls;

	protected function setUp(): void {
		$this->objects = $this->createMock(ResearchObjects::class);
		$this->budgets = $this->createMock(BudgetService::class);
		$this->controls = $this->createMock(ObjectService::class);
	}

	public function testAStopEndsTheRunWithTheStopSentence(): void {
		$this->budgets->expects(self::never())->method('isBlocked');

		$reason = $this->author(new ScriptedResearchModel(['x']))->blocked($this->state(), true);

		self::assertSame(ResearchGate::STOPPED, $reason);
	}

	public function testAnAgentPromptIsPutInFrontOfThePrompt(): void {
		$this->objects->method('agentPrompt')->with('agent-1')->willReturn('Be brief.');
		$model = new ScriptedResearchModel(['answer']);

		$answer = $this->author($model)->generate($this->state(), 'What changed?');

		self::assertSame('answer', $answer);
		self::assertSame(["Be brief.\n\nWhat changed?"], $model->prompts);
	}

	public function testWithoutAnAgentPromptTheQuestionGoesAsItIs(): void {
		$this->objects->method('agentPrompt')->willReturn('');
		$model = new ScriptedResearchModel(['answer']);

		$this->author($model)->generate($this->state(), 'What changed?');

		self::assertSame(['What changed?'], $model->prompts);
	}

	public function testTheTokensAreCountedAsAQuarterOfTheCharactersRoundedUp(): void {
		$this->objects->method('agentPrompt')->willReturn('');
		$state = $this->state();

		// 8 prompt characters + 5 answer characters = 13 / 4, rounded up to 4.
		$this->author(new ScriptedResearchModel(['abcde']))->generate($state, '12345678');
		self::assertSame(4, $state->tokens);

		// The count adds up over the calls of one run: 4 + ceil((1 + 1) / 4).
		$this->author(new ScriptedResearchModel(['b']))->generate($state, 'a');
		self::assertSame(5, $state->tokens);
	}

	private function author(ScriptedResearchModel $model): ResearchAuthor {
		$gate = new ResearchGate($this->budgets, new TenantKillSwitch($this->controls, new NullLogger()));

		return new ResearchAuthor($model, $gate, $this->objects);
	}

	private function state(): ResearchRunState {
		return new ResearchRunState(
			handoffId: 'h-1',
			handoff: ['agentId' => 'agent-1', 'requestedBy' => 'sanne', 'organisation' => 'org-1'],
			now: new DateTimeImmutable('2026-12-29T09:00:00Z'),
		);
	}
}
