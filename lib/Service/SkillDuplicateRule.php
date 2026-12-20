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
		$name = $this->nameKey(value: ($one['name'] ?? null));
		if ($name !== '' && $name === $this->nameKey(value: ($two['name'] ?? null))) {
			return 'same-name';
		}

		$body = $this->bodyKey(value: ($one['body'] ?? null));
		if ($body !== '' && $body === $this->bodyKey(value: ($two['body'] ?? null))) {
			return 'same-instructions';
		}

		return null;
	}//end reason()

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
