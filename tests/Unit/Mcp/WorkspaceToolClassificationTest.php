<?php

/**
 * The workspace tools are classified honestly: the write-shaped ones are exactly the gated ones, and only opening and pushing reach outside.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\WorkspaceToolDescriptors;
use OCA\OpenRegister\Service\Capability\ToolReachResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the workspace tool classification.
 */
#[CoversClass(WorkspaceToolDescriptors::class)]
class WorkspaceToolClassificationTest extends TestCase {

	/**
	 * The descriptors by their id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function byId(): array {
		return array_column(WorkspaceToolDescriptors::ALL, null, 'id');
	}//end byId()

	/**
	 * The tools that write are exactly the write ids; every other tool is read-only.
	 *
	 * @return void
	 */
	public function testTheToolsThatWriteAreExactlyTheWriteIds(): void {
		foreach ($this->byId() as $id => $tool) {
			if (in_array($id, WorkspaceToolDescriptors::WRITE_IDS, true) === true) {
				$this->assertFalse($tool['readOnlyHint'], $id);
				continue;
			}

			if ($id === WorkspaceToolDescriptors::OPEN) {
				continue;
			}

			$this->assertTrue($tool['readOnlyHint'], $id);
		}

		$this->assertContains(WorkspaceToolDescriptors::COMMIT, WorkspaceToolDescriptors::WRITE_IDS);
		$this->assertNotContains(WorkspaceToolDescriptors::READ_FILE, WorkspaceToolDescriptors::WRITE_IDS);
		$this->assertNotContains(WorkspaceToolDescriptors::OPEN, WorkspaceToolDescriptors::WRITE_IDS);
	}//end testTheToolsThatWriteAreExactlyTheWriteIds()

	/**
	 * Only opening a checkout and pushing reach outside the instance; the rest work on the run's own copy.
	 *
	 * @return void
	 */
	public function testOnlyOpenAndPushReachOutsideTheInstance(): void {
		$external = [];
		foreach ($this->byId() as $id => $tool) {
			if ($tool['reach'] === ToolReachResolver::REACH_EXTERNAL) {
				$external[] = $id;
			}
		}

		$this->assertSame([WorkspaceToolDescriptors::OPEN, WorkspaceToolDescriptors::PUSH], $external);
	}//end testOnlyOpenAndPushReachOutsideTheInstance()

	/**
	 * Opening needs the repository and a ref, and the repository is named as owner/name, never a URL.
	 *
	 * @return void
	 */
	public function testOpeningNeedsARepositoryAndARef(): void {
		$schema = $this->byId()[WorkspaceToolDescriptors::OPEN]['inputSchema'];

		$this->assertSame(['repository', 'ref'], $schema['required']);
		$this->assertStringContainsString('never a URL', $schema['properties']['repository']['description']);
	}//end testOpeningNeedsARepositoryAndARef()

	/**
	 * Deleting a file is the only tool scoped as a delete, and nothing deletes a branch or a ref.
	 *
	 * @return void
	 */
	public function testOnlyDeletingAFileIsScopedAsADelete(): void {
		$deleting = [];
		foreach ($this->byId() as $id => $tool) {
			if ($tool['scope'] === 'delete') {
				$deleting[] = $id;
			}
		}

		$this->assertSame([WorkspaceToolDescriptors::DELETE_FILE], $deleting);
	}//end testOnlyDeletingAFileIsScopedAsADelete()
}//end class
