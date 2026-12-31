<?php

/**
 * WorkspaceReaper only looks at real workspace directories.
 *
 * Real temporary directories; only the Nextcloud config and clock are doubles.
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
 * @spec openspec/specs/agent-versioning/spec.md#requirement-runs-of-a-published-agent-start-from-its-pinned-build-req-build-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\WorkspaceReaper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Sweeping a workspace base directory.
 */
#[CoversClass(\OCA\Hermiq\Service\Workspace\WorkspaceReaper::class)]
#[UsesClass(\OCA\Hermiq\Service\Workspace\WorkspaceTree::class)]
final class WorkspaceReaperTest extends TestCase {

	private string $root;

	private string $base;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/hermiq-reaper-' . bin2hex(random_bytes(4));
		$this->base = $this->root . '/base';
		mkdir($this->base . '/gone', 0700, true);
		mkdir($this->base . '/kept', 0700, true);
		file_put_contents($this->base . '/gone/meta.json', '{"conversationId":"c1","lifetime":"session"}');
		file_put_contents($this->base . '/kept/meta.json', '{"conversationId":"c2","lifetime":"session"}');
		file_put_contents($this->base . '/stray.txt', 'not a workspace');
	}//end setUp()

	protected function tearDown(): void {
		foreach (['/gone/meta.json', '/kept/meta.json', '/stray.txt'] as $file) {
			if (is_file($this->base . $file) === true) {
				unlink($this->base . $file);
			}
		}

		foreach (['/gone', '/kept'] as $dir) {
			if (is_dir($this->base . $dir) === true) {
				rmdir($this->base . $dir);
			}
		}

		rmdir($this->base);
		rmdir($this->root);
	}//end tearDown()

	/**
	 * Only the real workspace directories reach the ended check: not '.', '..' or a stray file.
	 */
	public function testOnlyWorkspaceDirectoriesAreChecked(): void {
		$reaper = new WorkspaceReaper(
			appConfig: $this->createMock(IAppConfig::class),
			time: $this->createMock(ITimeFactory::class)
		);

		$seen = [];
		$removed = $reaper->reapEndedSessions(
			base: $this->base,
			conversationGone: static function (string $conversationId) use (&$seen): bool {
				$seen[] = $conversationId;
				return $conversationId === 'c1';
			}
		);

		sort($seen);
		$this->assertSame(['c1', 'c2'], $seen);
		$this->assertSame(1, $removed);
		$this->assertDirectoryDoesNotExist($this->base . '/gone');
		$this->assertDirectoryExists($this->base . '/kept');
		$this->assertFileExists($this->base . '/stray.txt');
	}//end testOnlyWorkspaceDirectoriesAreChecked()
}//end class
