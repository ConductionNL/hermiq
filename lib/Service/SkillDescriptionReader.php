<?php

/**
 * Hermiq SkillDescriptionReader.
 *
 * Pure text reads over a skill's description and raw frontmatter block. Split
 * out of SkillMaturityService to keep that class within the method-count limit.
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
 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

/**
 * Description and frontmatter text readers for skill maturity checks.
 *
 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
 */
class SkillDescriptionReader {
	/**
	 * Verb-ish trigger words a well-triggering description starts with (EN + NL —
	 * the one place to extend the phrase heuristics, design.md Risks).
	 *
	 * @var array<int, string>
	 */
	public const TRIGGER_START_VERBS = [
		// English imperatives.
		'use',
		'triage',
		'summarise',
		'summarize',
		'draft',
		'guide',
		'analyse',
		'analyze',
		'review',
		'create',
		'generate',
		'write',
		'extract',
		'classify',
		'clean',
		'convert',
		'translate',
		'check',
		'validate',
		'plan',
		'route',
		'answer',
		'help',
		'find',
		'search',
		'fetch',
		'monitor',
		'prepare',
		'compose',
		'format',
		'fix',
		'run',
		'build',
		'assess',
		'audit',
		'detect',
		'redact',
		'anonymise',
		'anonymize',
		// Dutch imperatives.
		'gebruik',
		'beantwoord',
		'stel',
		'maak',
		'genereer',
		'controleer',
		'vat',
		'schrijf',
		'analyseer',
		'vertaal',
		'zoek',
		'verwerk',
		'beoordeel',
		'herschrijf',
		'toets',
	];

	/**
	 * When-to-use phrasings a well-triggering description contains (EN + NL,
	 * matched case-insensitively as substrings).
	 *
	 * @var array<int, string>
	 */
	public const WHEN_TO_USE_PHRASES = [
		'use when',
		'use this when',
		'when the user',
		'trigger',
		'gebruik wanneer',
		'gebruik bij',
		'wanneer de gebruiker',
		' bij ',
	];

	/**
	 * Whether the description starts with a verb-ish trigger word (EN + NL).
	 *
	 * @param string $description The trimmed skill description.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
	 */
	public function startsWithTriggerVerb(string $description): bool {
		if ($description === '') {
			return false;
		}

		$firstWord = strtolower(strtok($description, " \t\n"));
		$firstWord = trim($firstWord, '.,:;!?"\'');

		return in_array($firstWord, self::TRIGGER_START_VERBS, true);
	}//end startsWithTriggerVerb()

	/**
	 * Whether the description contains a when-to-use phrasing (EN + NL).
	 *
	 * @param string $description The trimmed skill description.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
	 */
	public function containsWhenToUsePhrase(string $description): bool {
		$haystack = strtolower($description);

		foreach (self::WHEN_TO_USE_PHRASES as $phrase) {
			if (str_contains($haystack, $phrase) === true) {
				return true;
			}
		}

		return false;
	}//end containsWhenToUsePhrase()

	/**
	 * Extract a scalar `field: value` from a raw frontmatter block (mirrors
	 * SkillSerializer's extraction — the block is stored verbatim, never re-dumped).
	 *
	 * @param string $frontmatter The raw frontmatter block.
	 * @param string $field The field name.
	 *
	 * @return string The trimmed, unquoted value (empty when absent).
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
	 */
	public function frontmatterField(string $frontmatter, string $field): string {
		$pattern = '/^' . preg_quote($field, '/') . ':\s*(.*)$/m';
		if (preg_match($pattern, $frontmatter, $matches) !== 1) {
			return '';
		}

		return $this->withoutQuotes(value: trim($matches[1]));
	}//end frontmatterField()

	/**
	 * A value without one pair of matching surrounding quotes (`"…"` or `'…'`).
	 *
	 * @param string $value The value.
	 *
	 * @return string The unquoted value.
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
	 */
	public function withoutQuotes(string $value): string {
		if (strlen($value) < 2) {
			return $value;
		}

		$first = $value[0];
		if ($first === $value[(strlen($value) - 1)] && in_array($first, ['"', "'"], true) === true) {
			return substr($value, 1, -1);
		}

		return $value;

	}//end withoutQuotes()

	/**
	 * Count the lines of a text block (empty text counts as zero lines).
	 *
	 * @param string $text The text.
	 *
	 * @return int
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-skillmaturityservice-computes-l1-l3-mechanically-from-skill-content
	 */
	public function lineCount(string $text): int {
		if (trim($text) === '') {
			return 0;
		}

		return (substr_count($text, "\n") + 1);
	}//end lineCount()
}//end class
