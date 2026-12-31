<?php

/**
 * Unit tests for StageResultMapper.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\StageResultMapper;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How the runner's answer becomes a stage result.
 *
 * @covers \OCA\Hermiq\Service\StageResultMapper
 */
final class StageResultMapperTest extends TestCase {

	/**
	 * A bare answer gets its exit code as a number and empty output and ref, and nothing else.
	 *
	 * @return void
	 */
	public function testABareAnswerIsCompletedWithDefaults(): void {
		$this->assertSame(
			expected: ['exitCode' => 2, 'output' => '', 'ref' => ''],
			actual: (new StageResultMapper())->map(body: '{"exitCode":"2"}')
		);
	}//end testABareAnswerIsCompletedWithDefaults()

	/**
	 * Collected files are kept as the runner sent them, and a push is normalised.
	 *
	 * @return void
	 */
	public function testFilesAreKeptAndThePushIsNormalised(): void {
		$body = json_encode(
			[
				'exitCode' => 0,
				'output'   => 'done',
				'ref'      => 'abc',
				'files'    => ['report.txt' => 'aGk='],
				'push'     => ['pushed' => 1, 'branch' => 'hermiq/run-1', 'files' => ['a' => 'x.php', 'b' => 'y.php']],
			]
		);

		$this->assertSame(
			expected: [
				'exitCode' => 0,
				'output'   => 'done',
				'ref'      => 'abc',
				'files'    => ['report.txt' => 'aGk='],
				'push'     => ['pushed' => true, 'branch' => 'hermiq/run-1', 'commit' => '', 'files' => ['x.php', 'y.php']],
			],
			actual: (new StageResultMapper())->map(body: (string)$body)
		);
	}//end testFilesAreKeptAndThePushIsNormalised()

	/**
	 * Files or a push that are not objects are left out.
	 *
	 * @return void
	 */
	public function testFilesAndPushThatAreNoObjectsAreLeftOut(): void {
		$result = (new StageResultMapper())->map(body: '{"exitCode":1,"files":"none","push":true}');

		$this->assertSame(expected: ['exitCode' => 1, 'output' => '', 'ref' => ''], actual: $result);
	}//end testFilesAndPushThatAreNoObjectsAreLeftOut()

	/**
	 * An answer that is not JSON, not an object, or has no exit code is refused.
	 *
	 * @return void
	 */
	public function testAnAnswerWithoutAnExitCodeIsRefused(): void {
		$mapper = new StageResultMapper();
		foreach (['not json', '"text"', '{"output":"x"}'] as $body) {
			try {
				$mapper->map(body: $body);
				$this->fail(message: 'refused: '.$body);
			} catch (RuntimeException $refused) {
				$this->assertSame(expected: 'The runner answered with something that is not a stage result.', actual: $refused->getMessage());
			}
		}
	}//end testAnAnswerWithoutAnExitCodeIsRefused()
}//end class
