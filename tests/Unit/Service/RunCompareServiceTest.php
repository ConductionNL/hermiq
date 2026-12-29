<?php

/**
 * Unit tests for AnalyticsService::compareRuns() (observability-compare-two-runs).
 *
 * Two runs are compared only when both belong to agents the caller may see in the
 * run list; a run of any other agent is answered exactly like a run that does not exist.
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
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
 */
declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\RunCompareService;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use PHPUnit\Framework\TestCase;

/**
 * Edge cases of RunCompareService that the boundary test through AnalyticsService does not reach:
 * a blank id or no visible agents reads nothing, a run without an agent is missing, the row
 * builder gets the agent's entry, and two runs of different agents still compare.
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
 */
class RunCompareServiceTest extends TestCase {

	/**
	 * A run audit entry.
	 *
	 * @param string               $uuid    The run uuid.
	 * @param array<string, mixed> $changed The run context.
	 *
	 * @return AuditTrail
	 */
	private function entry(string $uuid, array $changed): AuditTrail {
		$a = new AuditTrail();
		$a->setUuid($uuid);
		$a->setAction('run');
		$a->setChanged($changed);
		return $a;
	}//end entry()

	/**
	 * The row builder the caller passes: it echoes what it was given.
	 *
	 * @return \Closure
	 */
	private function toRunRow(): \Closure {
		return static fn (array $run, array $agent): array => [
			'id'          => $run['log']->getUuid(),
			'agentId'     => $run['agentId'],
			'agentName'   => $agent['name'],
			'summary'     => ($run['context']['summary'] ?? null),
			'createdSort' => 123,
		];
	}//end toRunRow()

	/**
	 * A blank id and an empty visible-agent set are missing without a read.
	 *
	 * @return void
	 */
	public function testBlankIdAndNoVisibleAgentsReadNothing(): void {
		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->expects($this->never())->method('findAll');
		$service = new RunCompareService($mapper);

		$blank = $service->compare('   ', '', ['a1' => ['name' => 'A']], $this->toRunRow());
		$this->assertSame(['left' => null, 'right' => null, 'sameAgent' => false, 'comparison' => null], $blank);

		$none = $service->compare('r1', 'r2', [], $this->toRunRow());
		$this->assertNull($none['left']);
		$this->assertNull($none['right']);
	}//end testBlankIdAndNoVisibleAgentsReadNothing()

	/**
	 * The id is trimmed, the mapper's uuid decides, and a run without an agent id is missing.
	 *
	 * @return void
	 */
	public function testIdIsTrimmedAndARunWithoutAgentIsMissing(): void {
		$mapper = $this->createStub(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturn(
			[
				$this->entry('other', ['agentId' => 'a1']),
				$this->entry('r1', ['agentId' => 'a1', 'steps' => ['x' => ['seq' => 1, 'type' => 'tool', 'name' => 't']]]),
				$this->entry('r2', ['agentId' => '  ']),
			]
		);
		$service = new RunCompareService($mapper);

		$result = $service->compare(' r1 ', 'r2', ['a1' => ['name' => 'A']], $this->toRunRow());

		$this->assertSame('r1', $result['left']['id']);
		$this->assertSame('A', $result['left']['agentName']);
		$this->assertSame([['seq' => 1, 'type' => 'tool', 'name' => 't']], $result['left']['steps']);
		$this->assertArrayNotHasKey('createdSort', $result['left']);
		$this->assertNull($result['left']['agentVersion']);
		$this->assertNull($result['left']['provider']);
		$this->assertNull($result['left']['model']);
		$this->assertNull($result['right']);
		$this->assertNull($result['comparison']);
		$this->assertFalse($result['sameAgent']);
	}//end testIdIsTrimmedAndARunWithoutAgentIsMissing()

	/**
	 * Two runs of different visible agents are compared, and sameAgent says they differ.
	 *
	 * @return void
	 */
	public function testRunsOfDifferentAgentsStillCompare(): void {
		$mapper = $this->createStub(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturn(
			[
				$this->entry('r1', ['agentId' => 'a1', 'model' => 'm1', 'provider' => 'p1', 'agentVersion' => 'v1']),
				$this->entry('r2', ['agentId' => 'a2']),
			]
		);
		$service = new RunCompareService($mapper);

		$result = $service->compare('r1', 'r2', ['a1' => ['name' => 'A'], 'a2' => ['name' => 'B']], $this->toRunRow());

		$this->assertFalse($result['sameAgent']);
		$this->assertIsArray($result['comparison']);
		$this->assertSame('m1', $result['left']['model']);
		$this->assertSame('p1', $result['left']['provider']);
		$this->assertSame('v1', $result['left']['agentVersion']);
		$this->assertSame('B', $result['right']['agentName']);
		$this->assertSame([], $result['right']['steps']);
	}//end testRunsOfDifferentAgentsStillCompare()
}//end class
