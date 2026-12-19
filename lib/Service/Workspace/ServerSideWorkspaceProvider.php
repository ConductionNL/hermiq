<?php

/**
 * Hermiq ServerSideWorkspaceProvider.
 *
 * Keeps each run's workspace in a directory on the governed side, under the
 * instance's app data, named by an opaque id derived from the run id with the
 * instance secret. The runner container never sees it: the model reaches it only
 * through the governed tools, and only for the run its token belongs to.
 *
 * Budget: a size and a file-count ceiling (app config `workspace_max_bytes`,
 * `workspace_max_files`), checked after the clone and before every write.
 * Lifetime: the workspace is reachable only while the run's token verifies; the
 * directory itself is removed by `reap()` once it has been idle for the retention
 * window (app config `workspace_retention_seconds`, one hour by default), which
 * keeps a failed run debuggable for a while without keeping source forever
 * (design Open Question 1, provisional position).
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
use OCA\Hermiq\Kernel\Contracts\ServerSideWorkspaceProviderInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * Run-keyed workspaces in app data.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 *
 * @SuppressWarnings(PHPMD.TooManyMethods) carried in with this batch's feature work; splitting it is follow-
 * up work, not part of this merge.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) carried in with this batch's feature work; splitting it is
 * follow-up work, not part of this merge.
 */
class ServerSideWorkspaceProvider implements WorkspaceProvider, ServerSideWorkspaceProviderInterface {

	public const DEFAULT_MAX_BYTES = 209715200;

	public const DEFAULT_MAX_FILES = 20000;

	public const DEFAULT_RETENTION_SECONDS = 3600;

	/**
	 * A conversation-long workspace ends 14 days after the conversation's last activity.
	 *
	 * @var int
	 */
	public const DEFAULT_SESSION_RETENTION_SECONDS = 1209600;

	/**
	 * A conversation-long workspace holds at most this many files by default.
	 *
	 * @var int
	 */
	public const DEFAULT_SESSION_MAX_FILES = 5000;

	/**
	 * Budget for a clone.
	 *
	 * @var int
	 */
	private const CLONE_TIMEOUT_SECONDS = 60;

	/**
	 * Archive, metadata and directory-tree file operations.
	 *
	 * @var WorkspaceTree
	 */
	private readonly WorkspaceTree $files;

	/**
	 * Removes ended workspaces.
	 *
	 * @var WorkspaceReaper
	 */
	private readonly WorkspaceReaper $reaper;

	/**
	 * The size and file-count budget.
	 *
	 * @var WorkspaceBudget
	 */
	private readonly WorkspaceBudget $budget;

	/**
	 * Build the provider.
	 *
	 * @param IConfig      $config    System config (data directory, instance id, secret).
	 * @param IAppConfig   $appConfig App config (budgets, retention).
	 * @param GitRunner    $git       The hardened git runner.
	 * @param ITimeFactory $time      Clock.
	 * @param string|null  $baseDir   Override of the workspace base directory (tests).
	 */
	public function __construct(
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly GitRunner $git,
		private readonly ITimeFactory $time,
		private readonly ?string $baseDir = null,
	) {
		$this->files = new WorkspaceTree();
		$this->reaper = new WorkspaceReaper(appConfig: $appConfig, time: $time);
		$this->budget = new WorkspaceBudget(appConfig: $appConfig);
	}//end __construct()

	/**
	 * Materialise the run's workspace, or return the existing one.
	 *
	 * @param string $runKey     The run id from the verified token.
	 * @param string $cloneUrl   The server-resolved clone URL.
	 * @param string $repository The forge-relative slug.
	 * @param string $ref        The branch or tag.
	 * @param int    $depth      The history depth.
	 *
	 * @return array{workspaceId: string, repository: string, ref: string, headSha: string, fileCount: int}
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-model-never-learns-a-filesystem-path
	 */
	public function open(string $runKey, string $cloneUrl, string $repository, string $ref, int $depth): array {
		$checkout = new CheckoutRequest(repository: $repository, ref: $ref);
		$checkout->cloneUrl = $cloneUrl;
		$checkout->depth = $depth;

		$dir = $this->dirFor(runKey: $runKey);
		$meta = $this->files->readMeta(dir: $dir);
		if ($meta !== null) {
			$this->assertSameCheckout(meta: $meta, checkout: $checkout);
			$this->touch(dir: $dir, meta: $meta);
			return $this->summary(runKey: $runKey, dir: $dir, meta: $meta);
		}

		return $this->summary(runKey: $runKey, dir: $dir, meta: $this->checkOut(dir: $dir, checkout: $checkout, runKey: $runKey));
	}//end open()

	/**
	 * Refuse a second checkout in one run: the existing workspace must be on the same repository and ref.
	 *
	 * @param array<string, mixed> $meta     The existing workspace's metadata.
	 * @param CheckoutRequest      $checkout The checkout asked for.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException invalid_argument when the repository or the ref differs.
	 */
	private function assertSameCheckout(array $meta, CheckoutRequest $checkout): void {
		if ($meta['repository'] !== $checkout->repository || $meta['ref'] !== $checkout->ref) {
			throw new WorkspaceException(
				errorCode: WorkspaceException::INVALID_ARGUMENT,
				message: 'This run already has a workspace on another repository or ref. One run works on one checkout.'
			);
		}
	}//end assertSameCheckout()

	/**
	 * Clone into a fresh directory, check the budget and record the workspace.
	 *
	 * @param string          $dir      The workspace directory (a leftover one is replaced).
	 * @param CheckoutRequest $checkout The checkout asked for.
	 * @param string          $runKey   The workspace key.
	 *
	 * @return array<string, mixed> The new workspace's metadata.
	 *
	 * @throws WorkspaceException git_failed when the clone fails, workspace_quota when the tree is over budget.
	 */
	private function checkOut(string $dir, CheckoutRequest $checkout, string $runKey): array {
		if (is_dir($dir) === true) {
			$this->files->removeTree(path: $dir);
		}

		mkdir($dir, 0700, true);
		$this->cloneInto(dir: $dir, checkout: $checkout);
		$this->assertWithinBudget(dir: $dir, runKey: $runKey);

		$meta = $this->freshMeta(checkout: $checkout, runKey: $runKey);
		$this->files->writeMeta(dir: $dir, meta: $meta);
		return $meta;
	}//end checkOut()

	/**
	 * The metadata of a just-cloned workspace: what it holds, created and last used now.
	 *
	 * A conversation-long workspace also records its lifetime and conversation,
	 * so the reaper can give it the session retention and end it with its
	 * conversation without reversing the hashed directory name.
	 *
	 * @param CheckoutRequest $checkout The checkout cloned.
	 * @param string          $runKey   The workspace key.
	 *
	 * @return array<string, int|string> The metadata.
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#requirement-an-agent-can-keep-a-workspace-for-the-whole-conversation-req-wksp-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionWorkspaceKey is used through its static API (a pure helper
	 * or named constructor) with no state to inject.
	 */
	private function freshMeta(CheckoutRequest $checkout, string $runKey): array {
		$meta = [
			'repository' => $checkout->repository,
			'ref' => $checkout->ref,
			'createdAt' => $this->time->getTime(),
			'lastUsedAt' => $this->time->getTime(),
		];

		$conversationId = SessionWorkspaceKey::conversationOf(key: $runKey);
		if ($conversationId !== null) {
			$meta['lifetime']       = SessionWorkspaceKey::MODE_SESSION;
			$meta['conversationId'] = $conversationId;
		}

		return $meta;
	}//end freshMeta()

	/**
	 * Clone the ref; a failed clone leaves nothing behind.
	 *
	 * @param string          $dir      The workspace directory.
	 * @param CheckoutRequest $checkout The checkout asked for.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException git_failed when the clone fails.
	 */
	private function cloneInto(string $dir, CheckoutRequest $checkout): void {
		$result = $this->git->run(
			arguments: $this->cloneArguments(dir: $dir, checkout: $checkout),
			workingDir: $dir,
			timeoutSeconds: self::CLONE_TIMEOUT_SECONDS
		);
		if ($result['exit'] !== 0) {
			$this->files->removeTree(path: $dir);
			throw new WorkspaceException(
				errorCode: WorkspaceException::GIT_FAILED,
				message: 'The repository could not be opened. Check the repository name and the ref.'
			);
		}
	}//end cloneInto()

	/**
	 * The clone arguments: one branch, no tags, the history clamped to 1..500 commits, into `repo`.
	 *
	 * @param string          $dir      The workspace directory.
	 * @param CheckoutRequest $checkout The checkout asked for.
	 *
	 * @return array<int, string>
	 */
	private function cloneArguments(string $dir, CheckoutRequest $checkout): array {
		return [
			'clone', '--quiet', '--no-tags', '--single-branch',
			'--depth', (string)max(1, min($checkout->depth, 500)), '--branch', $checkout->ref, '--', $checkout->cloneUrl, $dir . '/repo',
		];
	}//end cloneArguments()

	/**
	 * Refuse a cloned tree over the byte or file budget; nothing of it stays.
	 *
	 * @param string $dir    The workspace directory.
	 * @param string $runKey The workspace key.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException workspace_quota when the tree is over budget.
	 */
	private function assertWithinBudget(string $dir, string $runKey): void {
		if ($this->budget->fits(usage: $this->files->usage(root: $dir . '/repo'), runKey: $runKey) === false) {
			$this->files->removeTree(path: $dir);
			throw $this->budget->exceeded();
		}
	}//end assertWithinBudget()

	/**
	 * The opaque workspace id for a run key: an HMAC, so the run id is not recoverable.
	 *
	 * @param string $runKey The run id.
	 *
	 * @return string
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-one-run-cannot-address-another-runs-workspace
	 */
	public function workspaceId(string $runKey): string {
		$hash = hash_hmac('sha256', 'hermiq-workspace:' . $runKey, $this->config->getSystemValueString('secret', 'hermiq'));
		return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
	}//end workspaceId()

	/**
	 * The absolute repository root of the run's workspace, for the toolset only.
	 *
	 * @param string $runKey The run id.
	 *
	 * @return string
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-tool-call-before-materialisation-is-refused
	 */
	public function root(string $runKey): string {
		$dir = $this->dirFor(runKey: $runKey);
		$meta = $this->files->readMeta(dir: $dir);
		if ($meta === null || is_dir($dir . '/repo') === false) {
			throw new WorkspaceException(
				errorCode: WorkspaceException::WORKSPACE_ABSENT,
				message: 'No workspace is open for this run. Call workspace open first.'
			);
		}

		$this->touch(dir: $dir, meta: $meta);
		return $dir . '/repo';
	}//end root()

	/**
	 * The repository and ref the workspace was opened on.
	 *
	 * @param string $runKey The run id.
	 *
	 * @return array{repository: string, ref: string}
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function describe(string $runKey): array {
		$this->root(runKey: $runKey);
		$meta = (array)$this->files->readMeta(dir: $this->dirFor(runKey: $runKey));
		return ['repository' => (string)($meta['repository'] ?? ''), 'ref' => (string)($meta['ref'] ?? '')];
	}//end describe()

	/**
	 * Refuse a write that would take the workspace over its budget.
	 *
	 * @param string $runKey   The run id.
	 * @param int    $addBytes The bytes the write adds.
	 * @param int    $addFiles The files the write adds.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function reserve(string $runKey, int $addBytes, int $addFiles): void {
		$usage = $this->files->usage(root: $this->root(runKey: $runKey));
		$after = ['bytes' => ($usage['bytes'] + $addBytes), 'files' => ($usage['files'] + $addFiles)];
		if ($this->budget->fits(usage: $after, runKey: $runKey) === false) {
			throw $this->budget->exceeded();
		}
	}//end reserve()

	/**
	 * Remove the run's workspace.
	 *
	 * @param string $runKey The run id.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function discard(string $runKey): void {
		$dir = $this->dirFor(runKey: $runKey);
		if (is_dir($dir) === true) {
			$this->files->removeTree(path: $dir);
		}
	}//end discard()

	/**
	 * Whether a workspace is open under this key.
	 *
	 * @param string $runKey The workspace key.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
	 */
	public function exists(string $runKey): bool {
		return $this->files->isOpen(dir: $this->dirFor(runKey: $runKey));
	}//end exists()

	/**
	 * Open a workspace under this key as a copy of a build's archive.
	 *
	 * The archive is extracted into a fresh directory, so nothing done in the
	 * workspace afterwards reaches the archive. An entry naming an absolute path or
	 * a parent directory refuses the whole archive. The budget is checked as after
	 * a clone.
	 *
	 * @param string               $runKey      The workspace key.
	 * @param string               $archivePath The build archive (zip) on disk.
	 * @param array<string, mixed> $origin      repository, ref and buildId recorded in the workspace's metadata.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException When a workspace is already open, the archive is unreadable or unsafe, or over budget.
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
	 */
	public function restore(string $runKey, string $archivePath, array $origin): void {
		if ($this->exists(runKey: $runKey) === true) {
			throw new WorkspaceException(errorCode: WorkspaceException::INVALID_ARGUMENT, message: 'This workspace is already open.');
		}

		$dir = $this->dirFor(runKey: $runKey);
		$this->files->extractArchive(archivePath: $archivePath, dir: $dir);

		$this->assertWithinBudget(dir: $dir, runKey: $runKey);

		$checkout = new CheckoutRequest(repository: (string)($origin['repository'] ?? ''), ref: (string)($origin['ref'] ?? ''));
		$meta = $this->freshMeta(checkout: $checkout, runKey: $runKey);
		$meta['buildId'] = (string)($origin['buildId'] ?? '');
		$this->files->writeMeta(dir: $dir, meta: $meta);
	}//end restore()

	/**
	 * The build a workspace was started from, or null.
	 *
	 * @param string $runKey The workspace key.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
	 */
	public function buildOf(string $runKey): ?string {
		$buildId = (string)($this->files->readMeta(dir: $this->dirFor(runKey: $runKey))['buildId'] ?? '');
		if ($buildId === '') {
			return null;
		}

		return $buildId;
	}//end buildOf()

	/**
	 * The directory build archives are kept in, beside the workspaces.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-an-agent-owner-can-publish-a-build-that-pins-files-and-installed-tools-req-build-001
	 */
	public function buildStore(): string {
		return dirname($this->base()) . '/workspace-builds';
	}//end buildStore()

	/**
	 * The directory installed tool layers are kept in, beside the workspaces,
	 * each named by its SHA-256 so equal layers are stored once.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#requirement-an-agent-installs-command-line-tools-only-from-an-allowlisted-registry-without-install-scripts-req-wksp-004
	 */
	public function toolLayerStore(): string {
		return dirname($this->base()) . '/workspace-tool-layers';
	}//end toolLayerStore()

	/**
	 * Record a tool installed for the workspace's conversation, replacing an
	 * earlier install of the same package with the same manager.
	 *
	 * @param string               $runKey The workspace key.
	 * @param array<string, mixed> $tool   `{manager, package, version, sha256, binaries}`.
	 *
	 * @return void
	 *
	 * @throws WorkspaceException When no workspace is open for the key.
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 */
	public function recordInstalledTool(string $runKey, array $tool): void {
		$this->root(runKey: $runKey);
		$dir = $this->dirFor(runKey: $runKey);
		$meta = (array)$this->files->readMeta(dir: $dir);
		$meta = $this->files->withTool(meta: $meta, tool: $tool);
		$this->files->writeMeta(dir: $dir, meta: $meta);
	}//end recordInstalledTool()

	/**
	 * The tools installed for the workspace's conversation; none when no workspace is open.
	 *
	 * @param string $runKey The workspace key.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/agent-versioning/spec.md#requirement-an-agent-owner-can-publish-a-build-that-pins-files-and-installed-tools-req-build-001
	 */
	public function installedTools(string $runKey): array {
		return $this->files->toolsOf(dir: $this->dirFor(runKey: $runKey));
	}//end installedTools()

	/**
	 * Remove every workspace idle for longer than the retention window.
	 *
	 * @return int The number removed.
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
	 */
	public function reap(): int {
		return $this->reaper->reap(base: $this->base());
	}//end reap()

	/**
	 * Remove every conversation-long workspace whose conversation is gone.
	 *
	 * A run workspace is never touched here: it ends by idleness alone.
	 *
	 * @param callable(string): bool $conversationGone Whether a conversation id no longer exists.
	 *
	 * @return int How many workspaces were removed.
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#requirement-an-agent-can-keep-a-workspace-for-the-whole-conversation-req-wksp-001
	 */
	public function reapEndedSessions(callable $conversationGone): int {
		return $this->reaper->reapEndedSessions(base: $this->base(), conversationGone: $conversationGone);
	}//end reapEndedSessions()

	/**
	 * The workspace directory for a run key.
	 *
	 * @param string $runKey The run id.
	 *
	 * @return string
	 */
	private function dirFor(string $runKey): string {
		if (trim($runKey) === '') {
			throw new WorkspaceException(
				errorCode: WorkspaceException::RUN_SCOPE_INVALID,
				message: 'Workspace tools are only available inside a governed run.'
			);
		}

		return $this->base() . '/' . $this->workspaceId(runKey: $runKey);
	}//end dirFor()

	/**
	 * The base directory holding every workspace.
	 *
	 * @return string
	 */
	private function base(): string {
		if ($this->baseDir !== null) {
			return rtrim($this->baseDir, '/');
		}

		$dataDir = rtrim($this->config->getSystemValueString('datadirectory', '/var/www/html/data'), '/');
		return $dataDir . '/appdata_' . $this->config->getSystemValueString('instanceid', '') . '/' . AppIdentity::APP_ID . '/workspaces';
	}//end base()

	/**
	 * The result of an open, without any path.
	 *
	 * @param string               $runKey The run id.
	 * @param string               $dir    The workspace directory.
	 * @param array<string, mixed> $meta   The workspace metadata.
	 *
	 * @return array{workspaceId: string, repository: string, ref: string, headSha: string, fileCount: int}
	 */
	private function summary(string $runKey, string $dir, array $meta): array {
		$head = $this->git->run(arguments: ['rev-parse', 'HEAD'], workingDir: $dir . '/repo', timeoutSeconds: 10);
		$listed = $this->git->run(arguments: ['ls-files', '-z'], workingDir: $dir . '/repo', timeoutSeconds: 10);

		return [
			'workspaceId' => $this->workspaceId(runKey: $runKey),
			'repository' => (string)$meta['repository'],
			'ref' => (string)$meta['ref'],
			'headSha' => trim($head['stdout']),
			'fileCount' => count(array_filter(explode("\0", $listed['stdout']), static fn (string $f): bool => $f !== '')),
		];
	}//end summary()

	/**
	 * Record that the workspace was used now.
	 *
	 * @param string               $dir  The workspace directory.
	 * @param array<string, mixed> $meta The metadata.
	 *
	 * @return void
	 */
	private function touch(string $dir, array $meta): void {
		$meta['lastUsedAt'] = $this->time->getTime();
		$this->files->writeMeta(dir: $dir, meta: $meta);
	}//end touch()

}//end class
