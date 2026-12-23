<?php

/**
 * Contract of ToolLoop
 *
 * The public surface of ToolLoop that other components call, so they depend
 * on this contract instead of the implementation.
 *
 * @category  Kernel
 * @package   OCA\Hermiq\Kernel\Contracts
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Kernel\Contracts;

use LLPhant\Chat\FunctionInfo\FunctionInfo;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Contract of ToolLoop.
 *
 * @category Kernel
 * @package  OCA\Hermiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface ToolLoopInterface {

	/**
	 * Convert facade function descriptors into LLPhant FunctionInfo objects.
	 *
	 * Every FunctionInfo's `$instance` is a `FacadeToolInvoker`, so LLPhant's
	 * `$instance->{$name}(...$args)` dispatch lands on
	 * `ToolRegistryFacade::invokeTool()`. When `$channel` is non-null the invoker
	 * additionally fans `tool_call`/`tool_result` frames out to it (absorbing
	 * OR's `StreamingToolInstanceWrapper` — see FacadeToolInvoker).
	 *
	 * @param ToolSurfaceRun $run The turn's tool surface: the flattened descriptors, and the
	 *                         channel, trace, agent, organisation, dry-run flag, conversation,
	 *                         run and project the shared `FacadeToolInvoker` carries.
	 * @param ToolSurfaceRun $run The descriptors and the turn they are built for.
	 *
	 * @return array<int, FunctionInfo> FunctionInfo objects ready for `setTools()`.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-3-1
	 * @spec openspec/specs/agent-memory/spec.md#requirement-writes-go-to-the-project-memory-unless-marked-shared-req-pmem-003
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-4
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-5-tool-classification-autodeny-enforced-in-facadetoolinvoker
	 * @spec openspec/changes/archive/2026-07-13-run-replay-and-dry-run/tasks.md#task-3-thread-dryrun-through-toolloop-engine-and-responsegenerationhandler
	 */
	public function buildFunctionInfos(ToolSurfaceRun $run): array;
}//end interface
