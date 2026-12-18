<?php

/**
 * Hermiq WorkspaceBudget
 *
 * The size and file-count budget of a server-side workspace.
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
 * Answers whether a workspace's usage fits its budget.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */
final class WorkspaceBudget {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig Reads the size and file-count limits.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Whether a usage stays within the workspace's byte and file budget.
	 *
	 * @param array{bytes: int, files: int} $usage  The usage to judge.
	 * @param string                        $runKey The workspace key (session workspaces have their own file limit).
	 *
	 * @return boolean Whether it fits.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function fits(array $usage, string $runKey): bool {
		return $usage['bytes'] <= $this->maxBytes() && $usage['files'] <= $this->maxFiles(runKey: $runKey);
	}//end fits()

	/**
	 * The quota refusal.
	 *
	 * @return WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function exceeded(): WorkspaceException {
		return new WorkspaceException(
			errorCode: WorkspaceException::WORKSPACE_QUOTA,
			message: 'The workspace would exceed its size or file budget.'
		);
	}//end exceeded()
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
