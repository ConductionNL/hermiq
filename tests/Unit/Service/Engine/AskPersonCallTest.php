<?php

/**
 * The call an agent makes to ask a person a question: a valid question is
 * recorded and ends the turn, an invalid or second one is refused and the
 * turn goes on.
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
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-an-agent-can-ask-a-person-a-question-with-suggested-answers-req-askhold-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\AskPersonCall;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Service\Engine\TurnGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for AskPersonCall.
 */
#[CoversClass(AskPersonCall::class)]
class AskPersonCallTest extends TestCase {

	/**
	 * A valid question is recorded on the trace, ends the turn and tells the model it was sent.
	 *
	 * @return void
	 */
	public function testAValidQuestionIsRecordedAndStopsTheTurn(): void {
		$guard = new TurnGuard();
		$trace = new RunTraceCollector();

		$result = (new AskPersonCall(turnGuard: $guard, trace: $trace, channel: null))->answer(
			arguments: ['question' => ' Which one? ', 'options' => ['A', 'B']]
		);

		$this->assertSame(
			['result' => AskPersonCall::QUESTION_SENT, 'isError' => false],
			json_decode($result, true)
		);
		$this->assertSame(['text' => 'Which one?', 'options' => ['A', 'B'], 'allowOther' => false], $trace->question());
		$this->assertTrue($guard->isStopped());
		$this->assertSame(AskPersonCall::WAITING_FOR_ANSWER, $guard->stopReason());
	}//end testAValidQuestionIsRecordedAndStopsTheTurn()

	/**
	 * An invalid question is refused with the rule it broke; nothing is recorded and the turn goes on.
	 *
	 * @return void
	 */
	public function testAnInvalidQuestionIsRefusedAndTheTurnGoesOn(): void {
		$guard = new TurnGuard();
		$trace = new RunTraceCollector();

		$result = (new AskPersonCall(turnGuard: $guard, trace: $trace, channel: null))->answer(arguments: ['question' => '  ']);

		$decoded = json_decode($result, true);
		$this->assertTrue($decoded['isError']);
		$this->assertSame('askPerson needs a question.', $decoded['result']['error']);
		$this->assertNull($trace->question());
		$this->assertFalse($guard->isStopped());
	}//end testAnInvalidQuestionIsRefusedAndTheTurnGoesOn()

	/**
	 * A second question in the same run is refused and the first stays recorded.
	 *
	 * @return void
	 */
	public function testASecondQuestionInTheSameRunIsRefused(): void {
		$trace = new RunTraceCollector();
		$trace->recordQuestion(question: ['text' => 'First?', 'options' => [], 'allowOther' => true]);
		$guard = new TurnGuard();

		$result = (new AskPersonCall(turnGuard: $guard, trace: $trace, channel: null))->answer(arguments: ['question' => 'Second?']);

		$decoded = json_decode($result, true);
		$this->assertTrue($decoded['isError']);
		$this->assertSame('One question per run: wait for the answer to the first.', $decoded['result']['error']);
		$this->assertSame('First?', $trace->question()['text']);
		$this->assertFalse($guard->isStopped());
	}//end testASecondQuestionInTheSameRunIsRefused()

	/**
	 * The chat stream sees the call and its result, with the refusal flagged as an error.
	 *
	 * @return void
	 */
	public function testTheChatStreamSeesTheCallAndItsResult(): void {
		$calls = [];
		$results = [];
		$channel = new StreamYieldChannel();
		$channel->onToolCall(callback: static function (array $payload) use (&$calls): void {
			$calls[] = $payload;
		});
		$channel->onToolResult(callback: static function (array $payload) use (&$results): void {
			$results[] = $payload;
		});
		$call = new AskPersonCall(turnGuard: new TurnGuard(), trace: new RunTraceCollector(), channel: $channel);

		$call->answer(arguments: ['question' => 'Ready?']);
		$call->answer(arguments: ['question' => '']);

		$this->assertSame('hermiq.askPerson', $calls[0]['toolId']);
		$this->assertSame(['question' => 'Ready?'], $calls[0]['arguments']);
		$this->assertSame(
			['toolId' => 'hermiq.askPerson', 'result' => AskPersonCall::QUESTION_SENT, 'isError' => false],
			$results[0]
		);
		$this->assertSame('hermiq.askPerson', $results[1]['toolId']);
		$this->assertTrue($results[1]['isError']);
	}//end testTheChatStreamSeesTheCallAndItsResult()

	/**
	 * Without a trace a valid question still ends the turn.
	 *
	 * @return void
	 */
	public function testAValidQuestionWithoutATraceStillStopsTheTurn(): void {
		$guard = new TurnGuard();

		(new AskPersonCall(turnGuard: $guard, trace: null, channel: null))->answer(arguments: ['question' => 'Ready?']);

		$this->assertTrue($guard->isStopped());
	}//end testAValidQuestionWithoutATraceStillStopsTheTurn()
}//end class
