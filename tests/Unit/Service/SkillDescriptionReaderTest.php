<?php

/**
 * Hermiq SkillDescriptionReader unit tests (skill description lint helpers).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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
 * @spec openspec/specs/skills-catalog/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SkillDescriptionReader;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for SkillDescriptionReader.
 */
class SkillDescriptionReaderTest extends TestCase {

	/**
	 * A description opening with an English or Dutch imperative counts; punctuation and case are ignored.
	 *
	 * @return void
	 */
	public function testStartsWithTriggerVerb(): void {
		$reader = new SkillDescriptionReader();

		self::assertTrue($reader->startsWithTriggerVerb('Summarise a long e-mail thread.'));
		self::assertTrue($reader->startsWithTriggerVerb('"Vat, de notulen samen'));
		self::assertTrue($reader->startsWithTriggerVerb("Triage:\tincoming tickets"));
		self::assertFalse($reader->startsWithTriggerVerb('This skill summarises threads.'));
		self::assertFalse($reader->startsWithTriggerVerb(''));
	}//end testStartsWithTriggerVerb()

	/**
	 * A when-to-use phrase is found case-insensitively, in English and Dutch.
	 *
	 * @return void
	 */
	public function testContainsWhenToUsePhrase(): void {
		$reader = new SkillDescriptionReader();

		self::assertTrue($reader->containsWhenToUsePhrase('Drafts replies. Use WHEN the inbox overflows.'));
		self::assertTrue($reader->containsWhenToUsePhrase('Maakt een samenvatting, gebruik wanneer nodig.'));
		self::assertTrue($reader->containsWhenToUsePhrase('Helpt bij bezwaarschriften.'));
		self::assertFalse($reader->containsWhenToUsePhrase('Drafts replies to customers.'));
	}//end testContainsWhenToUsePhrase()

	/**
	 * A frontmatter field is read per line and unquoted; a missing field is empty.
	 *
	 * @return void
	 */
	public function testFrontmatterField(): void {
		$reader      = new SkillDescriptionReader();
		$frontmatter = "name: 'triage-mail'\ndescription: \"Use when mail piles up\"\nversion: 2\nsubname: other";

		self::assertSame('triage-mail', $reader->frontmatterField($frontmatter, 'name'));
		self::assertSame('Use when mail piles up', $reader->frontmatterField($frontmatter, 'description'));
		self::assertSame('2', $reader->frontmatterField($frontmatter, 'version'));
		self::assertSame('', $reader->frontmatterField($frontmatter, 'license'));
	}//end testFrontmatterField()

	/**
	 * Only matching surrounding quotes are stripped.
	 *
	 * @return void
	 */
	public function testWithoutQuotes(): void {
		$reader = new SkillDescriptionReader();

		self::assertSame('abc', $reader->withoutQuotes('"abc"'));
		self::assertSame('abc', $reader->withoutQuotes("'abc'"));
		self::assertSame('"abc\'', $reader->withoutQuotes('"abc\''));
		self::assertSame('`abc`', $reader->withoutQuotes('`abc`'));
		self::assertSame('"', $reader->withoutQuotes('"'));
		self::assertSame('', $reader->withoutQuotes('""'));
	}//end testWithoutQuotes()

	/**
	 * Blank text has no lines; otherwise lines are newlines plus one.
	 *
	 * @return void
	 */
	public function testLineCount(): void {
		$reader = new SkillDescriptionReader();

		self::assertSame(0, $reader->lineCount(" \n\t"));
		self::assertSame(1, $reader->lineCount('one'));
		self::assertSame(3, $reader->lineCount("one\ntwo\nthree"));
	}//end testLineCount()
}//end class
