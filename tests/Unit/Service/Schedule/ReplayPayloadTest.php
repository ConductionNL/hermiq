<?php

/**
 * ReplayPayloadTest
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Schedule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Schedule;

use OCA\Hermiq\Service\Schedule\ReplayPayload;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for ReplayPayload.
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
 */
class ReplayPayloadTest extends TestCase {

	/**
	 * The payload pairs the original trace with the replay and the diff.
	 *
	 * @return void
	 */
	public function testBuildShapesOriginalReplayAndDiff(): void {
		$payload = (new ReplayPayload())->build(
			scheduleId: 'sch-1',
			runId: 'run-9',
			originalTrace: ['status' => 'ok', 'steps' => [['tool' => 'a']], 'summary' => 'old'],
			replay: ['status' => 'ok', 'steps' => [['tool' => 'b']], 'summary' => 'new', 'diff' => ['changed' => true]]
		);

		self::assertSame('ok', $payload['status']);
		self::assertSame('sch-1', $payload['scheduleId']);
		self::assertSame('run-9', $payload['replayOf']);
		self::assertSame(['status' => 'ok', 'steps' => [['tool' => 'a']], 'summary' => 'old'], $payload['original']);
		self::assertSame(['status' => 'ok', 'steps' => [['tool' => 'b']], 'summary' => 'new'], $payload['replay']);
		self::assertSame(['changed' => true], $payload['diff']);

	}//end testBuildShapesOriginalReplayAndDiff()

	/**
	 * A trace without status, steps or summary yields null and empty defaults.
	 *
	 * @return void
	 */
	public function testBuildDefaultsMissingOriginalFields(): void {
		$payload = (new ReplayPayload())->build('s', 'r', [], ['status' => 'error', 'steps' => [], 'summary' => '', 'diff' => []]);

		self::assertSame(['status' => null, 'steps' => [], 'summary' => null], $payload['original']);

	}//end testBuildDefaultsMissingOriginalFields()

	/**
	 * The recorded prompt is returned as is.
	 *
	 * @return void
	 */
	public function testOriginalPromptReturnsRecordedPrompt(): void {
		self::assertSame('hello', (new ReplayPayload())->originalPrompt(['prompt' => 'hello']));

	}//end testOriginalPromptReturnsRecordedPrompt()

	/**
	 * A missing, empty or non-string prompt refuses the replay.
	 *
	 * @return void
	 */
	public function testOriginalPromptRefusesMissingOrEmpty(): void {
		foreach ([[], ['prompt' => ''], ['prompt' => 5]] as $trace) {
			try {
				(new ReplayPayload())->originalPrompt($trace);
				self::fail('Expected a RuntimeException.');
			} catch (RuntimeException $e) {
				self::assertStringContainsString('not available for replay', $e->getMessage());
			}
		}

	}//end testOriginalPromptRefusesMissingOrEmpty()
}//end class
