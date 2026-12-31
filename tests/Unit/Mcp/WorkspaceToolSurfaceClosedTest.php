<?php

/**
 * The workspace tool surface is closed: no tool takes a command, a refspec or a remote URL.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-free-form-command-tool-is-not-offered
 */

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\WorkspaceToolDescriptors;
use PHPUnit\Framework\TestCase;

/**
 * Walks every workspace tool descriptor and checks what an agent could pass.
 *
 * @covers \OCA\Hermiq\Mcp\WorkspaceToolDescriptors
 */
class WorkspaceToolSurfaceClosedTest extends TestCase {

	/**
	 * The argument names a free-form git or shell call would need.
	 *
	 * @var array<int, string>
	 */
	private const FREE_FORM_ARGUMENTS = ['command', 'cmd', 'args', 'argv', 'subcommand', 'refspec', 'remote', 'url', 'force', 'flags', 'options'];

	/**
	 * No tool takes an argument by which a command, a refspec, a remote URL or a force flag could be expressed.
	 *
	 * @return void
	 */
	public function testNoToolTakesAFreeFormArgument(): void {
		foreach (WorkspaceToolDescriptors::ALL as $descriptor) {
			$names = array_keys((array)($descriptor['inputSchema']['properties'] ?? []));
			foreach (self::FREE_FORM_ARGUMENTS as $forbidden) {
				self::assertNotContains($forbidden, $names, $descriptor['id'] . ' must not take `' . $forbidden . '`');
			}
		}
	}//end testNoToolTakesAFreeFormArgument()

	/**
	 * Every descriptor is one of the closed named tools, and none is a force push, ref deletion or history rewrite.
	 *
	 * @return void
	 */
	public function testTheSurfaceHasNoForcePushRefDeletionOrRewrite(): void {
		$ids = array_column(WorkspaceToolDescriptors::ALL, 'id');
		self::assertSame(WorkspaceToolDescriptors::IDS, $ids);
		foreach ($ids as $id) {
			self::assertDoesNotMatchRegularExpression('/force|rebase|reset|amend|deleteBranch|deleteRef|filterBranch/i', $id, $id);
		}
	}//end testTheSurfaceHasNoForcePushRefDeletionOrRewrite()
}//end class
