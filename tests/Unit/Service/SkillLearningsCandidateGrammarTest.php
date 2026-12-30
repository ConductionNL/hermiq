<?php

/**
 * SkillLearningsCaptureService: the candidates file grammar and the files-map helpers.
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
 * @spec openspec/specs/skill-learnings/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\SkillLearningsCaptureService;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Parsing, counting and serialising candidate lines, and reading or replacing one named file.
 */
#[CoversClass(\OCA\Hermiq\Service\SkillLearningsCaptureService::class)]
final class SkillLearningsCandidateGrammarTest extends TestCase {

	/**
	 * A well-formed candidate line with two run ids and an eval-fail marker.
	 */
	private const LINE_EVAL = '- [2026-12-01] {patterns} Read the schema first <!-- runs: run-1,run-2 | eval-fail: eval-9#case-3 -->';

	/**
	 * A well-formed candidate line with one run id and no eval-fail marker.
	 */
	private const LINE_PLAIN = '- [2026-12-02] {mistakes} Never guess the register <!-- runs: run-3 -->';

	/**
	 * The service under test.
	 *
	 * @var SkillLearningsCaptureService
	 */
	private SkillLearningsCaptureService $service;

	/**
	 * Build the service with inert doubles; none of the helpers under test use them.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = new SkillLearningsCaptureService(
			$this->createMock(type: ObjectService::class),
			$this->createMock(type: AuditTrailMapper::class),
			$this->createMock(type: ProviderFactory::class),
			$this->createMock(type: BudgetService::class),
			$this->createMock(type: RedactionService::class),
			$this->createMock(type: LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * A line that matches the grammar is split into date, section, text, run ids and eval-fail marker.
	 *
	 * @return void
	 */
	public function testALineThatMatchesTheGrammarIsParsedIntoItsParts(): void {
		self::assertSame(
			[
				'date' => '2026-12-01',
				'section' => 'patterns',
				'text' => 'Read the schema first',
				'runs' => ['run-1', 'run-2'],
				'evalFail' => 'eval-9#case-3',
				'raw' => null,
			],
			SkillLearningsCaptureService::parseCandidateLine(line: self::LINE_EVAL)
		);

		$plain = SkillLearningsCaptureService::parseCandidateLine(line: self::LINE_PLAIN."  \r");
		self::assertSame('', $plain['evalFail']);
		self::assertSame(['run-3'], $plain['runs']);
	}//end testALineThatMatchesTheGrammarIsParsedIntoItsParts()

	/**
	 * A line outside the grammar parses to null: unknown section, bad date, no marker.
	 *
	 * @return void
	 */
	public function testALineOutsideTheGrammarParsesToNull(): void {
		self::assertNull(SkillLearningsCaptureService::parseCandidateLine(line: '- [2026-12-01] {gossip} text <!-- runs: a -->'));
		self::assertNull(SkillLearningsCaptureService::parseCandidateLine(line: '- [01-12-2026] {domain} text <!-- runs: a -->'));
		self::assertNull(SkillLearningsCaptureService::parseCandidateLine(line: '- [2026-12-01] {domain} text without a marker'));
		self::assertNull(SkillLearningsCaptureService::parseCandidateLine(line: ''));
	}//end testALineOutsideTheGrammarParsesToNull()

	/**
	 * An empty file has no candidates; blank lines are skipped and an unparseable line is kept verbatim.
	 *
	 * @return void
	 */
	public function testAnUnparseableLineIsPreservedVerbatimAndBlankLinesAreSkipped(): void {
		self::assertSame([], $this->service->parseCandidates(content: "  \n"));

		$parsed = $this->service->parseCandidates(content: self::LINE_PLAIN."\n\nhand edited note\n".self::LINE_EVAL."\n");

		self::assertCount(3, $parsed);
		self::assertSame('2026-12-02', $parsed[0]['date']);
		self::assertSame('hand edited note', $parsed[1]['raw']);
		self::assertSame('', $parsed[1]['text']);
		self::assertSame([], $parsed[1]['runs']);
		self::assertSame('run-2', $parsed[2]['runs'][1]);
	}//end testAnUnparseableLineIsPreservedVerbatimAndBlankLinesAreSkipped()

	/**
	 * Only grammar-parseable lines count towards the L6 candidate count.
	 *
	 * @return void
	 */
	public function testOnlyParseableLinesAreCounted(): void {
		self::assertSame(0, $this->service->countCandidateLines(content: ''));
		self::assertSame(2, $this->service->countCandidateLines(content: self::LINE_PLAIN."\nnot a candidate\n".self::LINE_EVAL."\n"));
	}//end testOnlyParseableLinesAreCounted()

	/**
	 * A run id counts as recorded when any candidate's marker carries it, not when it is a substring.
	 *
	 * @return void
	 */
	public function testARunIdIsRecordedOnlyWhenAMarkerCarriesItWhole(): void {
		$content = self::LINE_EVAL."\n".self::LINE_PLAIN."\n";

		self::assertTrue($this->service->contentContainsRunId(content: $content, runId: 'run-2'));
		self::assertTrue($this->service->contentContainsRunId(content: $content, runId: 'run-3'));
		self::assertFalse($this->service->contentContainsRunId(content: $content, runId: 'run'));
		self::assertFalse($this->service->contentContainsRunId(content: $content, runId: 'run-4'));
		self::assertFalse($this->service->contentContainsRunId(content: '', runId: 'run-1'));
	}//end testARunIdIsRecordedOnlyWhenAMarkerCarriesItWhole()

	/**
	 * Serialising what was parsed gives the same file back, raw lines included, with one trailing newline.
	 *
	 * @return void
	 */
	public function testSerialisingParsedCandidatesGivesTheFileBack(): void {
		$content = self::LINE_EVAL."\nhand edited note\n".self::LINE_PLAIN."\n";

		self::assertSame($content, $this->service->serializeCandidates(candidates: $this->service->parseCandidates(content: $content)));
		self::assertSame('', $this->service->serializeCandidates(candidates: []));
	}//end testSerialisingParsedCandidatesGivesTheFileBack()

	/**
	 * A candidate built in code serialises with the eval-fail marker only when it has one.
	 *
	 * @return void
	 */
	public function testACandidateSerialisesWithTheEvalFailMarkerOnlyWhenSet(): void {
		$candidate = ['date' => '2026-12-03', 'section' => 'domain', 'text' => 'Use slugs', 'runs' => ['a', 'b'], 'evalFail' => '', 'raw' => null];

		self::assertSame('- [2026-12-03] {domain} Use slugs <!-- runs: a,b -->', SkillLearningsCaptureService::serializeCandidateLine(candidate: $candidate));

		$candidate['evalFail'] = 'e#c';
		self::assertSame('- [2026-12-03] {domain} Use slugs <!-- runs: a,b | eval-fail: e#c -->', SkillLearningsCaptureService::serializeCandidateLine(candidate: $candidate));
	}//end testACandidateSerialisesWithTheEvalFailMarkerOnlyWhenSet()

	/**
	 * Reading a named file returns its content, or an empty string when absent or malformed.
	 *
	 * @return void
	 */
	public function testAFileIsReadByName(): void {
		$files = [['name' => 'a.md', 'content' => 'one'], 'stray', ['name' => 'b.md']];

		self::assertSame('one', $this->service->fileContent(files: $files, name: 'a.md'));
		self::assertSame('', $this->service->fileContent(files: $files, name: 'b.md'));
		self::assertSame('', $this->service->fileContent(files: $files, name: 'missing.md'));
	}//end testAFileIsReadByName()

	/**
	 * Replacing a named file changes only that entry; an absent name is appended.
	 *
	 * @return void
	 */
	public function testReplacingAFileLeavesTheOthersUntouchedAndAppendsAnAbsentOne(): void {
		$files = [['name' => 'a.md', 'content' => 'one'], ['name' => 'b.md', 'content' => 'two']];

		self::assertSame(
			[['name' => 'a.md', 'content' => 'ONE'], ['name' => 'b.md', 'content' => 'two']],
			$this->service->withFileContent(files: $files, name: 'a.md', content: 'ONE')
		);
		self::assertSame(
			[
				['name' => 'a.md', 'content' => 'one'],
				['name' => 'b.md', 'content' => 'two'],
				['name' => 'c.md', 'content' => 'three'],
			],
			$this->service->withFileContent(files: $files, name: 'c.md', content: 'three')
		);
	}//end testReplacingAFileLeavesTheOthersUntouchedAndAppendsAnAbsentOne()
}//end class
