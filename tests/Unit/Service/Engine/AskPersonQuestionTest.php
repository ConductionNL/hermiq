<?php

/**
 * A question an agent asks a person is checked before it is asked.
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

use InvalidArgumentException;
use OCA\Hermiq\Service\Engine\AskPersonQuestion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The question and up to four suggested answers are limited in length, and a
 * question without suggestions always offers a free-text answer.
 */
#[CoversClass(AskPersonQuestion::class)]
final class AskPersonQuestionTest extends TestCase {

	/**
	 * A trimmed question with trimmed options keeps `allowOther` as asked.
	 *
	 * @return void
	 */
	public function testAValidQuestionIsTrimmedAndKept(): void {
		$question = new AskPersonQuestion(
			arguments: ['question' => '  Send it?  ', 'options' => [' yes ', 'no'], 'allowOther' => false]
		);

		self::assertSame(
			expected: ['text' => 'Send it?', 'options' => ['yes', 'no'], 'allowOther' => false],
			actual: $question->toArray()
		);
	}//end testAValidQuestionIsTrimmedAndKept()

	/**
	 * Without suggested answers a free-text answer is always offered.
	 *
	 * @return void
	 */
	public function testNoOptionsAlwaysAllowsOther(): void {
		$question = new AskPersonQuestion(arguments: ['question' => 'What now?']);

		self::assertSame(expected: [], actual: $question->options);
		self::assertTrue(condition: $question->allowOther);
	}//end testNoOptionsAlwaysAllowsOther()

	/**
	 * Only an explicit true offers free text next to suggested answers.
	 *
	 * @return void
	 */
	public function testAllowOtherNeedsAnExplicitTrue(): void {
		$yes = new AskPersonQuestion(arguments: ['question' => 'Q', 'options' => ['a'], 'allowOther' => true]);
		$truthy = new AskPersonQuestion(arguments: ['question' => 'Q', 'options' => ['a'], 'allowOther' => 'yes']);

		self::assertTrue(condition: $yes->allowOther);
		self::assertFalse(condition: $truthy->allowOther);
	}//end testAllowOtherNeedsAnExplicitTrue()

	/**
	 * The limits are inclusive: 500 characters, four options of 80 characters.
	 *
	 * @return void
	 */
	public function testTheLimitsThemselvesAreAllowed(): void {
		$option = str_repeat(string: 'é', times: AskPersonQuestion::MAX_OPTION);
		$question = new AskPersonQuestion(
			arguments: [
				'question' => str_repeat(string: 'é', times: AskPersonQuestion::MAX_QUESTION),
				'options' => [$option, $option, $option, $option],
			]
		);

		self::assertCount(expectedCount: 4, haystack: $question->options);
		self::assertSame(expected: AskPersonQuestion::MAX_QUESTION, actual: mb_strlen($question->text));
	}//end testTheLimitsThemselvesAreAllowed()

	/**
	 * Arguments that break a rule.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function brokenArguments(): array {
		return [
			'no question'              => [[], 'askPerson needs a question.'],
			'blank question'           => [['question' => '   '], 'askPerson needs a question.'],
			'non-text question'        => [['question' => 5], 'askPerson needs a question.'],
			'question too long'        => [['question' => str_repeat('x', 501)], 'The question is longer than 500 characters.'],
			'options not a list'       => [['question' => 'Q', 'options' => 'yes'], 'options must be a list of suggested answers.'],
			'too many options'         => [['question' => 'Q', 'options' => ['a', 'b', 'c', 'd', 'e']], 'Offer at most 4 suggested answers.'],
			'blank option'             => [['question' => 'Q', 'options' => ['a', ' ']], 'Each suggested answer is text of 1 to 80 characters.'],
			'non-text option'          => [['question' => 'Q', 'options' => [7]], 'Each suggested answer is text of 1 to 80 characters.'],
			'option too long'          => [['question' => 'Q', 'options' => [str_repeat('x', 81)]], 'Each suggested answer is text of 1 to 80 characters.'],
		];
	}

	/**
	 * A broken call is refused with the rule it broke.
	 *
	 * @param array<string, mixed> $arguments The decoded arguments.
	 * @param string               $message   The rule that is named.
	 *
	 * @return void
	 */
	#[DataProvider('brokenArguments')]
	public function testBrokenArgumentsAreRefusedWithTheRule(array $arguments, string $message): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: $message);

		new AskPersonQuestion(arguments: $arguments);
	}//end testBrokenArgumentsAreRefusedWithTheRule()
}//end class
