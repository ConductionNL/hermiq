<?php

/**
 * Unit tests for ToolInstallTrace (tools-agent-workspace-and-installed-tools D4).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\CodeSandbox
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
 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\CodeSandbox;

use OCA\Hermiq\Service\CodeSandbox\ToolInstallTrace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\CodeSandbox\ToolInstallTrace::class)]
class ToolInstallTraceTest extends TestCase {

	/**
	 * A result that is not an array records nothing.
	 *
	 * @return void
	 */
	public function testNonArrayResultRecordsNothing(): void {
		$this->assertSame([], ToolInstallTrace::extra(result: 'installed'));
	}

	/**
	 * A refused install records only its error code.
	 *
	 * @return void
	 */
	public function testRefusedInstallRecordsTheErrorCode(): void {
		$this->assertSame(
			['toolInstall' => ['error' => 'not_allowed']],
			ToolInstallTrace::extra(result: ['error' => ['code' => 'not_allowed', 'message' => 'no'], 'sha256' => 'x'])
		);
		$this->assertSame(['toolInstall' => ['error' => '']], ToolInstallTrace::extra(result: ['error' => []]));
	}

	/**
	 * A result without a layer hash is not an install's.
	 *
	 * @return void
	 */
	public function testResultWithoutHashRecordsNothing(): void {
		$this->assertSame([], ToolInstallTrace::extra(result: ['manager' => 'pip', 'sha256' => 42]));
	}

	/**
	 * An install records manager, package, version and hash.
	 *
	 * @return void
	 */
	public function testInstallRecordsItsFields(): void {
		$extra = ToolInstallTrace::extra(
			result: ['manager' => 'pip', 'package' => 'csvkit', 'version' => '2.0.1', 'sha256' => 'abc', 'stdout' => 'noise']
		);

		$this->assertSame('pip', $extra['toolInstall']['manager']);
		$this->assertSame('csvkit', $extra['toolInstall']['package']);
		$this->assertSame('2.0.1', $extra['toolInstall']['version']);
		$this->assertArrayNotHasKey('stdout', $extra['toolInstall']);
	}
}
