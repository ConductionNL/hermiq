<?php

/**
 * Unit tests for QuestionTerms.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Search-term helper of the public chat, no functional requirement of its own.
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\QuestionTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A question becomes its longest meaningful words, and found items are ranked by how many words found them.
 *
 * @covers \OCA\Hermiq\Service\PublicChat\QuestionTerms
 */
class QuestionTermsTest extends TestCase {

	/**
	 * Questions with the terms they are searched on.
	 *
	 * @return array<string, array{0: string, 1: array<int, string>}>
	 */
	public static function questions(): array {
		return [
			'a Dutch sentence keeps only its subject'      => ['Wat staat er over de afvalkalender?', ['afvalkalender']],
			'an English sentence keeps only its subject'   => ['What can you tell me about parking permits?', ['parking', 'permits']],
			'longest word first'                           => [
				'Zoek openingstijden gemeentehuis bibliotheek',
				['openingstijden', 'gemeentehuis', 'bibliotheek', 'zoek'],
			],
			'at most four terms'                           => ['aaaa bbbbb cccccc ddddddd eeeeeee fffffffff', ['fffffffff', 'ddddddd', 'eeeeeee', 'cccccc']],
			'equal lengths keep the order asked'           => ['tiger lions', ['tiger', 'lions']],
			'equal lengths keep the order asked, reversed' => ['lions tiger', ['lions', 'tiger']],
			'a repeated word is one term'                  => ['kalender kalender kalender', ['kalender']],
			'the question is lower-cased'                  => ['AFVAL', ['afval']],
			'letters and digits only split words'          => ['Café-menu 2026', ['café', 'menu', '2026']],
			'words under three letters are dropped'        => ['is er een ok', []],
		];
	}//end questions()

	/**
	 * The terms of a question are its longest meaningful words, at most four.
	 *
	 * @param string             $question The question.
	 * @param array<int, string> $expected The terms; empty means the question is searched as asked.
	 *
	 * @return void
	 */
	#[DataProvider('questions')]
	public function testTheTermsOfAQuestion(string $question, array $expected): void {
		if ($expected === []) {
			// Only short or question words: the trimmed question is searched as asked.
			$expected = [trim($question)];
		}

		self::assertSame($expected, (new QuestionTerms())->termsOf($question));
	}//end testTheTermsOfAQuestion()

	/**
	 * A question of only question words is searched as it was asked, trimmed.
	 *
	 * @return void
	 */
	public function testAQuestionOfOnlyQuestionWordsIsSearchedAsAsked(): void {
		self::assertSame(['Hoe dan?'], (new QuestionTerms())->termsOf('  Hoe dan?  '));
		self::assertSame([''], (new QuestionTerms())->termsOf(''));
	}//end testAQuestionOfOnlyQuestionWordsIsSearchedAsAsked()

	/**
	 * The search never asks for more than the maximum number of words.
	 *
	 * @return void
	 */
	public function testNeverMoreThanTheMaximumNumberOfTerms(): void {
		$terms = (new QuestionTerms())->termsOf('alpha bravo charlie delta echo foxtrot golf hotel');

		self::assertCount(QuestionTerms::MAX_TERMS, $terms);
	}//end testNeverMoreThanTheMaximumNumberOfTerms()

	/**
	 * Items found by more words come first.
	 *
	 * @return void
	 */
	public function testItemsFoundByMoreWordsComeFirst(): void {
		$items = ['a' => ['id' => 'a'], 'b' => ['id' => 'b'], 'c' => ['id' => 'c']];

		$ranked = (new QuestionTerms())->rankByHits($items, ['a' => 1, 'b' => 3, 'c' => 2]);

		self::assertSame([['id' => 'b'], ['id' => 'c'], ['id' => 'a']], $ranked);
	}//end testItemsFoundByMoreWordsComeFirst()

	/**
	 * Equal hits keep the order the items were found in, and an item without hits counts zero.
	 *
	 * @return void
	 */
	public function testTiesKeepTheOrderFoundAndMissingHitsCountZero(): void {
		$items = ['a' => ['id' => 'a'], 'b' => ['id' => 'b'], 'c' => ['id' => 'c'], 'd' => ['id' => 'd']];

		$ranked = (new QuestionTerms())->rankByHits($items, ['c' => 1, 'a' => 1]);

		self::assertSame([['id' => 'a'], ['id' => 'c'], ['id' => 'b'], ['id' => 'd']], $ranked);
	}//end testTiesKeepTheOrderFoundAndMissingHitsCountZero()

	/**
	 * Nothing found ranks to nothing, and the result is a list.
	 *
	 * @return void
	 */
	public function testNothingFoundRanksToNothing(): void {
		self::assertSame([], (new QuestionTerms())->rankByHits([], []));
		self::assertTrue(array_is_list((new QuestionTerms())->rankByHits(['x' => ['id' => 'x']], [])));
	}//end testNothingFoundRanksToNothing()
}//end class
