<?php

/**
 * A workspace tool called before the run has a workspace is refused with a stable code.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Workspace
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-tool-call-before-materialisation-is-refused
 */

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Mcp\WorkspaceToolDescriptors;
use OCA\Hermiq\Service\Workspace\ForgeLocator;
use OCA\Hermiq\Service\Workspace\GitRunner;
use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCA\Hermiq\Service\Workspace\WorkspacePathGuard;
use OCA\Hermiq\Service\Workspace\WorkspaceProvider;
use OCA\Hermiq\Service\Workspace\WorkspaceRunScope;
use OCA\Hermiq\Service\Workspace\WorkspaceToolset;
use PHPUnit\Framework\TestCase;

/**
 * The toolset refuses a file or git tool while no workspace exists.
 *
 * @covers \OCA\Hermiq\Service\Workspace\WorkspaceToolset
 */
final class WorkspaceToolsetAbsentTest extends TestCase {

	/**
	 * Build a toolset whose run has no workspace, and a git runner that must stay unused.
	 *
	 * @return array{0: WorkspaceToolset, 1: GitRunner}
	 */
	private function toolsetWithoutWorkspace(): array {
		$scope = $this->createMock(WorkspaceRunScope::class);
		$scope->method('current')->willReturn(['runId' => 'run-1', 'workspaceKey' => 'key-1']);

		$provider = $this->createMock(WorkspaceProvider::class);
		$provider->method('workspaceId')->willReturn('ws-1');
		$provider->method('root')->willThrowException(
			new WorkspaceException(errorCode: WorkspaceException::WORKSPACE_ABSENT, message: 'No workspace is open for this run.')
		);

		$git = $this->createMock(GitRunner::class);
		$git->expects(self::never())->method(self::anything());

		$toolset = new WorkspaceToolset(
			scope: $scope,
			provider: $provider,
			guard: $this->createMock(WorkspacePathGuard::class),
			forge: $this->createMock(ForgeLocator::class),
			git: $git,
		);

		return [$toolset, $git];
	}//end toolsetWithoutWorkspace()

	/**
	 * A status or read call with no workspace answers workspace_absent and runs no git command.
	 *
	 * @return void
	 */
	public function testAFileOrGitToolBeforeMaterialisationAnswersWorkspaceAbsent(): void {
		[$toolset] = $this->toolsetWithoutWorkspace();

		foreach ([WorkspaceToolDescriptors::STATUS, WorkspaceToolDescriptors::READ_FILE] as $tool) {
			$result = $toolset->invoke(toolId: $tool, arguments: ['path' => 'README.md']);

			self::assertSame(['error'], array_keys($result), $tool);
			self::assertSame(WorkspaceException::WORKSPACE_ABSENT, $result['error']['code'], $tool);
			self::assertSame('workspace_absent', $result['error']['code'], $tool);
		}
	}//end testAFileOrGitToolBeforeMaterialisationAnswersWorkspaceAbsent()

	/**
	 * A workspace id that is not the run's own is refused as a mismatch.
	 *
	 * @return void
	 */
	public function testAnotherRunsWorkspaceIdIsRefusedBeforeAnythingIsLookedUp(): void {
		[$toolset] = $this->toolsetWithoutWorkspace();

		$result = $toolset->invoke(toolId: WorkspaceToolDescriptors::STATUS, arguments: ['workspaceId' => 'ws-other']);

		self::assertSame(WorkspaceException::WORKSPACE_MISMATCH, $result['error']['code']);
	}//end testAnotherRunsWorkspaceIdIsRefusedBeforeAnythingIsLookedUp()
}//end class
