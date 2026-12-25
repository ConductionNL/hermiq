<?php

/**
 * A model that calls a function the turn did not offer gets a refused tool step
 * and an answer, never a failed turn.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use Exception;
use LLPhant\Chat\Message;
use LLPhant\Chat\OpenAIChat;
use OCA\Hermiq\Service\Engine\LlphantChatCall;
use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\UnofferedToolCall;
use OCA\Hermiq\Service\Llm\ChatDriver;
use OCA\Hermiq\Service\Llm\ProviderCallFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The unoffered-function refusal.
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */
class UnofferedToolCallTest extends TestCase {

	/**
	 * LLPhant's message is recognised in every client's wording and through a wrap; other failures are not.
	 *
	 * @return void
	 */
	public function testTheFailureIsRecognisedAndTheNameCleaned(): void {
		$this->assertSame('shillinq.vat_return.submit', UnofferedToolCall::nameIn(new Exception("OpenAI tried to call shillinq.vat_return.submit which doesn't exist")));
		$this->assertSame('x_y', UnofferedToolCall::nameIn(new RuntimeException('wrap', 0, new Exception("AI tried to call x_y which doesn't exist"))));
		$this->assertSame('ab', UnofferedToolCall::nameIn(new Exception("AI tried to call a<b> which doesn't exist")));
		$this->assertSame('unknown', UnofferedToolCall::nameIn(new Exception("AI tried to call <> which doesn't exist")));
		$this->assertNull(UnofferedToolCall::nameIn(new Exception('rate limited')));
	}//end testTheFailureIsRecognisedAndTheNameCleaned()

	/**
	 * The call is a refused tool step, the model is told once, and its next answer is the turn's.
	 *
	 * @return void
	 */
	public function testTheTurnRefusesTheCallAndAnswers(): void {
		$histories = [];
		$chat = $this->createMock(OpenAIChat::class);
		$chat->method('generateChat')->willReturnCallback(
			static function (array $history) use (&$histories): string {
				$histories[] = $history;
				if (count($histories) === 1) {
					throw new Exception("OpenAI tried to call shillinq.vat_return.submit which doesn't exist");
				}
				return 'I cannot submit it here.';
			}
		);
		$run = $this->turn();

		$answer = (new LlphantChatCall(chat: $chat, logger: new NullLogger()))->generate(run: $run);

		$this->assertSame('I cannot submit it here.', $answer);
		$this->assertCount(2, $histories);
		$note = end($histories[1]);
		$this->assertInstanceOf(Message::class, $note);
		$this->assertStringContainsString('"shillinq.vat_return.submit" is not available', (string)$note->content);
		$steps = $run->trace?->toArray() ?? [];
		$this->assertSame([['tool', 'shillinq.vat_return.submit', 'refused']], array_map(static fn (array $step): array => [$step['type'], $step['name'], $step['outcome']], $steps));
	}//end testTheTurnRefusesTheCallAndAnswers()

	/**
	 * A second unoffered call ends the turn with a plain answer; any other failure still fails the turn.
	 *
	 * @return void
	 */
	public function testASecondUnofferedCallIsAnsweredAndOtherFailuresStillFail(): void {
		$chat = $this->createMock(OpenAIChat::class);
		$chat->method('generateChat')->willThrowException(new Exception("OpenAI tried to call hermiq.delete_all which doesn't exist"));
		$answer = (new LlphantChatCall(chat: $chat, logger: new NullLogger()))->generate(run: $this->turn());
		$this->assertSame(sprintf(UnofferedToolCall::ANSWER, 'hermiq.delete_all'), $answer);
		$this->assertStringContainsString('I cannot do that here', $answer);

		$failing = $this->createMock(OpenAIChat::class);
		$failing->method('generateChat')->willReturnOnConsecutiveCalls(
			$this->throwException(new Exception("OpenAI tried to call x which doesn't exist")),
			$this->throwException(new RuntimeException('upstream 502'))
		);
		$this->expectException(ProviderCallFailedException::class);
		(new LlphantChatCall(chat: $failing, logger: new NullLogger()))->generate(run: $this->turn());
	}//end testASecondUnofferedCallIsAnsweredAndOtherFailuresStillFail()

	/**
	 * A blocking turn with a trace.
	 *
	 * @return ResponseTurnRun
	 */
	private function turn(): ResponseTurnRun {
		$run = new ResponseTurnRun(userMessage: 'submit it', context: []);
		$run->messageHistory = [Message::user('submit it')];
		$run->trace = new RunTraceCollector();
		$run->progress->driver = new ChatDriver(provider: 'openai-compatible', chat: null, model: 'm');

		return $run;
	}//end turn()
}//end class
