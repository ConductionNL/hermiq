<?php

/**
 * Hermiq SkillDuplicateRule.
 *
 * The rule the curator uses to call two skills duplicates: the same name after
 * case, punctuation and spacing are set aside, or the same instructions after
 * case and spacing are set aside. Both are exact and explainable, so a person
 * approving a merge can see why the pair was proposed.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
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
 * @spec openspec/specs/skills-marketplace/spec.md#requirement-the-curator-shall-propose-merging-duplicate-skills
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Why two skills duplicate each other.
 *
 * @spec openspec/specs/skills-marketplace/spec.md#requirement-the-curator-shall-propose-merging-duplicate-skills
 */
final class SkillDuplicateRule {
	/**
	 * Why two skills duplicate each other, or null when they do not.
	 *
	 * @param array<string, mixed> $one A skill.
	 * @param array<string, mixed> $two Another skill.
	 *
	 * @return string|null `same-name` or `same-instructions`.
	 *
	 * @spec openspec/specs/skills-marketplace/spec.md#requirement-the-curator-shall-propose-merging-duplicate-skills
	 */
	public function reason(array $one, array $two): ?string {
		if ($this->sameKey(key: $this->nameKey(value: ($one['name'] ?? null)), other: $this->nameKey(value: ($two['name'] ?? null))) === true) {
			return 'same-name';
		}

		if ($this->sameKey(key: $this->bodyKey(value: ($one['body'] ?? null)), other: $this->bodyKey(value: ($two['body'] ?? null))) === true) {
			return 'same-instructions';
		}

		return null;
	}//end reason()

	/**
	 * Whether two normalised keys match; an empty key matches nothing.
	 *
	 * @param string $key   The first key.
	 * @param string $other The second key.
	 *
	 * @return bool True when both are the same non-empty key.
	 */
	private function sameKey(string $key, string $other): bool {
		return $key !== '' && $key === $other;
	}//end sameKey()

	/**
	 * A name with case, punctuation and spacing set aside.
	 *
	 * @param mixed $value The name.
	 *
	 * @return string
	 */
	private function nameKey(mixed $value): string {
		if (is_string($value) === false) {
			return '';
		}

		return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)));
	}//end nameKey()

	/**
	 * Instructions with case and spacing set aside.
	 *
	 * @param mixed $value The body.
	 *
	 * @return string
	 */
	private function bodyKey(mixed $value): string {
		if (is_string($value) === false) {
			return '';
		}

		return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($value)));
	}//end bodyKey()
}//end class
