<?php

/**
 * Hermiq Run Provider Record.
 *
 * What one run recorded about the providers it used: the disclosure (feature,
 * provider, model, residency), every attempt at a provider, and the answers of
 * an ensemble turn's reference models. Held by `RunTraceCollector`, which keeps
 * the step timeline; in-memory only, no persistence of its own.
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
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

/**
 * RunProviderRecord
 *
 * Request-scoped record of the providers one agent turn used. Pure-PHP value
 * object: no DI, no I/O.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
 *
 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
 */
class RunProviderRecord {

	/**
	 * What this run used, and where it ran, as they stood when the run happened.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $disclosure = null;

	/**
	 * The attempts of the turn at a provider, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $attempts = [];

	/**
	 * The answers of an ensemble turn's reference models, in order.
	 *
	 * @var array<int, array{provider: string, model: string, text: string}>
	 */
	private array $referenceAnswers = [];

	/**
	 * Record which AI feature this run belongs to, which provider and model it
	 * actually used, and where that provider ran at the time.
	 *
	 * The residency is copied onto the run, never referenced, so relabelling a
	 * provider next year cannot rewrite what this run says.
	 *
	 * @param array<string, mixed> $disclosure As resolved: feature, provider, model, residency, location, dataUse, termsReference.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-every-run-must-record-the-feature-the-provider-and-the-residency-in-force
	 */
	public function recordDisclosure(array $disclosure): void {
		$this->disclosure = [
			'feature' => (string)($disclosure['feature'] ?? ''),
			'provider' => (string)($disclosure['provider'] ?? ''),
			'model' => (string)($disclosure['model'] ?? ''),
			'residency' => (string)($disclosure['residency'] ?? ''),
			'location' => (string)($disclosure['location'] ?? ''),
			'dataUse' => (string)($disclosure['dataUse'] ?? ''),
			'termsReference' => (string)($disclosure['termsReference'] ?? ''),
		];
	}//end recordDisclosure()

	/**
	 * What this run recorded about the provider it used, or null when nothing was
	 * recorded (a run that never reached a provider).
	 *
	 * @return array<string, mixed>|null
	 *         The disclosure (with `receivedBy` once the turn has attempts), or null.
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md#requirement-every-run-must-record-the-feature-the-provider-and-the-residency-in-force
	 */
	public function disclosure(): ?array {
		// Models-several-models-per-turn D6: once a turn has attempts, the
		// disclosure also names every provider that was sent the prompt.
		if ($this->disclosure === null || $this->attempts === []) {
			return $this->disclosure;
		}

		return array_merge($this->disclosure, ['receivedBy' => $this->receivedBy()]);
	}//end disclosure()

	/**
	 * Record one attempt of the turn at a provider.
	 *
	 * @param string $provider   The provider.
	 * @param string $model      The model.
	 * @param string $outcome    answered, failed, skipped or cooling.
	 * @param string $reason     Why, in words or a step name; empty when it answered.
	 * @param int    $durationMs How long the attempt took.
	 * @param bool   $received   Whether the provider was sent the prompt.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	public function recordAttempt(string $provider, string $model, string $outcome, string $reason, int $durationMs, bool $received): void {
		$this->attempts[] = [
			'provider' => $provider,
			'model' => $model,
			'outcome' => $outcome,
			'reason' => $reason,
			'durationMs' => $durationMs,
			'received' => $received,
		];
	}//end recordAttempt()

	/**
	 * The attempts of the turn, in order.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	public function attempts(): array {
		return $this->attempts;
	}//end attempts()

	/**
	 * Every provider and model that was sent the prompt, in order and once each.
	 *
	 * @return array<int, array{provider: string, model: string}>
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	public function receivedBy(): array {
		$seen = [];
		foreach ($this->attempts as $attempt) {
			if ($attempt['received'] === true) {
				$seen[$attempt['provider'].'/'.$attempt['model']] = ['provider' => $attempt['provider'], 'model' => $attempt['model']];
			}
		}

		return array_values($seen);
	}//end receivedBy()

	/**
	 * Keep one reference model's answer on the run; it is never shown in the chat.
	 *
	 * @param string $provider The reference's provider.
	 * @param string $model    The reference's model.
	 * @param string $text     Its answer.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-reference-models-answer-without-tools-and-the-agents-own-model-merges-req-mens-002
	 */
	public function recordReferenceAnswer(string $provider, string $model, string $text): void {
		$this->referenceAnswers[] = ['provider' => $provider, 'model' => $model, 'text' => $text];
	}//end recordReferenceAnswer()

	/**
	 * The reference answers of the turn, in order.
	 *
	 * @return array<int, array{provider: string, model: string, text: string}>
	 *
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-reference-models-answer-without-tools-and-the-agents-own-model-merges-req-mens-002
	 */
	public function referenceAnswers(): array {
		return $this->referenceAnswers;
	}//end referenceAnswers()
}//end class
