<?php

/**
 * Unit tests for FileSearchAnd.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\RetrievalScope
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
 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\RetrievalScope;

use OCA\Hermiq\Service\RetrievalScope\FileSearchAnd;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchOperator;
use PHPUnit\Framework\TestCase;

/**
 * An AND of file search conditions: always AND, its conditions as given, and its own query hints.
 *
 * @covers \OCA\Hermiq\Service\RetrievalScope\FileSearchAnd
 *
 * @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
 */
final class FileSearchAndTest extends TestCase {

	/**
	 * The operator is AND whatever the conditions are.
	 *
	 * @return void
	 */
	public function testTheOperatorIsAlwaysAnd(): void {
		$this->assertSame(ISearchBinaryOperator::OPERATOR_AND, (new FileSearchAnd([]))->getType());
		$this->assertSame(
			ISearchBinaryOperator::OPERATOR_AND,
			(new FileSearchAnd([$this->createMock(ISearchOperator::class)]))->getType()
		);
	}

	/**
	 * The conditions come back as given, in order.
	 *
	 * @return void
	 */
	public function testTheConditionsComeBackAsGivenInOrder(): void {
		$first  = $this->createMock(ISearchOperator::class);
		$second = $this->createMock(ISearchOperator::class);

		$and = new FileSearchAnd([$first, $second]);

		$this->assertSame([$first, $second], $and->getArguments());
		$this->assertSame([], (new FileSearchAnd([]))->getArguments());
	}

	/**
	 * A hint that was never set answers its default; a set hint answers its value, also a falsy one.
	 *
	 * @return void
	 */
	public function testAHintAnswersItsDefaultUntilItIsSet(): void {
		$and = new FileSearchAnd([]);

		$this->assertSame('fallback', $and->getQueryHint('limit', 'fallback'));

		$and->setQueryHint('limit', 25);
		$and->setQueryHint('lazy', false);

		$this->assertSame(25, $and->getQueryHint('limit', 'fallback'));
		$this->assertFalse($and->getQueryHint('lazy', true));
		$this->assertSame('fallback', $and->getQueryHint('other', 'fallback'));
	}

	/**
	 * Hints belong to one operator, not to all of them.
	 *
	 * @return void
	 */
	public function testHintsAreNotSharedBetweenOperators(): void {
		$one = new FileSearchAnd([]);
		$two = new FileSearchAnd([]);

		$one->setQueryHint('limit', 5);

		$this->assertSame('none', $two->getQueryHint('limit', 'none'));
	}
}
