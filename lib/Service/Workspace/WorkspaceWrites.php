<?php

/**
 * Hermiq WorkspaceWrites.
 *
 * The write-shaped half of the governed workspace surface: write, delete and
 * patch files, create and switch branches, commit. It serves the same run the
 * read half serves (the scope the MCP endpoint set from the verified token) and
 * refuses a workspace id that is not the caller's own. Before any argument is
 * looked at, the run must hold an approved run-scoped pre-authorisation; an
 * unapproved run is refused before anything is written, staged or committed.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Workspace
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-write-shaped-tools-route-through-the-approval-gate-with-a-run-scoped-pre-authorisation-form
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Workspace;

use OCA\Hermiq\Mcp\WorkspaceToolDescriptors;

/**
 * Dispatches the write-shaped workspace tools behind the approval gate.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-write-shaped-tools-route-through-the-approval-gate-with-a-run-scoped-pre-authorisation-form
 */
class WorkspaceWrites {

	/**
	 * Build the write half.
	 *
	 * @param WorkspaceRunScope        $scope      The verified run.
	 * @param WorkspaceProvider        $provider   Where the workspace lives.
	 * @param WorkspacePathGuard       $guard      Branch name validation.
	 * @param WorkspaceEditor          $editor     The in-workspace writes.
	 * @param WorkspaceWriteAuthoriser $authoriser The run-scoped approval gate.
	 * @param WorkspacePusher          $pusher     The governed push.
	 * @param WorkspaceAuditor         $auditor    One audit record per write-shaped call.
	 */
	public function __construct(
		private readonly WorkspaceRunScope $scope,
		private readonly WorkspaceProvider $provider,
		private readonly WorkspacePathGuard $guard,
		private readonly WorkspaceEditor $editor,
		private readonly WorkspaceWriteAuthoriser $authoriser,
		private readonly WorkspacePusher $pusher,
		private readonly WorkspaceAuditor $auditor,
	) {
	}//end __construct()

	/**
	 * Invoke a write-shaped workspace tool for the current run. Never throws.
	 *
	 * @param string               $toolId    One of WorkspaceToolDescriptors::WRITE_IDS.
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return array<string, mixed> The result, or `['error' => ['code', 'message']]`.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-an-unapproved-write-is-refused-before-it-happens
	 */
	public function invoke(string $toolId, array $arguments): array {
		try {
			$run = $this->scope->current();
			if (isset($arguments['workspaceId']) === true
				&& hash_equals($this->provider->workspaceId(runKey: $run['workspaceKey']), (string)$arguments['workspaceId']) === false
			) {
				throw new WorkspaceException(
					errorCode: WorkspaceException::WORKSPACE_MISMATCH,
					message: 'That workspace does not belong to this run.'
				);
			}

			$write = new WorkspaceWrite(toolId: $toolId, run: $run);
			$write->root = $this->provider->root(runKey: $run['workspaceKey']);
			$write->arguments = $arguments;

			return $this->governed(write: $write);
		} catch (WorkspaceException $e) {
			return ['error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()]];
		}
	}//end invoke()

	/**
	 * The approval gate first, before any argument is looked at, then the write;
	 * either way one audit record. The credential id a push used goes into the
	 * record and never into the result.
	 *
	 * @param WorkspaceWrite $write The write: tool, verified run, workspace root and arguments.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-every-governed-workspace-write-is-audited-with-owner-credential-and-approval
	 */
	private function governed(WorkspaceWrite $write): array {
		try {
			$write->approval = $this->authoriser->assertAuthorised(
				run: $write->run,
				toolId: $write->toolId,
				workspace: $this->provider->describe(runKey: $write->run['workspaceKey'])
			);
			$write->result = $this->dispatch(write: $write);
		} catch (WorkspaceException $e) {
			$this->auditor->record(write: $write, outcome: $e->getErrorCode());
			throw $e;
		}

		$this->auditor->record(write: $write, outcome: 'ok');
		$result = $write->result;
		unset($result['credentialId']);

		return $result;
	}//end governed()

	/**
	 * Dispatch a write-shaped tool that has passed the approval gate.
	 *
	 * @param WorkspaceWrite $write The write: tool, verified run, workspace root and arguments.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-commits-are-authored-and-pushes-authorised-as-the-resolved-run-owner
	 */
	private function dispatch(WorkspaceWrite $write): array {
		return match ($write->toolId) {
			WorkspaceToolDescriptors::WRITE_FILE => $this->editor->writeFile(
				runKey: $write->run['workspaceKey'],
				root: $write->root,
				arguments: $write->arguments
			),
			WorkspaceToolDescriptors::DELETE_FILE => $this->editor->deleteFile(root: $write->root, arguments: $write->arguments),
			WorkspaceToolDescriptors::APPLY_PATCH => $this->editor->applyPatch(
				runKey: $write->run['workspaceKey'],
				root: $write->root,
				arguments: $write->arguments
			),
			WorkspaceToolDescriptors::CREATE_BRANCH => $this->editor->createBranch(root: $write->root, branch: $this->branch(arguments: $write->arguments)),
			WorkspaceToolDescriptors::CHECKOUT_BRANCH => $this->editor->checkoutBranch(
				root: $write->root,
				branch: $this->branch(arguments: $write->arguments)
			),
			WorkspaceToolDescriptors::PUSH => $this->push(write: $write),
			default => $this->editor->commit(root: $write->root, ownerUid: $write->run['userId'], arguments: $write->arguments),
		};
	}//end dispatch()

	/**
	 * Push the branch of the run's workspace.
	 *
	 * @param WorkspaceWrite $write The write: tool, verified run, workspace root and arguments.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws WorkspaceException
	 */
	private function push(WorkspaceWrite $write): array {
		return $this->pusher->push(
			run: $write->run,
			root: $write->root,
			repository: $this->provider->describe(runKey: $write->run['workspaceKey'])['repository'],
			branch: $this->branch(arguments: $write->arguments),
			arguments: $write->arguments
		);
	}//end push()

	/**
	 * The validated `branch` argument.
	 *
	 * @param array<string, mixed> $arguments The tool arguments.
	 *
	 * @return string
	 *
	 * @throws WorkspaceException invalid_argument.
	 */
	private function branch(array $arguments): string {
		return $this->guard->refName(value: (string)($arguments['branch'] ?? ''));
	}//end branch()
}//end class
