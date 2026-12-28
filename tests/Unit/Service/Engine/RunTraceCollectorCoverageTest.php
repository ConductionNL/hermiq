<?php

/**
 * Coverage tests for RunTraceCollector: conditional stops, the disclosure with
 * its attempts, ensemble notes, reference answers and tool-step detection.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\RunTraceCollector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\Engine\RunTraceCollector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunProviderRecord::class)]
class RunTraceCollectorCoverageTest extends TestCase {

	/**
	 * A stop is recorded only when the turn stopped.
	 *
	 * @return void
	 */
	public function testRecordStopWhenRecordsOnlyAStop(): void {
		$trace = new RunTraceCollector();
		$trace->recordStopWhen(stopped: false, reason: 'not stopped');
		$this->assertSame([], $trace->toArray());

		$trace->recordStopWhen(stopped: true, reason: 'Tool limit reached');
		$steps = $trace->toArray();
		$this->assertCount(1, $steps);
		$this->assertSame(['guard', 'Tool limit reached', 'stopped'], [$steps[0]['type'], $steps[0]['name'], $steps[0]['outcome']]);
	}//end testRecordStopWhenRecordsOnlyAStop()

	/**
	 * Once a turn has attempts, the disclosure names every provider that received the prompt.
	 *
	 * @return void
	 */
	public function testDisclosureCarriesReceivedByOnceThereAreAttempts(): void {
		$trace = new RunTraceCollector();
		$this->assertNull($trace->providerRecord()->disclosure());

		$trace->providerRecord()->recordDisclosure(disclosure: ['feature' => 'chat', 'provider' => 'ollama', 'model' => 'qwen2.5']);
		$this->assertArrayNotHasKey('receivedBy', $trace->providerRecord()->disclosure());

		$trace->providerRecord()->recordAttempt(provider: 'anthropic', model: 'claude', outcome: 'failed', reason: 'rate_limit', durationMs: 5, received: true);
		$trace->providerRecord()->recordAttempt(provider: 'ollama', model: 'qwen2.5', outcome: 'answered', reason: '', durationMs: 7, received: true);

		$disclosure = $trace->providerRecord()->disclosure();
		$this->assertSame('ollama', $disclosure['provider']);
		$this->assertSame(
			[['provider' => 'anthropic', 'model' => 'claude'], ['provider' => 'ollama', 'model' => 'qwen2.5']],
			$disclosure['receivedBy']
		);
	}//end testDisclosureCarriesReceivedByOnceThereAreAttempts()

	/**
	 * An ensemble note is one step and reference answers are kept in order.
	 *
	 * @return void
	 */
	public function testEnsembleNoteAndReferenceAnswers(): void {
		$trace = new RunTraceCollector();
		$trace->recordNote(type: 'ensemble', note: 'Merged two references', outcome: 'ok');
		$steps = $trace->toArray();
		$this->assertSame(['ensemble', 'Merged two references', 'ok'], [$steps[0]['type'], $steps[0]['name'], $steps[0]['outcome']]);

		$this->assertSame([], $trace->providerRecord()->referenceAnswers());
		$trace->providerRecord()->recordReferenceAnswer(provider: 'openai', model: 'gpt-5', text: 'One');
		$trace->providerRecord()->recordReferenceAnswer(provider: 'mistral', model: 'large', text: 'Two');
		$this->assertSame(
			[
				['provider' => 'openai', 'model' => 'gpt-5', 'text' => 'One'],
				['provider' => 'mistral', 'model' => 'large', 'text' => 'Two'],
			],
			$trace->providerRecord()->referenceAnswers()
		);
	}//end testEnsembleNoteAndReferenceAnswers()

	/**
	 * A tool step counts whether it is still pending or already ended.
	 *
	 * @return void
	 */
	public function testHasToolStepSeesPendingAndEndedToolSteps(): void {
		$trace = new RunTraceCollector();
		$trace->endStep(token: $trace->startStep(type: 'retrieval', name: 'Context'), outcome: 'ok');
		$this->assertFalse($trace->hasToolStep());

		$token = $trace->startStep(type: 'tool', name: 'hermiq.search');
		$this->assertTrue($trace->hasToolStep());

		$trace->endStep(token: $token, outcome: 'ok');
		$this->assertTrue($trace->hasToolStep());
	}//end testHasToolStepSeesPendingAndEndedToolSteps()
}//end class
