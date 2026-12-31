<?php

/**
 * QuestionTerms keeps words of three letters or more.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\PublicChat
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
 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\PublicChat;

use OCA\Hermiq\Service\PublicChat\QuestionTerms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Search terms out of a question.
 */
#[CoversClass(\OCA\Hermiq\Service\PublicChat\QuestionTerms::class)]
final class QuestionTermsTest extends TestCase {

	/**
	 * A word of exactly three letters is a term; two letters is too short.
	 */
	public function testTheMinimumLengthIsInclusive(): void {
		$terms = new QuestionTerms();

		$this->assertSame(['abc', 'xyz'], $terms->termsOf(question: 'abc xyz'));
		$this->assertSame(['cde'], $terms->termsOf(question: 'ab cde'));
	}//end testTheMinimumLengthIsInclusive()

	/**
	 * Stop words are dropped; a question of only stop words is searched as written.
	 */
	public function testStopWordsAreDropped(): void {
		$terms = new QuestionTerms();

		$this->assertSame(['paspoort', 'vind'], $terms->termsOf(question: 'Hoe vind ik het paspoort'));
		$this->assertSame(['Hoe is het'], $terms->termsOf(question: 'Hoe is het'));
	}//end testStopWordsAreDropped()
}//end class
