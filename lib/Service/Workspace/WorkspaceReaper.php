<?php

/**
 * Hermiq WorkspaceReaper.
 *
 * Removes workspaces that have ended: idle past their retention, or tied to a conversation that is gone.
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
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;

/**
 * Sweeps the workspace base directory for ended workspaces.
 *
 * @spec openspec/specs/agent-workspace/spec.md#requirement-an-agent-can-keep-a-workspace-for-the-whole-conversation-req-wksp-001
 */
final class WorkspaceReaper {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig   $appConfig The app config holding the retention windows.
	 * @param ITimeFactory $time      The clock.
	 * @param WorkspaceTree $tree     The directory helpers.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly ITimeFactory $time,
		private readonly WorkspaceTree $tree = new WorkspaceTree(),
	) {
	}//end __construct()

	/**
	 * Remove every workspace idle for longer than the retention window.
	 *
	 * @param string $base The directory holding every workspace.
	 *
	 * @return int The number removed.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function reap(string $base): int {
		return $this->reapWhere(
			base: $base,
			ended: function (array $meta): bool {
				$lastUsed = (int)($meta['lastUsedAt'] ?? 0);
				return ($lastUsed + $this->retentionFor(meta: $meta)) < $this->time->getTime();
			}
		);
	}//end reap()

	/**
	 * Remove every conversation-long workspace whose conversation is gone.
	 *
	 * A run workspace is never touched here: it ends by idleness alone.
	 *
	 * @param string                 $base             The directory holding every workspace.
	 * @param callable(string): bool $conversationGone Whether a conversation id no longer exists.
	 *
	 * @return int How many workspaces were removed.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function reapEndedSessions(string $base, callable $conversationGone): int {
		return $this->reapWhere(
			base: $base,
			ended: static function (array $meta) use ($conversationGone): bool {
				$conversationId = (string)($meta['conversationId'] ?? '');
				return ($meta['lifetime'] ?? null) === SessionWorkspaceKey::MODE_SESSION
					&& $conversationId !== ''
					&& $conversationGone($conversationId) === true;
			}
		);
	}//end reapEndedSessions()

	/**
	 * Remove every workspace the predicate says has ended.
	 *
	 * @param string                               $base  The directory holding every workspace.
	 * @param callable(array<string, mixed>): bool $ended Judges one workspace's metadata.
	 *
	 * @return int How many workspaces were removed.
	 */
	private function reapWhere(string $base, callable $ended): int {
		if (is_dir($base) === false) {
			return 0;
		}

		$removed = 0;
		foreach ((array)scandir($base) as $entry) {
			$dir = $base . '/' . (string)$entry;
			if ($entry === '.' || $entry === '..' || is_dir($dir) === false) {
				continue;
			}

			if ($ended((array)$this->tree->readMeta(dir: $dir)) === true) {
				$this->tree->remove(path: $dir);
				$removed++;
			}
		}

		return $removed;
	}//end reapWhere()

	/**
	 * How long a workspace may sit idle: 14 days for a conversation-long one, the run retention otherwise.
	 *
	 * @param array<string, mixed> $meta The workspace metadata.
	 *
	 * @return int Seconds.
	 */
	private function retentionFor(array $meta): int {
		if (($meta['lifetime'] ?? null) === SessionWorkspaceKey::MODE_SESSION) {
			return $this->appConfig->getValueInt(
				AppIdentity::APP_ID,
				'workspace_session_retention_seconds',
				ServerSideWorkspaceProvider::DEFAULT_SESSION_RETENTION_SECONDS
			);
		}

		return $this->appConfig->getValueInt(AppIdentity::APP_ID, 'workspace_retention_seconds', ServerSideWorkspaceProvider::DEFAULT_RETENTION_SECONDS);
	}//end retentionFor()
}//end class
