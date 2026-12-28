<?php

/**
 * Unit tests for ToolLayerKeeper's keep path (tools-agent-workspace-and-installed-tools).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CodeSandbox
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CodeSandbox;

use OCA\Hermiq\Service\CodeSandbox\ToolLayerKeeper;
use OCA\Hermiq\Service\Workspace\ServerSideWorkspaceProvider;
use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCA\Hermiq\Service\Workspace\WorkspaceRunScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\CodeSandbox\ToolLayerKeeper::class)]
#[UsesClass(\OCA\Hermiq\Service\Workspace\WorkspaceException::class)]
final class ToolLayerKeeperTest extends TestCase {

	private string $dir;

	private ServerSideWorkspaceProvider&MockObject $workspaces;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/hermiq-layer-keeper-' . bin2hex(random_bytes(6));
		mkdir($this->dir, 0700, true);
		$this->workspaces = $this->createMock(ServerSideWorkspaceProvider::class);
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->dir));
	}

	private function keeper(): ToolLayerKeeper {
		return new ToolLayerKeeper($this->createMock(WorkspaceRunScope::class), $this->workspaces);
	}

	/**
	 * An install answer for the given bytes.
	 *
	 * @param string $bytes   The layer bytes.
	 * @param string $version The resolved version.
	 *
	 * @return array<string, mixed>
	 */
	private static function installed(string $bytes, string $version): array {
		return [
			'layer' => ['sha256' => hash('sha256', $bytes), 'archive' => base64_encode($bytes)],
			'version' => $version,
			'binaries' => ['csvlook'],
		];
	}

	/**
	 * Run a call with PHP warnings silenced (the filesystem failures under test warn).
	 *
	 * @param callable $call The call.
	 *
	 * @return void
	 */
	private static function quietly(callable $call): void {
		set_error_handler(static fn (): bool => true);
		try {
			$call();
		} finally {
			restore_error_handler();
		}
	}

	public function testAnUnresolvedVersionFallsBackToTheRequestedOne(): void {
		$this->workspaces->method('toolLayerStore')->willReturn($this->dir . '/store');
		$this->workspaces->expects($this->once())->method('recordInstalledTool')
			->with('ws-1', $this->callback(static fn (array $tool): bool => $tool['version'] === '2.0.1'));

		$tool = $this->keeper()->keep('ws-1', ['manager' => 'pip', 'package' => 'csvkit', 'version' => '2.0.1'], self::installed('layer', ''));

		$this->assertSame('2.0.1', $tool['version']);
		$this->assertSame('layer', file_get_contents($this->dir . '/store/' . hash('sha256', 'layer') . '.tar.gz'));
	}

	public function testAToolThatCannotBeRecordedIsAnError(): void {
		$this->workspaces->method('toolLayerStore')->willReturn($this->dir);
		$this->workspaces->method('recordInstalledTool')->willThrowException(new WorkspaceException(WorkspaceException::INVALID_ARGUMENT, 'gone'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The tool was installed, but could not be recorded on the workspace: gone');

		$this->keeper()->keep('ws-1', ['manager' => 'pip', 'package' => 'csvkit', 'version' => ''], self::installed('layer', '2.0.1'));
	}

	public function testAStoreThatCannotBeCreatedIsAnError(): void {
		file_put_contents($this->dir . '/file', 'x');
		$this->workspaces->method('toolLayerStore')->willReturn($this->dir . '/file/store');
		$this->workspaces->expects($this->never())->method('recordInstalledTool');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The tool layer could not be stored.');

		self::quietly(fn () => $this->keeper()->keep('ws-1', ['manager' => 'pip', 'package' => 'csvkit', 'version' => ''], self::installed('layer', '2.0.1')));
	}

	public function testALayerThatCannotBeWrittenIsAnError(): void {
		mkdir($this->dir . '/' . hash('sha256', 'layer') . '.tar.gz');
		$this->workspaces->method('toolLayerStore')->willReturn($this->dir);
		$this->workspaces->expects($this->never())->method('recordInstalledTool');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The tool layer could not be stored.');

		self::quietly(fn () => $this->keeper()->keep('ws-1', ['manager' => 'pip', 'package' => 'csvkit', 'version' => ''], self::installed('layer', '2.0.1')));
	}
}
