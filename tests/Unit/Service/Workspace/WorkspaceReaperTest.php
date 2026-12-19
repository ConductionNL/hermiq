<?php

/**
 * Unit tests for WorkspaceReaper.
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
 * @spec openspec/specs/agent-workspace-git-tools/spec.md#requirement-each-run-gets-a-bounded-workspace-on-the-governed-side-that-the-model-cannot-address-by-path
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\ServerSideWorkspaceProvider;
use OCA\Hermiq\Service\Workspace\SessionWorkspaceKey;
use OCA\Hermiq\Service\Workspace\WorkspaceReaper;
use OCA\Hermiq\Service\Workspace\WorkspaceTree;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Covers which workspaces the reaper removes, over real temporary directories.
 */
class WorkspaceReaperTest extends TestCase {

	private const NOW = 1000000;

	private string $base;

	private WorkspaceReaper $reaper;

	protected function setUp(): void {
		$this->base = sys_get_temp_dir() . '/hermiq-reaper-' . bin2hex(random_bytes(6));
		mkdir($this->base, 0700, true);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default): int => $default
		);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		$this->reaper = new WorkspaceReaper(appConfig: $config, time: $time);
	}//end setUp()

	protected function tearDown(): void {
		(new WorkspaceTree())->removeTree(path: $this->base);
	}//end tearDown()

	public function testReapOfMissingBaseRemovesNothing(): void {
		self::assertSame(0, $this->reaper->reap(base: $this->base . '/absent'));
	}//end testReapOfMissingBaseRemovesNothing()

	public function testReapRemovesIdleRunWorkspaceAndKeepsFreshOne(): void {
		$this->workspace('idle', ['lifetime' => 'run', 'lastUsedAt' => self::NOW - ServerSideWorkspaceProvider::DEFAULT_RETENTION_SECONDS - 10]);
		$this->workspace('fresh', ['lifetime' => 'run', 'lastUsedAt' => self::NOW - 5]);
		file_put_contents($this->base . '/stray-file', 'x');

		self::assertSame(1, $this->reaper->reap(base: $this->base));
		self::assertDirectoryDoesNotExist($this->base . '/idle');
		self::assertDirectoryExists($this->base . '/fresh');
		self::assertFileExists($this->base . '/stray-file');
	}//end testReapRemovesIdleRunWorkspaceAndKeepsFreshOne()

	public function testReapUsesTheLongSessionRetention(): void {
		$age = ServerSideWorkspaceProvider::DEFAULT_RETENTION_SECONDS + 100;
		$this->workspace('session', ['lifetime' => SessionWorkspaceKey::MODE_SESSION, 'lastUsedAt' => self::NOW - $age]);

		self::assertSame(0, $this->reaper->reap(base: $this->base));
		self::assertDirectoryExists($this->base . '/session');
	}//end testReapUsesTheLongSessionRetention()

	public function testReapEndedSessionsRemovesOnlySessionWorkspacesWhoseConversationIsGone(): void {
		$this->workspace('gone', ['lifetime' => SessionWorkspaceKey::MODE_SESSION, 'conversationId' => 'c-gone']);
		$this->workspace('alive', ['lifetime' => SessionWorkspaceKey::MODE_SESSION, 'conversationId' => 'c-alive']);
		$this->workspace('run', ['lifetime' => 'run', 'conversationId' => 'c-gone']);
		$this->workspace('noid', ['lifetime' => SessionWorkspaceKey::MODE_SESSION]);

		$removed = $this->reaper->reapEndedSessions(
			base: $this->base,
			conversationGone: static fn (string $id): bool => $id === 'c-gone'
		);

		self::assertSame(1, $removed);
		self::assertDirectoryDoesNotExist($this->base . '/gone');
		self::assertDirectoryExists($this->base . '/alive');
		self::assertDirectoryExists($this->base . '/run');
		self::assertDirectoryExists($this->base . '/noid');
	}//end testReapEndedSessionsRemovesOnlySessionWorkspacesWhoseConversationIsGone()

	/**
	 * Create a workspace directory with metadata.
	 *
	 * @param string               $name The directory name.
	 * @param array<string, mixed> $meta The metadata.
	 *
	 * @return void
	 */
	private function workspace(string $name, array $meta): void {
		mkdir($this->base . '/' . $name);
		file_put_contents($this->base . '/' . $name . '/meta.json', json_encode($meta));
	}//end workspace()
}//end class
