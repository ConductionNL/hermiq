<?php

/**
 * Tests for the agent-data migration run state.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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
 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/specs/agent-data-migration/spec.md#integer-foreign-keys-are-resolved-to-uuid-references-during-migration
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\AgentDataMigrationRun;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A fresh pass starts empty and carries the collaborators it was given.
 *
 *
 * @spec openspec/changes/archive/2026-12-05-agent-data-migration/specs/agent-data-migration/spec.md#integer-foreign-keys-are-resolved-to-uuid-references-during-migration
 */
#[CoversClass(\OCA\Hermiq\Repair\AgentDataMigrationRun::class)]
class AgentDataMigrationRunTest extends TestCase {

	/**
	 * Counters and maps start empty; the collaborators are kept.
	 *
	 * @return void
	 */
	public function testStartsEmptyWithCollaborators(): void {
		$objects = $this->createMock(ObjectService::class);
		$output  = $this->createMock(IOutput::class);
		$run     = new AgentDataMigrationRun($objects, $output);

		$this->assertSame($objects, $run->objectService);
		$this->assertSame($output, $run->output);
		$this->assertSame('', $run->schema);
		$this->assertSame('', $run->uuid);
		$this->assertSame([], $run->row);
		$this->assertSame([], $run->uuids);
		$this->assertSame(0, $run->danglingCount);
		$this->assertSame(0, $run->failedCount);
		$this->assertSame([], $run->reportedUnmigratable);
	}//end testStartsEmptyWithCollaborators()

	/**
	 * Progress written during a pass is read back as written.
	 *
	 * @return void
	 */
	public function testProgressIsMutable(): void {
		$run = new AgentDataMigrationRun($this->createMock(ObjectService::class), $this->createMock(IOutput::class));

		$run->uuids['agent'][3] = 'u-3';
		$run->danglingCount++;
		$run->failedCount += 2;
		$run->reportedUnmigratable[] = 'c-1';

		$this->assertSame([3 => 'u-3'], $run->uuids['agent']);
		$this->assertSame(1, $run->danglingCount);
		$this->assertSame(2, $run->failedCount);
		$this->assertSame(['c-1'], $run->reportedUnmigratable);
	}//end testProgressIsMutable()
}//end class
