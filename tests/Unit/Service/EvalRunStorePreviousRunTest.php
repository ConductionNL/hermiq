<?php

/**
 * Unit tests for EvalRunStore::findPreviousCompletedRun.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTime;
use OCA\Hermiq\Service\EvalRunStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The regression gate compares a run with the newest completed run of the same dataset and agent.
 */
#[CoversClass(\OCA\Hermiq\Service\EvalRunStore::class)]
class EvalRunStorePreviousRunTest extends TestCase {

	/**
	 * The mocked object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * The store under test.
	 *
	 * @var EvalRunStore
	 */
	private EvalRunStore $store;

	/**
	 * Build the store on a chainable object service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->store = new EvalRunStore(objectService: $this->objectService, logger: $this->createMock(LoggerInterface::class));
	}//end setUp()

	/**
	 * A stored run.
	 *
	 * @param array<string, string> $data    The run's data.
	 * @param string|null           $created The creation time, or null for none.
	 *
	 * @return ObjectEntity The run.
	 */
	private function makeRun(array $data, ?string $created): ObjectEntity {
		$object = new ObjectEntity();
		$object->setObject($data);
		if ($created !== null) {
			$object->setCreated(new DateTime($created));
		}

		return $object;
	}//end makeRun()

	/**
	 * Only a completed run of the same dataset and agent is a baseline, and the newest one wins.
	 *
	 * @return void
	 */
	public function testNewestCompletedRunOfTheSameDatasetAndAgentWins(): void {
		$base = ['datasetId' => 'd1', 'agentId' => 'a1', 'status' => 'completed'];
		$old = $this->makeRun(array_merge($base, ['marker' => 'old']), '2026-01-01 10:00:00');
		$new = $this->makeRun(array_merge($base, ['marker' => 'new']), '2026-02-01 10:00:00');
		$this->objectService->method('findAll')->willReturn(
			[
				'not-an-object',
				$old,
				$this->makeRun(array_merge($base, ['datasetId' => 'other']), '2026-03-01 10:00:00'),
				$this->makeRun(array_merge($base, ['agentId' => 'other']), '2026-03-01 10:00:00'),
				$this->makeRun(array_merge($base, ['status' => 'failed']), '2026-03-01 10:00:00'),
				$new,
			]
		);

		$this->assertSame($new, $this->store->findPreviousCompletedRun(datasetId: 'd1', agentId: 'a1'));
	}//end testNewestCompletedRunOfTheSameDatasetAndAgentWins()

	/**
	 * A run without a creation time counts as the oldest.
	 *
	 * @return void
	 */
	public function testRunWithoutCreationTimeIsOldest(): void {
		$base = ['datasetId' => 'd1', 'agentId' => 'a1', 'status' => 'completed'];
		$undated = $this->makeRun($base, null);
		$dated = $this->makeRun($base, '2026-02-01 10:00:00');
		$this->objectService->method('findAll')->willReturn([$undated, $dated]);

		$this->assertSame($dated, $this->store->findPreviousCompletedRun(datasetId: 'd1', agentId: 'a1'));
	}//end testRunWithoutCreationTimeIsOldest()

	/**
	 * No matching run is no baseline, and so is a failed read.
	 *
	 * @return void
	 */
	public function testNoMatchOrFailedReadGivesNoBaseline(): void {
		$this->objectService->method('findAll')->willReturnOnConsecutiveCalls(
			[$this->makeRun(['datasetId' => 'd2', 'agentId' => 'a1', 'status' => 'completed'], null)],
			$this->throwException(new RuntimeException('database down'))
		);

		$this->assertNull($this->store->findPreviousCompletedRun(datasetId: 'd1', agentId: 'a1'));
		$this->assertNull($this->store->findPreviousCompletedRun(datasetId: 'd1', agentId: 'a1'));
	}//end testNoMatchOrFailedReadGivesNoBaseline()
}//end class
