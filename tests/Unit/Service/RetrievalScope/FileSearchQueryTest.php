<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\RetrievalScope
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\RetrievalScope;

use OCA\Hermiq\Service\RetrievalScope\FileSearchAnd;
use OCA\Hermiq\Service\RetrievalScope\FileSearchComparison;
use OCA\Hermiq\Service\RetrievalScope\FileSearchQuery;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The file search query value objects handed to Nextcloud's file search.
 */
#[CoversClass(\OCA\Hermiq\Service\RetrievalScope\FileSearchAnd::class)]
#[CoversClass(\OCA\Hermiq\Service\RetrievalScope\FileSearchComparison::class)]
#[CoversClass(\OCA\Hermiq\Service\RetrievalScope\FileSearchQuery::class)]
class FileSearchQueryTest extends TestCase {

	/**
	 * The comparison and the AND keep their parts and their query hints.
	 *
	 * @return void
	 */
	public function testOperatorsKeepTheirPartsAndHints(): void {
		$comparison = new FileSearchComparison(type: 'eq', field: 'systemtag', value: 'tag-1');
		$and = new FileSearchAnd(arguments: [$comparison]);

		$this->assertSame('', $comparison->getExtra());
		$this->assertSame('fallback', $comparison->getQueryHint(name: 'h', default: 'fallback'));
		$comparison->setQueryHint(name: 'h', value: true);
		$this->assertTrue($comparison->getQueryHint(name: 'h', default: 'fallback'));

		$this->assertSame(ISearchBinaryOperator::OPERATOR_AND, $and->getType());
		$this->assertSame([$comparison], $and->getArguments());
		$this->assertNull($and->getQueryHint(name: 'h', default: null));
		$and->setQueryHint(name: 'h', value: 'x');
		$this->assertSame('x', $and->getQueryHint(name: 'h', default: null));
	}//end testOperatorsKeepTheirPartsAndHints()

	/**
	 * The query starts at the top, unordered, selecting every field, for the user.
	 *
	 * @return void
	 */
	public function testTheQueryHasNoOffsetOrderOrFieldSelection(): void {
		$user = $this->createMock(IUser::class);
		$and = new FileSearchAnd(arguments: []);
		$query = new FileSearchQuery(operation: $and, limit: 25, user: $user);

		$this->assertSame($and, $query->getSearchOperation());
		$this->assertSame(25, $query->getLimit());
		$this->assertSame(0, $query->getOffset());
		$this->assertSame([], $query->getOrder());
		$this->assertSame($user, $query->getUser());
		$this->assertFalse($query->limitToHome());
		$this->assertSame([], $query->getSelectFields());
	}//end testTheQueryHasNoOffsetOrderOrFieldSelection()
}//end class
