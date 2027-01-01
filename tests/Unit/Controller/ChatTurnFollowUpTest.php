<?php

/**
 * Unit tests for the work that follows an answered chat turn.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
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
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatTurnFollowUp;
use OCA\Hermiq\Kernel\Contracts\RunStepBusInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnMirrorInterface;
use OCA\Hermiq\Kernel\Contracts\ToolAccessRequestServiceInterface;
use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The mirror, the link record, the drained tool calls and the pending approvals of a turn.
 */
class ChatTurnFollowUpTest extends TestCase
{

    /**
     * The result gains the tool calls and approvals of this conversation and agent, and the turn is mirrored.
     *
     * @return void
     *
     * @spec openspec/specs/warm-start-and-cli-step-visibility/spec.md#scenario-a-governed-tool-call-appears-as-a-step
     */
    public function testCompleteAddsToolCallsAndApprovals(): void
    {
        $conversation = $this->createMock(ObjectEntity::class);
        $conversation->method('getUuid')->willReturn('conv-1');
        $conversation->method('getObject')->willReturn(['title' => 'T']);

        $bus = $this->createMock(RunStepBusInterface::class);
        $bus->expects($this->once())->method('drain')->with('conv-1')->willReturn([['tool' => 'a']]);
        $requests = $this->createMock(ToolAccessRequestServiceInterface::class);
        $requests->expects($this->once())->method('pendingApprovals')->with('agent-1')->willReturn([['id' => 'r']]);
        $mirror = $this->createMock(TalkTurnMirrorInterface::class);
        $mirror->expects($this->once())->method('enqueue')->with(['title' => 'T'], 'conv-1', 'alice', 'Hello', 'Hi there')->willReturn(true);

        $followUp = new ChatTurnFollowUp(runStepBus: $bus, accessRequests: $requests, mirror: $mirror);
        $out      = $followUp->complete(
            result: ['message' => 'Hi there'],
            conversation: $conversation,
            params: ['message' => 'Hello', 'context' => [], 'agentUuid' => 'agent-1'],
            userId: 'alice'
        );

        self::assertSame([['tool' => 'a']], $out['toolCalls']);
        self::assertSame([['id' => 'r']], $out['pendingApprovals']);
        self::assertSame('Hi there', $out['message']);
    }//end testCompleteAddsToolCallsAndApprovals()
}//end class
