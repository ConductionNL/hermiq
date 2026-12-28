<?php

/**
 * SkillLearningsCaptureService: the extraction parser and sanitisers refuse malformed
 * model output, and the L6 evidence stamp tolerates malformed stored evidence.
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
 * @spec openspec/specs/skill-self-improvement/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\SkillLearnings\CaptureUsage;
use OCA\Hermiq\Service\SkillLearnings\ExtractionInput;
use OCA\Hermiq\Service\SkillLearningsCaptureService;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Malformed input to the capture helpers.
 */
#[CoversClass(\OCA\Hermiq\Service\SkillLearningsCaptureService::class)]
#[UsesClass(\OCA\Hermiq\Service\SkillLearnings\CaptureUsage::class)]
#[UsesClass(\OCA\Hermiq\Service\SkillLearnings\ExtractionInput::class)]
#[UsesClass(\OCA\Hermiq\Service\SkillLearnings\CaptureUsageRecorder::class)]
final class SkillLearningsCaptureServiceCoverageTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectService&\PHPUnit\Framework\MockObject\MockObject
	 */
	private ObjectService $objects;

	/**
	 * The budget double.
	 *
	 * @var BudgetService&\PHPUnit\Framework\MockObject\MockObject
	 */
	private BudgetService $budget;

	/**
	 * The service under test.
	 *
	 * @var SkillLearningsCaptureService
	 */
	private SkillLearningsCaptureService $service;

	/**
	 * Wire the doubles; redaction passes text through unchanged except "SECRET", which empties.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(originalClassName: ObjectService::class);
		$this->budget = $this->createMock(originalClassName: BudgetService::class);
		$redaction = $this->createMock(originalClassName: RedactionService::class);
		$redaction->method('redact')->willReturnCallback(static fn (string $t): string => str_replace('SECRET', '', $t));

		$this->service = new SkillLearningsCaptureService(
			$this->objects,
			$this->createMock(originalClassName: AuditTrailMapper::class),
			$this->createMock(originalClassName: ProviderFactory::class),
			$this->budget,
			$redaction,
			$this->createMock(originalClassName: LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * Call a private method.
	 *
	 * @param string $method The method.
	 * @param mixed  ...$args Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, mixed ...$args): mixed {
		return (new ReflectionMethod($this->service, $method))->invoke($this->service, ...$args);
	}//end call()

	/**
	 * Observations: non-arrays, unknown sections and redaction-empty text are dropped, long text is
	 * cut, and a pass is capped.
	 *
	 * @return void
	 */
	public function testSanitizeObservations(): void {
		$this->assertSame([], $this->call('sanitizeObservations', raw: 'nope'));

		$long = str_repeat('a', 300);
		$out = $this->call('sanitizeObservations', raw: [
			'scalar',
			['section' => 'gossip', 'text' => 'x'],
			['section' => 'patterns', 'text' => 'SECRET'],
			['section' => ' Domain ', 'text' => $long],
		]);
		$this->assertSame([['section' => 'domain', 'text' => str_repeat('a', 240)]], $out);

		$many = array_fill(0, 8, ['section' => 'patterns', 'text' => 'ok']);
		$this->assertCount(5, $this->call('sanitizeObservations', raw: $many));
	}//end testSanitizeObservations()

	/**
	 * Confirmations: non-arrays are empty; out-of-range and non-numeric entries are dropped,
	 * scalar indexes are accepted and duplicates collapse.
	 *
	 * @return void
	 */
	public function testValidConfirmationIndexes(): void {
		$this->assertSame([], $this->call('validConfirmationIndexes', raw: 'x', candidateCount: 3));
		$this->assertSame(
			[1, 2],
			$this->call('validConfirmationIndexes', raw: [['candidateIndex' => 1], '2', 2, -1, 3, 'abc', ['other' => 1]], candidateCount: 3)
		);
	}//end testValidConfirmationIndexes()

	/**
	 * Raw (unparsed) candidate lines are not offered back to the model as existing observations.
	 *
	 * @return void
	 */
	public function testThePromptSkipsRawCandidates(): void {
		$prompt = $this->call(
			'buildExtractionPrompt',
			data: ['name' => 'S'],
			input: new ExtractionInput(
				candidates: [['raw' => 'unparsed line'], ['section' => 'domain', 'text' => 'kept']],
				trace: 'T'
			)
		);

		$this->assertStringContainsString('[{"candidateIndex":1,"section":"domain","text":"kept"}]', $prompt);
		$this->assertStringNotContainsString('unparsed line', $prompt);
	}//end testThePromptSkipsRawCandidates()

	/**
	 * A response without a JSON object, or with an invalid one, extracts nothing.
	 *
	 * @return void
	 */
	public function testParseExtractionRefusesMalformedResponses(): void {
		$none = ['observations' => [], 'confirmations' => []];
		$this->assertSame($none, $this->call('parseExtraction', response: 'no json here'));
		$this->assertSame($none, $this->call('parseExtraction', response: '} backwards {'));
		$this->assertSame($none, $this->call('parseExtraction', response: 'x {not: json} y'));
		$this->assertSame(
			['observations' => [1], 'confirmations' => []],
			$this->call('parseExtraction', response: 'ok {"observations": [1]} done')
		);
	}//end testParseExtractionRefusesMalformedResponses()

	/**
	 * Usage of a capture without a schedule is not recorded at all.
	 *
	 * @return void
	 */
	public function testUsageWithoutAScheduleIsNotRecorded(): void {
		$this->objects->expects($this->never())->method('find');
		$this->call('recordCaptureUsage', usage: new CaptureUsage(scheduleUuid: '', agentId: 'a', runId: 'r', promptTokens: 1, completionTokens: 1));
	}//end testUsageWithoutAScheduleIsNotRecorded()

	/**
	 * Without an agent, the budget is checked at organisation scope (null agent), once.
	 *
	 * @return void
	 */
	public function testBudgetIsCheckedAtOrganisationScopeWithoutAnAgent(): void {
		$this->budget->expects($this->once())->method('isBlocked')->with('org-1', null)->willReturn(true);
		$this->assertTrue($this->call('isBudgetBlocked', organisation: 'org-1', agentId: ''));
		$this->assertTrue($this->call('isBudgetBlocked', organisation: 'org-1', agentId: ''));
	}//end testBudgetIsCheckedAtOrganisationScopeWithoutAnAgent()

	/**
	 * Malformed stored evidence is replaced rather than failing the stamp.
	 *
	 * @return void
	 */
	public function testStampL6ToleratesMalformedEvidence(): void {
		$this->assertSame(['l6' => ['k' => 1]], $this->service->stampL6(data: ['levelEvidence' => 'bad'], fields: ['k' => 1]));
		$this->assertSame(
			['l5' => true, 'l6' => ['k' => 2]],
			$this->service->stampL6(data: ['levelEvidence' => ['l5' => true, 'l6' => 'bad']], fields: ['k' => 2])
		);
	}//end testStampL6ToleratesMalformedEvidence()
}//end class
