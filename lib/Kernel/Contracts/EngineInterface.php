<?php

/**
 * Contract of Engine
 *
 * The public surface of Engine that other components call, so they depend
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

use OCA\Hermiq\Service\Engine\EngineTurnRequest;

/**
 * Contract of Engine.
 *
 * @category Kernel
 * @package  OCA\Hermiq\Kernel\Contracts
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/hermiq
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface EngineInterface {

	/**
	 * Ensure a conversation title is unique for a user-agent combination.
	 *
	 * Delegates to ConversationManagementHandler.
	 *
	 * @param string $baseTitle Base title.
	 * @param string $userId User id.
	 * @param string $agentId Agent UUID.
	 *
	 * @return string Unique title.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
	 */
	public function ensureUniqueTitle(string $baseTitle, string $userId, string $agentId): string;

	/**
	 * Process a chat message and generate the AI response.
	 *
	 * Main orchestration method that coordinates all handlers. See the class
	 * docblock for the binding signature/return-shape contract.
	 *
	 * @param EngineTurnRequest $request The turn: conversation UUID, the user it runs as (must
	 *                                   own the conversation), the message, and the optional
	 *                                   inputs (views, tools, RAG settings, the CnAiContext
	 *                                   snapshot, stream channel, run trace, dry run, skill-set
	 *                                   override, author, attachments, turn channel and
	 *                                   answer-cache bypass), each documented on the request.
	 *
	 * @return array The result envelope.
	 *
	 * @throws \Exception If processing fails (unknown conversation, access denied,
	 *                    provider/LLM failure).
	 *
	 * @psalm-return array{message: string, messageId: string, sources: list<array>,
	 *     timings: array{context: string, history: string, llm: string, total: string},
	 *     usage: array<string, int|float>, steps: array<int, array<string, mixed>>,
	 *     skillsUsed: array<int, string>}
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
	 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-2-thread-the-collector-through-engine-toolloop-facadetoolinvoker
	 * @spec openspec/changes/archive/2026-07-13-run-replay-and-dry-run/tasks.md#task-3-thread-dryrun-through-toolloop-engine-and-responsegenerationhandler
	 * @spec openspec/specs/agent-evals/spec.md#requirement-the-engine-run-loop-exposes-the-effective-skill-set-to-a-run
	 * @spec openspec/specs/chat-attachments/spec.md#requirement-an-attachment-is-read-as-the-person-who-sent-it-req-catt-003
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 */
	public function processMessage(EngineTurnRequest $request): array;
}//end interface
