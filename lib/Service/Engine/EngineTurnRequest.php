<?php

/**
 * Hermiq: the inputs of one Engine::processMessage() turn.
 *
 * Every caller of the engine (chat, the stream, Talk, the ContextAgent, a
 * scheduled run) names the conversation, the speaker and the message, plus the
 * few optional inputs it needs. They travel together as one request instead of
 * a sixteen-argument call.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * One engine turn request. The three required inputs are set on construction,
 * the optional ones by property; an unset one keeps its default, which is the
 * behavior of a caller that never passed it.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#1-port-the-chat-engine
 *
 * @SuppressWarnings(PHPMD.TooManyFields) a parameter object for one turn: every field is a turn input, which
 * is what it is for.
 */
final class EngineTurnRequest {

	/**
	 * View filters for multitenancy.
	 *
	 * @var array<int|string, mixed>
	 */
	public array $selectedViews = [];

	/**
	 * Tool registry ids to use.
	 *
	 * @var array<int|string, mixed>
	 */
	public array $selectedTools = [];

	/**
	 * RAG configuration overrides.
	 *
	 * @var array<string, mixed>
	 */
	public array $ragSettings = [];

	/**
	 * The AI Chat Companion context snapshot the frontend sent, persisted on the
	 * user-authored message when non-empty.
	 *
	 * @var array<string, mixed>
	 */
	public array $context = [];

	/**
	 * Streaming channel for SSE consumers; null for blocking callers.
	 *
	 * @var StreamYieldChannel|null
	 */
	public ?StreamYieldChannel $channel = null;

	/**
	 * Run-trace collector (run-trace-observability); its steps come back as the
	 * envelope's `steps` key. Null for callers that need no step timeline.
	 *
	 * @var RunTraceCollector|null
	 */
	public ?RunTraceCollector $trace = null;

	/**
	 * Whether this turn is a dry-run preview (run-replay-and-dry-run): a
	 * side-effecting tool call is neutralised instead of invoked.
	 *
	 * @var boolean
	 */
	public bool $dryRun = false;

	/**
	 * Per-run effective skill set (skill uuids) for an eval half; null exposes
	 * the agent's stored `skillInstalls`.
	 *
	 * @var array<int, string>|null
	 */
	public ?array $skillSetOverride = null;

	/**
	 * Uid of the human who produced this turn (talk-shared-sessions); null for
	 * single-speaker callers.
	 *
	 * @var string|null
	 */
	public ?string $authorId = null;

	/**
	 * That human's display name at send time, never re-resolved (ADR-004).
	 *
	 * @var string|null
	 */
	public ?string $authorDisplayName = null;

	/**
	 * The files the turn names ({fileId} or {path}), resolved in the speaker's
	 * Files before the turn is stored; kept as references only.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $attachments = [];

	/**
	 * Where the human turn was typed, `talk` or `hermiq`; null reads as `hermiq`.
	 *
	 * @var string|null
	 */
	public ?string $turnChannel = null;

	/**
	 * True when the person asked the model again: the answer cache is neither
	 * read nor written for this turn.
	 *
	 * @var boolean
	 */
	public bool $answerCacheBypass = false;

	/**
	 * Constructor.
	 *
	 * @param string $conversationId The conversation UUID.
	 * @param string $userId         The user the turn runs as.
	 * @param string $userMessage    The user's message.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $conversationId,
		public readonly string $userId,
		public readonly string $userMessage,
	) {
	}//end __construct()

	/**
	 * What admitting a turn needs from the request.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	public function admissionFields(): array {
		return [
			'conversationId' => $this->conversationId,
			'userId' => $this->userId,
			'authorId' => $this->authorId,
			'authorDisplayName' => $this->authorDisplayName,
			'attachments' => $this->attachments,
			'ragSettings' => $this->ragSettings,
		];

	}//end admissionFields()

	/**
	 * What the rest of the turn takes from the request: selections, channel, trace and flags.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
	 */
	public function turnFields(): array {
		return [
			'selectedViews' => $this->selectedViews,
			'selectedTools' => $this->selectedTools,
			'ragSettings' => $this->ragSettings,
			// The CnAiContext snapshot, kept apart from the RAG context of the turn.
			'cnAiContext' => $this->context,
			'channel' => $this->channel,
			'turnChannel' => $this->turnChannel,
			'trace' => $this->trace,
			'dryRun' => $this->dryRun,
			'answerCacheBypass' => $this->answerCacheBypass,
		];

	}//end turnFields()
}//end class
