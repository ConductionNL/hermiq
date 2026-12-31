<?php

/**
 * Unit tests for the Nextcloud provider path and the prompt bookkeeping of ProviderTurnCall.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ProviderTurnCall;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A turn on the Nextcloud provider is answered through callNextcloudChat, records its prompt
 * size and timing, and counts only the characters of messages that carry text.
 */
final class ProviderTurnCallNextcloudTest extends TestCase {

	/**
	 * Build a run on the given provider.
	 *
	 * @param array $history The message history of the run.
	 *
	 * @return ResponseTurnRun
	 */
	private function runOn(array $history): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: 'hello', context: []);
		$run->messageHistory = $history;
		$run->progress->driver = new ChatDriver(provider: 'nextcloud', chat: null, model: 'assistant');
		return $run;
	}//end runOn()

	/**
	 * The Nextcloud chat answers the turn and the prompt and timing are recorded.
	 *
	 * @return void
	 */
	public function testNextcloudProviderAnswersAndRecordsPromptAndTiming(): void {
		$factory = $this->createMock(ProviderFactory::class);
		$factory->expects($this->once())->method('callNextcloudChat')->willReturn('Nextcloud answer');
		$factory->expects($this->never())->method('callOpenAiResponses');

		$call = new ProviderTurnCall($factory, $this->createMock(ToolLoop::class), new NullLogger());
		$run  = $this->runOn(history: [(object)['content' => 'abcd'], (object)['content' => 'ef']]);

		$this->assertSame('Nextcloud answer', $call->call(run: $run));
		$this->assertSame(
			['provider' => 'nextcloud', 'model' => 'assistant', 'promptCharacters' => 6],
			$call->lastPrompt
		);
		$this->assertArrayHasKey('llmSeconds', $call->lastUsage);
		$this->assertGreaterThanOrEqual(0.0, $call->lastUsage['llmSeconds']);
	}//end testNextcloudProviderAnswersAndRecordsPromptAndTiming()

	/**
	 * Only objects with a text content add to the prompt size.
	 *
	 * @return void
	 */
	public function testPromptCharactersIgnoresMessagesWithoutTextContent(): void {
		$history = [
			(object)['content' => 'héllo'],
			(object)['content' => ['not', 'text']],
			(object)['role' => 'user'],
			'plain string',
			(object)['content' => 'ab'],
		];

		$this->assertSame(7, ProviderTurnCall::promptCharacters(messageHistory: $history));
		$this->assertSame(0, ProviderTurnCall::promptCharacters(messageHistory: []));
	}//end testPromptCharactersIgnoresMessagesWithoutTextContent()

	/**
	 * Reasoning is shown only when the agent asks for it.
	 *
	 * @return void
	 */
	public function testShowsReasoningNeedsTheAgentFlag(): void {
		$run = $this->runOn(history: []);

		$this->assertFalse(ProviderTurnCall::showsReasoning(run: $run));
	}//end testShowsReasoningNeedsTheAgentFlag()
}//end class
