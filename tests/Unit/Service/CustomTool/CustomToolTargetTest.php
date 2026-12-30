<?php

/**
 * Unit tests for CustomToolTarget: how a custom tool's flow or integriq target is normalised and refused.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CustomTool
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */
declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CustomTool;

use InvalidArgumentException;
use OCA\Hermiq\Service\CustomTool\CustomToolTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A custom tool's target is a flow or an integriq call: what each keeps, and each refusal.
 */
class CustomToolTargetTest extends TestCase {

	/**
	 * A flow target keeps only its trimmed flow id.
	 *
	 * @return void
	 */
	public function testFlowTargetKeepsTheTrimmedFlowId(): void {
		$target = (new CustomToolTarget())->normalise(['type' => 'flow', 'flowId' => '  f-1 ', 'source' => 'ignored']);

		$this->assertSame(['type' => 'flow', 'flowId' => 'f-1'], $target);
	}//end testFlowTargetKeepsTheTrimmedFlowId()

	/**
	 * An integriq target upper-cases the method and keeps a JSON body with placeholders.
	 *
	 * @return void
	 */
	public function testIntegriqTargetWithBodyAndCallback(): void {
		$target = (new CustomToolTarget())->normalise(
			[
				'type'            => 'integriq',
				'source'          => ' crm ',
				'method'          => 'post',
				'path'            => '/cases',
				'bodyTemplate'    => '{"id": {{ input.caseId }}}',
				'waitForCallback' => true,
				'deadlineHours'   => '24',
			]
		);

		$this->assertSame(
			[
				'type'            => 'integriq',
				'source'          => 'crm',
				'method'          => 'POST',
				'path'            => '/cases',
				'bodyTemplate'    => '{"id": {{ input.caseId }}}',
				'waitForCallback' => true,
				'deadlineHours'   => 24,
			],
			$target
		);
	}//end testIntegriqTargetWithBodyAndCallback()

	/**
	 * A deadline outside 1 to 168 hours is dropped, the wait is kept; no wait means no callback keys.
	 *
	 * @return void
	 */
	public function testDeadlineOutOfRangeIsDroppedAndNoWaitAddsNothing(): void {
		$base = ['type' => 'integriq', 'source' => 's', 'method' => 'PUT', 'path' => '/x'];

		$late = (new CustomToolTarget())->normalise($base + ['waitForCallback' => true, 'deadlineHours' => 169]);
		$this->assertTrue($late['waitForCallback']);
		$this->assertArrayNotHasKey('deadlineHours', $late);

		$max = (new CustomToolTarget())->normalise($base + ['waitForCallback' => true, 'deadlineHours' => 168]);
		$this->assertSame(168, $max['deadlineHours']);

		$noWait = (new CustomToolTarget())->normalise($base + ['waitForCallback' => 'yes', 'deadlineHours' => 5]);
		$this->assertSame(['type' => 'integriq', 'source' => 's', 'method' => 'PUT', 'path' => '/x'], $noWait);
	}//end testDeadlineOutOfRangeIsDroppedAndNoWaitAddsNothing()

	/**
	 * Every refused target, with the field its message names.
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public static function refusedTargets(): array {
		$ok = ['type' => 'integriq', 'source' => 's', 'method' => 'GET', 'path' => '/x'];
		return [
			'not an array'          => ['flow', 'target: choose'],
			'unknown type'          => [['type' => 'http'], 'target.type:'],
			'flow without id'       => [['type' => 'flow', 'flowId' => '  '], 'target.flowId:'],
			'integriq no source'    => [['source' => ''] + $ok, 'target.source:'],
			'unknown method'        => [['method' => 'HEAD'] + $ok, 'target.method:'],
			'relative path'         => [['path' => 'x'] + $ok, 'target.path:'],
			'url as path'           => [['path' => '/https://evil'] + $ok, 'target.path:'],
			'body not json'         => [['bodyTemplate' => '{id: 1}'] + $ok, 'target.bodyTemplate:'],
			'callback with GET'     => [['waitForCallback' => true] + $ok, 'target.waitForCallback:'],
		];
	}//end refusedTargets()

	/**
	 * A refused target throws with its field named.
	 *
	 * @param mixed  $raw    The target as posted.
	 * @param string $prefix The start of the message.
	 *
	 * @return void
	 */
	#[DataProvider('refusedTargets')]
	public function testRefusedTargets(mixed $raw, string $prefix): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($prefix);

		(new CustomToolTarget())->normalise($raw);
	}//end testRefusedTargets()

	/**
	 * A deadline of zero or one that is not a number is dropped, the wait is kept; a wait without a deadline stays a wait.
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
	}//end testCallbackDeadlineIsKeptOnlyWhenValid()
}//end class
