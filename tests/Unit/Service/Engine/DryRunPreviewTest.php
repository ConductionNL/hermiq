<?php

/**
 * DryRunPreview: what a dry run answers with instead of calling a side-effecting tool.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\DryRunPreview;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\Hermiq\Service\Engine\WouldHaveCalled;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ToolClassificationService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(DryRunPreview::class)]
class DryRunPreviewTest extends TestCase {

	public function testWithoutClassifierEveryToolIsPreviewed(): void {
		$preview = new DryRunPreview();

		$this->assertTrue($preview->previews(toolId: 'files.read', descriptor: null));
	}//end testWithoutClassifierEveryToolIsPreviewed()

	public function testPreviewFollowsTheClassifierVerdict(): void {
		$classifier = $this->createMock(ToolClassificationService::class);
		$classifier->method('isSideEffecting')->willReturnCallback(
			static fn (string $id, ?array $descriptor = null): bool => $id === 'mail.send'
		);
		$preview = new DryRunPreview(classifier: $classifier);

		$this->assertTrue($preview->previews(toolId: 'mail.send', descriptor: null));
		$this->assertFalse($preview->previews(toolId: 'mail.list', descriptor: ['readOnly' => true]));
	}//end testPreviewFollowsTheClassifierVerdict()

	public function testRecordReturnsALabelledEnvelope(): void {
		$result = (new DryRunPreview())->record(toolId: 'mail.send', call: new WouldHaveCalled(arguments: ['to' => 'a'], traceToken: null));

		$decoded = json_decode($result, true);
		$this->assertTrue($decoded['preview']);
		$this->assertSame('mail.send', $decoded['toolId']);
		$this->assertStringContainsString('NOT actually invoked', $decoded['message']);
	}//end testRecordReturnsALabelledEnvelope()

	public function testRecordSendsThePreviewOnTheStream(): void {
		$channel = $this->createMock(StreamYieldChannel::class);
		$channel->expects($this->once())->method('emitToolResult')->with(
			$this->callback(static fn (array $p): bool => $p['toolId'] === 'mail.send' && $p['preview'] === true && $p['isError'] === false && $p['result']['preview'] === true)
		);

		(new DryRunPreview(channel: $channel))->record(toolId: 'mail.send', call: new WouldHaveCalled(arguments: [], traceToken: null));
	}//end testRecordSendsThePreviewOnTheStream()

	public function testStepWithoutTokenIsNotClosed(): void {
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->expects($this->never())->method('endStep');

		(new DryRunPreview(trace: $trace))->record(toolId: 't', call: new WouldHaveCalled(arguments: ['a' => 1], traceToken: null));
	}//end testStepWithoutTokenIsNotClosed()

	public function testWithoutRedactorEveryArgumentIsMasked(): void {
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->expects($this->once())->method('endStep')->with(
			7,
			'would-have-called',
			['arguments' => ['to' => '«redacted»', 'body' => '«redacted»']]
		);

		(new DryRunPreview(trace: $trace))->record(toolId: 't', call: new WouldHaveCalled(arguments: ['to' => 'x@y.nl', 'body' => 'secret'], traceToken: 7));
	}//end testWithoutRedactorEveryArgumentIsMasked()

	public function testRedactedArgumentsAreDecodedBackToAStructure(): void {
		$redactor = $this->createMock(RedactionService::class);
		$redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace('s3cret', '[x]', $text));
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->expects($this->once())->method('endStep')->with(3, 'would-have-called', ['arguments' => ['key' => '[x]']]);

		(new DryRunPreview(trace: $trace, redactionService: $redactor))->record(toolId: 't', call: new WouldHaveCalled(arguments: ['key' => 's3cret'], traceToken: 3));
	}//end testRedactedArgumentsAreDecodedBackToAStructure()

	public function testRedactionThatBreaksTheJsonKeepsAnOpaqueValue(): void {
		$redactor = $this->createMock(RedactionService::class);
		$redactor->method('redact')->willReturn('not json');
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->expects($this->once())->method('endStep')->with(1, 'would-have-called', ['arguments' => ['_redacted' => 'not json']]);

		(new DryRunPreview(trace: $trace, redactionService: $redactor))->record(toolId: 't', call: new WouldHaveCalled(arguments: ['a' => 'b'], traceToken: 1));
	}//end testRedactionThatBreaksTheJsonKeepsAnOpaqueValue()

	public function testArgumentsThatCannotBeEncodedAreMasked(): void {
		$trace = $this->createMock(RunTraceCollector::class);
		$trace->expects($this->once())->method('endStep')->with(2, 'would-have-called', ['arguments' => ['bad' => '«redacted»']]);
		$redactor = $this->createMock(RedactionService::class);
		$redactor->expects($this->never())->method('redact');

		(new DryRunPreview(trace: $trace, redactionService: $redactor))->record(toolId: 't', call: new WouldHaveCalled(arguments: ['bad' => "\xB1\x31"], traceToken: 2));
	}//end testArgumentsThatCannotBeEncodedAreMasked()
}//end class
