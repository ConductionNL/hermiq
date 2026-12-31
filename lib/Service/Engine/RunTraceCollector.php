<?php

/**
 * Hermiq Run Trace Collector.
 *
 * A lightweight, in-memory, per-run ordered-step recorder — no persistence of its
 * own. Threaded through `Engine::processMessage()` → `ToolLoop`/
 * `FacadeToolInvoker`, mirroring exactly how `StreamYieldChannel` is already
 * optionally threaded through the same call chain (run-trace-observability).
 *
 * Sequence numbers (`seq`) are assigned at `endStep()` time — i.e. in
 * COMPLETION order, not start order. For non-overlapping (sequential) steps
 * this is identical to start order. For a step that wraps a nested call (the
 * `llm` step wraps the tool-calling loop), this yields the intuitive reading
 * order: a tool call that starts AND finishes inside the enclosing LLM call
 * appears BEFORE that enclosing step in the timeline, because it completes
 * first — exactly the ordering `run-trace-observability`'s design.md API
 * example documents (`context, history, tool, llm, delivery`).
 *
 * Never persists anything itself; `ScheduleService` reads `toArray()` once the
 * run finishes and folds it into the single per-run `AuditTrail` write
 * (`run-audit-log`) — no new logging system, no parallel telemetry pipeline.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-1-runtracecollector-ordered-in-memory-step-recorder
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use DateTimeImmutable;
use DateTimeZone;

/**
 * RunTraceCollector
 *
 * Request-scoped step timeline recorder used during one agent turn. Pure-PHP
 * value object — no DI, no I/O.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-1-runtracecollector-ordered-in-memory-step-recorder
 */
class RunTraceCollector {

	/**
	 * Steps not yet ended, keyed by their start token.
	 *
	 * @var array<int, array{type: string, name: string, startedAt: DateTimeImmutable, startedAtMicro: float}>
	 */
	private array $pending = [];

	/**
	 * Completed steps, in COMPLETION (endStep call) order — see class docblock.
	 *
	 * The shape is unsealed (`...<string, mixed>`): endStep() merges caller-supplied
	 * `$extra` keys (e.g. tool call metadata) alongside the fixed timeline keys.
	 *
	 * @var array<int, array{seq: int, type: string, name: string, startedAt: string,
	 *     endedAt: string, durationMs: int, outcome: string, ...<string, mixed>}>
	 */
	private array $steps = [];


	/**
	 * The question this run asked a person (oversight-ask-and-hold), or null.
	 *
	 * @var array{text: string, options: list<string>, allowOther: bool}|null
	 */
	private ?array $question = null;

	/**
	 * The providers this run used: disclosure, attempts and reference answers.
	 *
	 * @var RunProviderRecord
	 */
	private RunProviderRecord $providerRecord;



	/**
	 * Monotonic token counter for `startStep()`.
	 *
	 * @var integer
	 */
	private int $nextToken = 0;

	/**
	 * Monotonic sequence counter, incremented on each `endStep()` completion.
	 *
	 * @var integer
	 */
	private int $nextSeq = 0;

	/**
	 * Create a collector with an empty provider record.
	 */
	public function __construct() {
		$this->providerRecord = new RunProviderRecord();
	}//end __construct()

	/**
	 * Begin timing one step.
	 *
	 * @param string $type A step type (`context`|`history`|`llm`|`tool`|`delivery`).
	 * @param string $name A human-readable step name (a fixed label or a
	 *                     `{appId}.{toolName}` registry id — never free user/tool
	 *                     text, so no redaction is needed on this field).
	 *
	 * @return int An opaque token to pass to `endStep()`.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function startStep(string $type, string $name): int {
		$token = $this->nextToken++;

		$this->pending[$token] = [
			'type' => $type,
			'name' => $name,
			'startedAt' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
			'startedAtMicro' => microtime(true),
		];

		return $token;
	}//end startStep()

	/**
	 * End a previously started step and record it.
	 *
	 * Defensive by design: an unknown/already-ended token is silently ignored —
	 * a caller bug (double-end, stale token) must never throw and must never
	 * corrupt already-recorded steps.
	 *
	 * @param int $token The token returned by the matching `startStep()`.
	 * @param string $outcome The step outcome (`ok`|`error`, or a fixed label
	 *                        like `approved` for a reconstructed gate-wait step,
	 *                        or `would-have-called` for a dry-run-neutralised
	 *                        tool call — run-replay-and-dry-run).
	 * @param array<string, mixed> $extra Additional fields to merge onto the recorded step
	 *                                    (run-replay-and-dry-run: `['arguments' => ...]` on a
	 *                                    `would-have-called` step, empty for every other
	 *                                    caller — zero behavior change). Applied BEFORE the
	 *                                    fixed fields below, so `$extra` can never clobber
	 *                                    `seq`/`type`/`name`/`startedAt`/`endedAt`/`durationMs`/
	 *                                    `outcome` even if it tried to.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-downloadable-redacted-run-trace-mvp
	 */
	public function endStep(int $token, string $outcome, array $extra = []): void {
		if (isset($this->pending[$token]) === false) {
			return;
		}

		$entry = $this->pending[$token];
		unset($this->pending[$token]);

		$endedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$durationMs = (int)round((microtime(true) - $entry['startedAtMicro']) * 1000.0);

		$this->steps[] = array_merge(
			$extra,
			[
				'seq' => $this->nextSeq++,
				'type' => $entry['type'],
				'name' => $entry['name'],
				'startedAt' => $entry['startedAt']->format('c'),
				'endedAt' => $endedAt->format('c'),
				'durationMs' => $durationMs,
				'outcome' => $outcome,
			]
		);

	}//end endStep()

	/**
	 * Record that the turn was stopped, as one step named by the reason
	 * (agents-switch-off-and-stop).
	 *
	 * @param string $reason The stop reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-an-agent-stops-after-the-tool-calls-its-owner-allows-req-agoff-005
	 */
	public function recordStop(string $reason): void {
		$this->endStep(token: $this->startStep(type: 'guard', name: $reason), outcome: 'stopped');
	}//end recordStop()

	/**
	 * Record the stop only when it happened.
	 *
	 * @param bool   $stopped Whether the turn stopped.
	 * @param string $reason  The stop reason.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-an-agent-stops-after-the-tool-calls-its-owner-allows-req-agoff-005
	 */
	public function recordStopWhen(bool $stopped, string $reason): void {
		if ($stopped === true) {
			$this->recordStop(reason: $reason);
		}
	}//end recordStopWhen()



	/**
	 * Record the question this run asked a person, so the turn's answer can carry it.
	 *
	 * @param array{text: string, options: list<string>, allowOther: bool} $question The question.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-an-agent-can-ask-a-person-a-question-with-suggested-answers-req-askhold-001
	 */
	public function recordQuestion(array $question): void {
		$this->question = $question;
		$this->endStep(token: $this->startStep(type: 'question', name: $question['text']), outcome: 'asked');
	}//end recordQuestion()

	/**
	 * The question this run asked a person, or null when it asked none.
	 *
	 * @return array{text: string, options: list<string>, allowOther: bool}|null
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-an-agent-can-ask-a-person-a-question-with-suggested-answers-req-askhold-001
	 */
	public function question(): ?array {
		return $this->question;
	}//end question()

	/**
	 * Record a one-line note on the run's steps: a fallback hop ("fallback") or
	 * an ensemble turn ("ensemble", e.g. "Asked 2 models").
	 *
	 * @param string $type    The step type: `fallback` or `ensemble`.
	 * @param string $note    What happened.
	 * @param string $outcome The step outcome.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-a-temporary-provider-failure-moves-the-turn-to-the-next-allowed-hop-req-mfail-002
	 */
	public function recordNote(string $type, string $note, string $outcome): void {
		$this->endStep(token: $this->startStep(type: $type, name: $note), outcome: $outcome);
	}//end recordNote()

	/**
	 * What this run recorded about the providers it used: disclosure, attempts
	 * and reference answers.
	 *
	 * @return RunProviderRecord
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	public function providerRecord(): RunProviderRecord {
		return $this->providerRecord;
	}//end providerRecord()



	/**
	 * Whether a tool step was started in this run.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-a-temporary-provider-failure-moves-the-turn-to-the-next-allowed-hop-req-mfail-002
	 */
	public function hasToolStep(): bool {
		foreach (array_merge($this->steps, array_values($this->pending)) as $step) {
			if (($step['type'] ?? '') === 'tool') {
				return true;
			}
		}

		return false;
	}//end hasToolStep()

	/**
	 * Return every recorded step, in completion order (see class docblock).
	 *
	 * @return array<int, array{seq: int, type: string, name: string, startedAt: string,
	 *     endedAt: string, durationMs: int, outcome: string, ...<string, mixed>}>
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 */
	public function toArray(): array {
		return $this->steps;
	}//end toArray()
}//end class
