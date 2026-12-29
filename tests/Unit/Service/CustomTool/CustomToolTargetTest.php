<?php

/**
 * Hermiq CustomToolTarget unit tests (what a custom tool runs, checked and normalised).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CustomTool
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
 * @spec exclude Validation helper of custom tool definitions, covered through their own specs.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CustomTool;

use InvalidArgumentException;
use OCA\Hermiq\Service\CustomTool\CustomToolTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CustomToolTarget.
 */
class CustomToolTargetTest extends TestCase {

	/**
	 * A flow target keeps only its type and trimmed flow id.
	 *
	 * @return void
	 */
	public function testFlowTargetKeepsTypeAndFlowId(): void {
		$target = (new CustomToolTarget())->normalise(['type' => 'flow', 'flowId' => ' f-1 ', 'extra' => 'dropped']);

		$this->assertSame(['type' => 'flow', 'flowId' => 'f-1'], $target);
	}//end testFlowTargetKeepsTypeAndFlowId()

	/**
	 * Targets that are refused, with the message naming the field to fix.
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public static function refusedTargets(): array {
		return [
			'not an array'      => ['flow', 'target: choose a flow or an integriq source'],
			'unknown type'      => [['type' => 'sql'], 'target.type: must be flow or integriq'],
			'flow without id'   => [['type' => 'flow', 'flowId' => '  '], 'target.flowId'],
			'no source'         => [['type' => 'integriq', 'method' => 'GET', 'path' => '/a'], 'target.source'],
			'bad method'        => [['type' => 'integriq', 'source' => 's', 'method' => 'TRACE', 'path' => '/a'], 'target.method'],
			'relative path'     => [['type' => 'integriq', 'source' => 's', 'method' => 'GET', 'path' => 'a'], 'target.path'],
			'absolute url path' => [['type' => 'integriq', 'source' => 's', 'method' => 'GET', 'path' => '/x://y'], 'target.path'],
			'body not json'     => [['type' => 'integriq', 'source' => 's', 'method' => 'POST', 'path' => '/a', 'bodyTemplate' => '{oops'], 'target.bodyTemplate'],
			'callback with get' => [['type' => 'integriq', 'source' => 's', 'method' => 'GET', 'path' => '/a', 'waitForCallback' => true], 'target.waitForCallback'],
		];
	}//end refusedTargets()

	/**
	 * Each refused target throws an invalid argument error naming the problem.
	 *
	 * @param mixed  $raw      The raw target.
	 * @param string $expected The start of the expected message.
	 *
	 * @return void
	 */
	#[DataProvider('refusedTargets')]
	public function testRefusesBadTargets(mixed $raw, string $expected): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/^' . preg_quote($expected, '/') . '/');

		(new CustomToolTarget())->normalise($raw);
	}//end testRefusesBadTargets()

	/**
	 * An integriq target upper-cases the method, trims the text and keeps a JSON body template with input placeholders.
	 *
	 * @return void
	 */
	public function testIntegriqTargetIsNormalised(): void {
		$target = (new CustomToolTarget())->normalise(
			[
				'type'         => 'integriq',
				'source'       => ' crm ',
				'method'       => 'post',
				'path'         => '/contacts',
				'bodyTemplate' => '{"name": {{input.name}} }',
			]
		);

		$this->assertSame(
			['type' => 'integriq', 'source' => 'crm', 'method' => 'POST', 'path' => '/contacts', 'bodyTemplate' => '{"name": {{input.name}} }'],
			$target
		);
	}//end testIntegriqTargetIsNormalised()

	/**
	 * Waiting for a callback is kept with its deadline only when the deadline is a whole number in range.
	 *
	 * @return void
	 */
	public function testCallbackDeadlineIsKeptOnlyWhenValid(): void {
		$base   = ['type' => 'integriq', 'source' => 's', 'method' => 'PUT', 'path' => '/a', 'waitForCallback' => true];
		$target = new CustomToolTarget();

		$kept = $target->normalise($base + ['deadlineHours' => '2']);
		$this->assertTrue($kept['waitForCallback']);
		$this->assertSame(2, $kept['deadlineHours']);
		$this->assertArrayNotHasKey('deadlineHours', $target->normalise($base + ['deadlineHours' => 0]));
		$this->assertArrayNotHasKey('deadlineHours', $target->normalise($base + ['deadlineHours' => 'soon']));
		$this->assertTrue($target->normalise($base)['waitForCallback']);
		$this->assertArrayNotHasKey('waitForCallback', $target->normalise(['waitForCallback' => 'yes'] + $base));
	}//end testCallbackDeadlineIsKeptOnlyWhenValid()
}//end class
