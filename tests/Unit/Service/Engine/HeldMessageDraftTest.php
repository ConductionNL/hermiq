<?php

/**
 * Hermiq ToolStep and HeldMessageDraft unit tests.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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
 * @spec exclude Parameter object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Kernel\Contracts\ApprovalServiceInterface;
use OCA\Hermiq\Service\Engine\HeldMessageDraft;
use OCA\Hermiq\Service\Engine\RunStepBus;
use OCA\Hermiq\Service\Engine\ToolCall;
use OCA\Hermiq\Service\Engine\ToolRefusals;
use OCA\Hermiq\Service\Engine\ToolStep;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ToolStep and HeldMessageDraft.
 */
class HeldMessageDraftTest extends TestCase {

	/**
	 * A new tool step starts with an empty result, no duration and the ok outcome.
	 *
	 * @return void
	 */
	public function testToolStepStartsOk(): void {
		$step = new ToolStep('hermiq.sendMail', ['to' => 'a@b.c']);

		$this->assertSame('hermiq.sendMail', $step->name);
		$this->assertSame(['to' => 'a@b.c'], $step->arguments);
		$this->assertSame('', $step->result);
		$this->assertSame(0, $step->durationMs);
		$this->assertSame(RunStepBus::OUTCOME_OK, $step->outcome);
	}//end testToolStepStartsOk()

	/**
	 * The mail tool and any tool whose descriptor says it sends a message are held; others are not.
	 *
	 * @return void
	 */
	public function testHoldsMessageSendingToolsOnly(): void {
		$draft = new HeldMessageDraft(new ToolRefusals(null, null));

		$this->assertTrue($draft->holds('hermiq.sendMail', null));
		$this->assertTrue($draft->holds('custom.post', ['sendsMessage' => true]));
		$this->assertFalse($draft->holds('custom.post', ['sendsMessage' => 'yes']));
		$this->assertFalse($draft->holds('hermiq.readFile', []));
	}//end testHoldsMessageSendingToolsOnly()

	/**
	 * With output holding switched off nothing is held, not even the mail tool.
	 *
	 * @return void
	 */
	public function testHoldsNothingWhenHoldOutputIsOff(): void {
		$draft = new HeldMessageDraft(new ToolRefusals(null, null), null, null, false);

		$this->assertFalse($draft->holds('hermiq.sendMail', ['sendsMessage' => true]));
	}//end testHoldsNothingWhenHoldOutputIsOff()

	/**
	 * Without an approval service or agent the draft is refused as unavailable, not queued.
	 *
	 * @return void
	 */
	public function testHoldRefusesWhenNoApprovalRoute(): void {
		$draft  = new HeldMessageDraft(new ToolRefusals(null, null));
		$result = json_decode($draft->hold(new ToolCall('hermiq.sendMail', []), null), true);

		$this->assertSame('approval_required', $result['error']);
		$this->assertSame('unavailable', $result['status']);
		$this->assertArrayNotHasKey('approvalId', $result);
	}//end testHoldRefusesWhenNoApprovalRoute()

	/**
	 * A held draft is queued with the descriptor's editable string arguments and reported with its approval id.
	 *
	 * @return void
	 */
	public function testHoldQueuesDraftWithEditableArguments(): void {
		$approval = $this->createStub(ObjectEntity::class);
		$approval->method('getUuid')->willReturn('uuid-9');

		$service = $this->createMock(ApprovalServiceInterface::class);
		$service->expects($this->once())->method('ensurePendingToolDraft')
			->with('agent-1', 'hermiq.sendMail', ['subject' => 's'], ['subject', 'cc'])
			->willReturn($approval);

		$draft  = new HeldMessageDraft(new ToolRefusals(null, null), $service, 'agent-1');
		$result = json_decode(
			$draft->hold(new ToolCall('hermiq.sendMail', ['subject' => 's']), ['editable' => ['subject', 7, 'cc']]),
			true
		);

		$this->assertSame('held', $result['status']);
		$this->assertSame('uuid-9', $result['approvalId']);
		$this->assertSame('hermiq.sendMail', $result['toolId']);
	}//end testHoldQueuesDraftWithEditableArguments()

	/**
	 * A descriptor whose editable list is not an array falls back to subject and body.
	 *
	 * @return void
	 */
	public function testHoldFallsBackToDefaultEditableFields(): void {
		$approval = $this->createStub(ObjectEntity::class);
		$approval->method('getUuid')->willReturn('u');

		$service = $this->createMock(ApprovalServiceInterface::class);
		$service->expects($this->once())->method('ensurePendingToolDraft')
			->with('agent-1', 'hermiq.sendMail', [], ['subject', 'body'])
			->willReturn($approval);

		$draft = new HeldMessageDraft(new ToolRefusals(null, null), $service, 'agent-1');
		$draft->hold(new ToolCall('hermiq.sendMail', []), ['editable' => 'subject']);
	}//end testHoldFallsBackToDefaultEditableFields()
}//end class
