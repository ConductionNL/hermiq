<?php

/**
 * Hermiq tool call runner: runs a turn's tool calls up to its cap.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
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
 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-2-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use OCA\Hermiq\Service\Llm\ToolCallRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the tool call runner.
 */
#[CoversClass(ToolCallRunner::class)]
class ToolCallRunnerTest extends TestCase {

	/**
	 * Every call within the cap runs through the executor and keeps its id and name.
	 *
	 * @return void
	 */
	public function testEachCallWithinTheCapRunsThroughTheExecutor(): void {
		$seen   = [];
		$runner = new ToolCallRunner(
			toolExecutor: static function (string $name, array $args) use (&$seen): string {
				$seen[] = [$name, $args];
				return 'ran-'.$name;
			},
			cap: 5,
		);

		$results = $runner->run(toolCalls: [
			['id' => 'c1', 'name' => 'search', 'args' => ['q' => 'a']],
			['id' => 'c2', 'name' => 'read', 'args' => []],
		]);

		$this->assertSame(
			expected: [
				['tool_call_id' => 'c1', 'name' => 'search', 'content' => 'ran-search'],
				['tool_call_id' => 'c2', 'name' => 'read', 'content' => 'ran-read'],
			],
			actual: $results
		);
		$this->assertSame(expected: [['search', ['q' => 'a']], ['read', []]], actual: $seen);
		$this->assertFalse(condition: $runner->exhausted());
	}//end testEachCallWithinTheCapRunsThroughTheExecutor()

	/**
	 * A call past the cap is answered with the limit error and never reaches the executor.
	 *
	 * @return void
	 */
	public function testCallsPastTheCapGetTheLimitErrorAndAreNotExecuted(): void {
		$executed = 0;
		$runner   = new ToolCallRunner(
			toolExecutor: static function (string $name, array $args) use (&$executed): string {
				$executed++;
				return 'ok';
			},
			cap: 1,
		);

		$results = $runner->run(toolCalls: [
			['id' => 'c1', 'name' => 'a', 'args' => []],
			['id' => 'c2', 'name' => 'b', 'args' => []],
			['id' => 'c3', 'name' => 'c', 'args' => []],
		]);

		$this->assertSame(expected: 1, actual: $executed);
		$this->assertSame(expected: 'ok', actual: $results[0]['content']);

		$limit = '{"isError":true,"result":{"error":"Tool call limit reached for this turn"}}';
		$this->assertSame(expected: $limit, actual: $results[1]['content']);
		$this->assertSame(expected: $limit, actual: $results[2]['content']);
		$this->assertSame(expected: 'c3', actual: $results[2]['tool_call_id']);
		$this->assertSame(expected: 'c', actual: $results[2]['name']);
	}//end testCallsPastTheCapGetTheLimitErrorAndAreNotExecuted()

	/**
	 * The count carries across run() calls, and exhausted() turns true exactly at the cap.
	 *
	 * @return void
	 */
	public function testTheCountCarriesAcrossRunsAndExhaustsAtTheCap(): void {
		$runner = new ToolCallRunner(toolExecutor: static fn (string $name, array $args): string => 'ok', cap: 2);

		$this->assertFalse(condition: $runner->exhausted());
		$runner->run(toolCalls: [['id' => 'c1', 'name' => 'a', 'args' => []]]);
		$this->assertFalse(condition: $runner->exhausted());
		$runner->run(toolCalls: [['id' => 'c2', 'name' => 'b', 'args' => []]]);
		$this->assertTrue(condition: $runner->exhausted());

		$after = $runner->run(toolCalls: [['id' => 'c3', 'name' => 'c', 'args' => []]]);
		$this->assertStringContainsString(needle: 'Tool call limit reached', haystack: $after[0]['content']);
	}//end testTheCountCarriesAcrossRunsAndExhaustsAtTheCap()

	/**
	 * A cap of zero refuses every call at once, and a non-string executor result is cast to text.
	 *
	 * @return void
	 */
	public function testAZeroCapRefusesEverythingAndResultsAreCastToText(): void {
		$zero = new ToolCallRunner(toolExecutor: static fn (string $name, array $args): string => 'never', cap: 0);
		$this->assertTrue(condition: $zero->exhausted());
		$this->assertStringContainsString(
			needle: 'Tool call limit reached',
			haystack: $zero->run(toolCalls: [['id' => 'c1', 'name' => 'a', 'args' => []]])[0]['content']
		);

		$cast = new ToolCallRunner(toolExecutor: static fn (string $name, array $args): int => 42, cap: 1);
		$this->assertSame(
			expected: '42',
			actual: $cast->run(toolCalls: [['id' => 'c1', 'name' => 'a', 'args' => []]])[0]['content']
		);
	}//end testAZeroCapRefusesEverythingAndResultsAreCastToText()
}//end class
