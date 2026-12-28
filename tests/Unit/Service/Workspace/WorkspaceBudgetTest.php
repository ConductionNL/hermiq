<?php

/**
 * Hermiq WorkspaceBudgetTest.
 *
 * WorkspaceBudget decides whether a workspace's usage fits its size and file
 * budget. A session workspace has its own, smaller file limit; both limits and
 * the size limit can be set in the app config.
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
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Workspace;

use OCA\Hermiq\Service\Workspace\ServerSideWorkspaceProvider;
use OCA\Hermiq\Service\Workspace\SessionWorkspaceKey;
use OCA\Hermiq\Service\Workspace\WorkspaceBudget;
use OCA\Hermiq\Service\Workspace\WorkspaceException;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Hermiq\Service\Workspace\WorkspaceBudget
 */
final class WorkspaceBudgetTest extends TestCase {

	/**
	 * Build the budget over an app config that holds the given values and answers the default for the rest.
	 *
	 * @param array<string, int> $values The configured limits by config key.
	 *
	 * @return WorkspaceBudget
	 */
	private function budget(array $values=[]): WorkspaceBudget {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default): int => ($values[$key] ?? $default)
		);

		return new WorkspaceBudget(appConfig: $config);
	}//end budget()

	public function testUsageWithinTheDefaultsFits(): void {
		$usage = ['bytes' => ServerSideWorkspaceProvider::DEFAULT_MAX_BYTES, 'files' => ServerSideWorkspaceProvider::DEFAULT_MAX_FILES];

		$this->assertTrue($this->budget()->fits($usage, 'run-1'));
	}//end testUsageWithinTheDefaultsFits()

	public function testOneByteOverTheSizeLimitDoesNotFit(): void {
		$usage = ['bytes' => (ServerSideWorkspaceProvider::DEFAULT_MAX_BYTES + 1), 'files' => 1];

		$this->assertFalse($this->budget()->fits($usage, 'run-1'));
	}//end testOneByteOverTheSizeLimitDoesNotFit()

	public function testOneFileOverTheRunLimitDoesNotFit(): void {
		$usage = ['bytes' => 1, 'files' => (ServerSideWorkspaceProvider::DEFAULT_MAX_FILES + 1)];

		$this->assertFalse($this->budget()->fits($usage, 'run-1'));
	}//end testOneFileOverTheRunLimitDoesNotFit()

	public function testASessionWorkspaceHasTheSmallerFileLimit(): void {
		$key = SessionWorkspaceKey::compose('agent-1', 'conversation-1', 'alice');
		$this->assertNotNull($key);
		$usage = ['bytes' => 1, 'files' => (ServerSideWorkspaceProvider::DEFAULT_SESSION_MAX_FILES + 1)];

		$this->assertFalse($this->budget()->fits($usage, $key));
		$this->assertTrue($this->budget()->fits($usage, 'run-1'));
	}//end testASessionWorkspaceHasTheSmallerFileLimit()

	public function testConfiguredLimitsReplaceTheDefaults(): void {
		$budget = $this->budget(['workspace_max_bytes' => 10, 'workspace_max_files' => 2]);

		$this->assertTrue($budget->fits(['bytes' => 10, 'files' => 2], 'run-1'));
		$this->assertFalse($budget->fits(['bytes' => 11, 'files' => 2], 'run-1'));
		$this->assertFalse($budget->fits(['bytes' => 10, 'files' => 3], 'run-1'));
	}//end testConfiguredLimitsReplaceTheDefaults()

	public function testTheSessionFileLimitIsConfiguredSeparately(): void {
		$key    = SessionWorkspaceKey::compose('agent-1', 'conversation-1', 'alice');
		$budget = $this->budget(['workspace_session_max_files' => 1, 'workspace_max_files' => 100]);
		$this->assertNotNull($key);

		$this->assertFalse($budget->fits(['bytes' => 1, 'files' => 2], $key));
		$this->assertTrue($budget->fits(['bytes' => 1, 'files' => 2], 'run-1'));
	}//end testTheSessionFileLimitIsConfiguredSeparately()

	public function testExceededIsAQuotaError(): void {
		$error = $this->budget()->exceeded();

		$this->assertSame(WorkspaceException::WORKSPACE_QUOTA, $error->getErrorCode());
	}//end testExceededIsAQuotaError()
}//end class
