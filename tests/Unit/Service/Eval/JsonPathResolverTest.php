<?php

/**
 * Unit tests for JsonPathResolver (the jsonPathEquals eval expectation).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Eval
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
 * @spec openspec/specs/agent-evals/spec.md#requirement-deterministic-scoring
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Eval;

use OCA\Hermiq\Service\Eval\JsonPathResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Eval\JsonPathResolver::class)]
class JsonPathResolverTest extends TestCase {

	/**
	 * Sample decoded JSON.
	 *
	 * @return array<string, mixed>
	 */
	private function data(): array {
		return [
			'result' => ['status' => 'ok', 'count' => 3, 'done' => true, 'none' => null],
			'items'  => [['name' => 'first', 'tags' => ['a', 'b']], ['name' => 'second']],
			'grid'   => [[1, 2], [3, 4]],
		];
	}//end data()

	/**
	 * Dotted and bracketed paths, with and without a leading `$.`, read scalars as strings.
	 *
	 * @return void
	 */
	public function testReadsScalarsAtDottedAndBracketedPaths(): void {
		$resolver = new JsonPathResolver();
		self::assertSame(expected: 'ok', actual: $resolver->valueAt(data: $this->data(), path: 'result.status'));
		self::assertSame(expected: 'ok', actual: $resolver->valueAt(data: $this->data(), path: '$.result.status'));
		self::assertSame(expected: '3', actual: $resolver->valueAt(data: $this->data(), path: 'result.count'));
		self::assertSame(expected: '1', actual: $resolver->valueAt(data: $this->data(), path: 'result.done'));
		self::assertSame(expected: 'first', actual: $resolver->valueAt(data: $this->data(), path: 'items[0].name'));
		self::assertSame(expected: 'b', actual: $resolver->valueAt(data: $this->data(), path: 'items[0].tags[1]'));
		self::assertSame(expected: '4', actual: $resolver->valueAt(data: $this->data(), path: 'grid[1][1]'));
	}//end testReadsScalarsAtDottedAndBracketedPaths()

	/**
	 * A non-scalar value (array or null) compares as its JSON encoding.
	 *
	 * @return void
	 */
	public function testEncodesNonScalarsAsJson(): void {
		$resolver = new JsonPathResolver();
		self::assertSame(expected: '["a","b"]', actual: $resolver->valueAt(data: $this->data(), path: 'items[0].tags'));
		self::assertSame(expected: 'null', actual: $resolver->valueAt(data: $this->data(), path: 'result.none'));
	}//end testEncodesNonScalarsAsJson()

	/**
	 * A path that does not resolve, or an empty one, gives null.
	 *
	 * @return void
	 */
	public function testUnresolvedOrEmptyPathGivesNull(): void {
		$resolver = new JsonPathResolver();
		self::assertNull(actual: $resolver->valueAt(data: $this->data(), path: 'missing.key'));
		self::assertNull(actual: $resolver->valueAt(data: $this->data(), path: 'items[5].name'));
		self::assertNull(actual: $resolver->valueAt(data: $this->data(), path: 'result.status.deeper'));
		self::assertNull(actual: $resolver->valueAt(data: $this->data(), path: ''));
		self::assertNull(actual: $resolver->valueAt(data: $this->data(), path: '$.'));
		self::assertSame(expected: [false, null], actual: $resolver->resolve(data: $this->data(), path: 'nope'));
	}//end testUnresolvedOrEmptyPathGivesNull()
}//end class
