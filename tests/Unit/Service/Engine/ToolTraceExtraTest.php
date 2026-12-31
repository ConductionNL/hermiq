<?php

/**
 * Hermiq: ToolTraceExtra decides what a tool call's trace step records.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Mcp\CodeSandboxToolDescriptors;
use OCA\Hermiq\Service\Engine\ToolCall;
use OCA\Hermiq\Service\Engine\ToolStepRecord;
use OCA\Hermiq\Service\Engine\ToolTraceExtra;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\ToolTraceExtra::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStepRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\CodeSandbox\ToolInstallTrace::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
class ToolTraceExtraTest extends TestCase {

	/**
	 * The extra of a tool call's trace step for `$toolId`, with `$result` as its answer.
	 *
	 * @param string $toolId The tool id.
	 * @param mixed  $result The decoded result.
	 *
	 * @return array<string, mixed> The extra.
	 */
	private function extraFor(string $toolId, mixed $result): array {
		return (new ToolTraceExtra())->extra(step: new ToolStepRecord(call: new ToolCall(toolId: $toolId, arguments: []), result: $result));
	}//end extraFor()

	/**
	 * An install records the package, its version and the layer's hash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace/spec.md#scenario-an-agent-installs-csvkit
	 */
	public function testAnInstallRecordsThePackageVersionAndLayerHash(): void {
		$extra = $this->extraFor(
			toolId: CodeSandboxToolDescriptors::INSTALL_TOOL,
			result: ['manager' => 'pip', 'package' => 'csvkit', 'version' => '1.5.0', 'sha256' => 'abc123']
		);

		$this->assertSame(
			expected: ['manager' => 'pip', 'package' => 'csvkit', 'version' => '1.5.0', 'sha256' => 'abc123'],
			actual: $extra['toolInstall']
		);
	}//end testAnInstallRecordsThePackageVersionAndLayerHash()

	/**
	 * A tool of no special kind leaves the trace extra empty, and the artefact of a write rides along on the others.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function testAnOrdinaryToolRecordsNothingBesideItsArtefact(): void {
		$this->assertSame(expected: [], actual: $this->extraFor(toolId: 'hermiq.listAgents', result: ['items' => []]));
		$this->assertArrayNotHasKey(key: 'toolInstall', array: $this->extraFor(toolId: 'hermiq.listAgents', result: ['sha256' => 'abc123']));
	}//end testAnOrdinaryToolRecordsNothingBesideItsArtefact()
}//end class
