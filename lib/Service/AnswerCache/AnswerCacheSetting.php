<?php

/**
 * Hermiq: one agent's answer cache setting, read from its stored data.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\AnswerCache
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
 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-6
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\AnswerCache;

/**
 * The `answerCache` block of an agent: enabled, similarity and lifetime.
 *
 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-6
 */
final class AnswerCacheSetting {

	/**
	 * The agent's `answerCache` block; empty when it is missing or not an object.
	 *
	 * @var array<string, mixed>
	 */
	private readonly array $setting;

	/**
	 * Read the setting from an agent's stored data.
	 *
	 * @param array<string, mixed> $agentData The agent's stored data.
	 */
	public function __construct(array $agentData) {
		$setting = ($agentData['answerCache'] ?? []);
		if (is_array($setting) === false) {
			$setting = [];
		}

		$this->setting = $setting;
	}//end __construct()

	/**
	 * One value of the setting.
	 *
	 * @param string $key     The key, such as `enabled` or `similarity`.
	 * @param mixed  $default The value when the key is missing.
	 *
	 * @return mixed
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-the-answer-cache-is-opt-in-per-agent-and-only-for-turns-without-tools-req-acache-001
	 */
	public function value(string $key, mixed $default=null): mixed {
		return ($this->setting[$key] ?? $default);
	}//end value()

	/**
	 * The lifetime in minutes, within 1 and the cap.
	 *
	 * @param int $default The lifetime when none or an invalid one is set.
	 * @param int $max     The cap.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 */
	public function ttlMinutes(int $default, int $max): int {
		$minutes = ($this->setting['ttlMinutes'] ?? $default);
		if (is_int($minutes) === false || $minutes < 1) {
			return $default;
		}

		return min($minutes, $max);
	}//end ttlMinutes()
}//end class
