<?php

/**
 * Unit tests for HandoffResultJob.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-finished-handoff-returns-its-result-as-a-new-turn-in-the-same-conversation-req-handoff-002
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\HandoffResultJob;
use OCA\Hermiq\Service\Handoff\HandoffDelivery;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The job delivers the handoff its argument names, and only a string id counts as a name.
 *
 * @covers \OCA\Hermiq\BackgroundJob\HandoffResultJob
 */
class HandoffResultJobTest extends TestCase {

	/**
	 * Run the job's protected run() with an argument.
	 *
	 * @param HandoffDelivery $delivery The delivery.
	 * @param mixed           $argument The queued argument.
	 *
	 * @return void
	 */
	private function runJob(HandoffDelivery $delivery, mixed $argument): void {
		$job = new HandoffResultJob(time: $this->createMock(ITimeFactory::class), delivery: $delivery);
		(new ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}//end runJob()

	/**
	 * The handoff the argument names is delivered.
	 *
	 * @return void
	 */
	public function testTheNamedHandoffIsDelivered(): void {
		$delivery = $this->createMock(HandoffDelivery::class);
		$delivery->expects(self::once())->method('deliver')->with('handoff-7');

		$this->runJob(delivery: $delivery, argument: ['handoffId' => 'handoff-7', 'extra' => 'ignored']);
	}//end testTheNamedHandoffIsDelivered()

	/**
	 * An argument that does not name a handoff by a string id is delivered as an empty id.
	 *
	 * @param mixed $argument The malformed argument.
	 *
	 * @return void
	 */
	#[DataProvider('malformedArguments')]
	public function testAMalformedArgumentIsDeliveredAsAnEmptyId(mixed $argument): void {
		$delivery = $this->createMock(HandoffDelivery::class);
		$delivery->expects(self::once())->method('deliver')->with('');

		$this->runJob(delivery: $delivery, argument: $argument);
	}//end testAMalformedArgumentIsDeliveredAsAnEmptyId()

	/**
	 * Arguments a JSON round-trip could hand the job that do not name a handoff.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function malformedArguments(): array {
		return [
			'null'            => [null],
			'a bare string'   => ['handoff-7'],
			'no handoff id'   => [['other' => 'x']],
			'a numeric id'    => [['handoffId' => 7]],
			'a null id'       => [['handoffId' => null]],
			'a nested id'     => [['handoffId' => ['handoff-7']]],
		];
	}//end malformedArguments()
}//end class
