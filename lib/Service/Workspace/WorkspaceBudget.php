<?php

/**
 * Hermiq WorkspaceBudget.
 *
 * The size and file-count ceilings of a workspace and the check against them.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Workspace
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Workspace;

use OCA\Hermiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Size and file-count budget of one workspace.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */
final class WorkspaceBudget {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig    $appConfig The app config holding the ceilings.
	 * @param WorkspaceTree $tree      The directory helpers.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly WorkspaceTree $tree,
	) {
	}//end __construct()

	/**
	 * Whether the tree, plus what is about to be added, is over the budget.
	 *
	 * @param string $root     The repository root.
	 * @param string $runKey   The workspace key.
	 * @param int    $addBytes Bytes about to be added.
	 * @param int    $addFiles Files about to be added.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function exceeds(string $root, string $runKey, int $addBytes=0, int $addFiles=0): bool {
		$usage = $this->tree->usage(root: $root);
		return ($usage['bytes'] + $addBytes) > $this->maxBytes() || ($usage['files'] + $addFiles) > $this->maxFiles(runKey: $runKey);
	}//end exceeds()

	/**
	 * The quota refusal.
	 *
	 * @return WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function quota(): WorkspaceException {
		return new WorkspaceException(
			errorCode: WorkspaceException::WORKSPACE_QUOTA,
			message: 'The workspace would exceed its size or file budget.'
		);
	}//end quota()

	/**
	 * The size ceiling in bytes.
	 *
	 * @return int
	 */
	private function maxBytes(): int {
		return $this->appConfig->getValueInt(AppIdentity::APP_ID, 'workspace_max_bytes', ServerSideWorkspaceProvider::DEFAULT_MAX_BYTES);
	}//end maxBytes()

	/**
	 * The file-count ceiling: 5,000 by default for a conversation-long workspace.
	 *
	 * @param string $runKey The workspace key.
	 *
	 * @return int
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionWorkspaceKey is used through its static API (a pure helper
	 * or named constructor) with no state to inject.
	 */
	private function maxFiles(string $runKey): int {
		if (SessionWorkspaceKey::isSession(key: $runKey) === true) {
			return $this->appConfig->getValueInt(AppIdentity::APP_ID, 'workspace_session_max_files', ServerSideWorkspaceProvider::DEFAULT_SESSION_MAX_FILES);
		}

		return $this->appConfig->getValueInt(AppIdentity::APP_ID, 'workspace_max_files', ServerSideWorkspaceProvider::DEFAULT_MAX_FILES);
	}//end maxFiles()
}//end class
