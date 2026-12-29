<?php

/**
 * Pins the write prompt, the saved report and the summary lines of a research report.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Research
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/deep-research/spec.md#requirement-every-citation-is-checked-against-what-was-read-req-research-003
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Research;

use DateTimeImmutable;
use OCA\Hermiq\Service\Research\CitationCheck;
use OCA\Hermiq\Service\Research\ResearchReport;
use OCA\Hermiq\Service\Research\ResearchRunState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResearchReport::class)]
class ResearchReportTest extends TestCase {

	/**
	 * A run over the question, its plan and the sources read.
	 *
	 * @param array<int, mixed> $ledger The stored source rows.
	 *
	 * @return ResearchRunState
	 */
	private function state(array $ledger): ResearchRunState {
		return new ResearchRunState(
			handoffId: 'r-1',
			handoff: ['label' => 'Is the register public?', 'plan' => ['Who runs it?', 'Is it open?'], 'ledger' => $ledger],
			now: new DateTimeImmutable()
		);
	}//end state()

	/**
	 * The prompt carries the question, the plan and each source with its number, title and URL.
	 *
	 * @return void
	 */
	public function testThePromptCarriesTheQuestionThePlanAndEachSource(): void {
		$state = $this->state(ledger: [['url' => 'https://a.example/x', 'title' => 'A page', 'text' => 'the register is public']]);

		$prompt = (new ResearchReport())->prompt(state: $state);

		$this->assertStringContainsString(needle: 'Question: Is the register public?', haystack: $prompt);
		$this->assertStringContainsString(needle: 'Sub-questions: Who runs it? | Is it open?', haystack: $prompt);
		$this->assertStringContainsString(needle: "[1] A page <https://a.example/x>\nthe register is public", haystack: $prompt);
		$this->assertStringNotContainsString(needle: 'No source could be read', haystack: $prompt);
	}//end testThePromptCarriesTheQuestionThePlanAndEachSource()

	/**
	 * One source's text is cut at 6000 characters.
	 *
	 * @return void
	 */
	public function testASourceTextIsCutAtSixThousandCharacters(): void {
		$state = $this->state(ledger: [['url' => 'https://a.example/x', 'title' => 'Long', 'text' => str_repeat('é', 7000)]]);

		$prompt = (new ResearchReport())->prompt(state: $state);

		$this->assertStringContainsString(needle: str_repeat('é', 6000), haystack: $prompt);
		$this->assertStringNotContainsString(needle: str_repeat('é', 6001), haystack: $prompt);
	}//end testASourceTextIsCutAtSixThousandCharacters()

	/**
	 * Without a source the prompt says none could be read.
	 *
	 * @return void
	 */
	public function testWithoutASourceThePromptSaysSo(): void {
		$prompt = (new ResearchReport())->prompt(state: $this->state(ledger: []));

		$this->assertStringContainsString(needle: 'No source could be read. Say so, and claim nothing you cannot cite.', haystack: $prompt);
	}//end testWithoutASourceThePromptSaysSo()

	/**
	 * The saved report is the cap sentence, the checked text and the sources list, with empty parts left out.
	 *
	 * @return void
	 */
	public function testTheRenderedReportHasTheCapSentenceTheTextAndTheSources(): void {
		$state = $this->state(ledger: [['url' => 'https://a.example/x', 'title' => 'A page', 'text' => 't', 'fetchedAt' => '2026-12-29']]);
		$state->capReason = 'Stopped at the source limit.';
		$check = new CitationCheck(report: "  The register is public [1: \"t\"].\n", checked: 1, failed: 0);

		$rendered = (new ResearchReport())->render(state: $state, check: $check);

		$this->assertSame(
			expected: "Stopped at the source limit.\n\nThe register is public [1: \"t\"].\n\n## Sources\n\n1. A page, <https://a.example/x>, read 2026-12-29\n",
			actual: $rendered
		);

		$bare = (new ResearchReport())->render(state: $this->state(ledger: []), check: new CitationCheck(report: 'Nothing found.', checked: 0, failed: 0));
		$this->assertSame(expected: "Nothing found.\n", actual: $bare);
	}//end testTheRenderedReportHasTheCapSentenceTheTextAndTheSources()

	/**
	 * The summary is the first five text lines: blank lines and headings are skipped, lines are trimmed.
	 *
	 * @return void
	 */
	public function testTheSummaryIsTheFirstFiveTextLinesWithoutHeadings(): void {
		$checked = "# Title\r\n\r\n  One  \r\nTwo\n## Part\nThree\nFour\nFive\nSix\n";

		$summary = (new ResearchReport())->summary(checked: $checked);

		$this->assertSame(expected: ['One', 'Two', 'Three', 'Four', 'Five'], actual: $summary);
		$this->assertSame(expected: [], actual: (new ResearchReport())->summary(checked: "# Only a heading\n"));
	}//end testTheSummaryIsTheFirstFiveTextLinesWithoutHeadings()
}//end class
