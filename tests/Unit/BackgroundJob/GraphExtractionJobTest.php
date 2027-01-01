<?php

/**
 * Hermiq graph extraction job: runs one extraction batch as its user.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\BackgroundJob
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
 * @spec openspec/specs/knowledge-graph/spec.md#requirement-extraction-runs-as-the-acting-user-in-audited-background-jobs
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\BackgroundJob;

use OCA\Hermiq\BackgroundJob\GraphExtractionJob;
use OCA\Hermiq\Kernel\Contracts\GraphExtractionServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the graph extraction job.
 */
#[CoversClass(GraphExtractionJob::class)]
class GraphExtractionJobTest extends TestCase {

	/**
	 * Run the job's batch with the given argument against an extraction double.
	 *
	 * @param mixed                      $argument   The job argument.
	 * @param GraphExtractionServiceInterface $extraction The extraction double.
	 *
	 * @return void
	 */
	private function runWith(mixed $argument, GraphExtractionServiceInterface $extraction): void {
		$time = $this->createStub(type: ITimeFactory::class);
		$job  = new class ($time, $extraction) extends GraphExtractionJob {

			/**
			 * Expose the protected batch run.
			 *
			 * @param mixed $argument The job argument.
			 *
			 * @return void
			 */
			public function runBatch(mixed $argument): void {
				$this->run(argument: $argument);
			}//end runBatch()
		};

		$job->runBatch($argument);
	}//end runWith()

	/**
	 * A batch with a user and sources extracts them as that user, with the sources re-indexed.
	 *
	 * @return void
	 */
	public function testABatchExtractsItsSourcesAsItsUser(): void {
		$extraction = $this->createMock(type: GraphExtractionServiceInterface::class);
		$extraction->expects($this->once())
			->method('extract')
			->with('alice', ['c-1', 'c-2'])
			->willReturn([]);

		$this->runWith(argument: ['userId' => 'alice', 'sources' => [3 => 'c-1', 7 => 'c-2']], extraction: $extraction);
	}//end testABatchExtractsItsSourcesAsItsUser()

	/**
	 * Arguments that are not a full batch extract nothing.
	 *
	 * @param mixed $argument The malformed argument.
	 *
	 * @return void
	 */
	#[DataProvider('malformedArguments')]
	public function testAMalformedBatchExtractsNothing(mixed $argument): void {
		$extraction = $this->createMock(type: GraphExtractionServiceInterface::class);
		$extraction->expects($this->never())->method('extract');

		$this->runWith(argument: $argument, extraction: $extraction);
	}//end testAMalformedBatchExtractsNothing()

	/**
	 * Arguments the job must ignore.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformedArguments(): array {
		return [
			'not an array'      => ['alice'],
			'null'              => [null],
			'no user'           => [['sources' => ['c-1']]],
			'empty user'        => [['userId' => '', 'sources' => ['c-1']]],
			'no sources'        => [['userId' => 'alice']],
			'sources not array' => [['userId' => 'alice', 'sources' => 'c-1']],
			'empty sources'     => [['userId' => 'alice', 'sources' => []]],
		];
	}//end malformedArguments()
}//end class
