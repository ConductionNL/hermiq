<?php

/**
 * Hermiq ChatTurnFollowUp.
 *
 * What follows an answered chat turn: the Talk mirror, the session links, the tool calls and pending approvals.
 *
 * @category Controller
 * @package  OCA\Hermiq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use OCA\Hermiq\Kernel\Contracts\RunStepBusInterface;
use OCA\Hermiq\Kernel\Contracts\TalkTurnMirrorInterface;
use OCA\Hermiq\Kernel\Contracts\ToolAccessRequestServiceInterface;
use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The work that follows an answered chat turn, split out of `ChatController::sendMessage`.
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-model-receives-the-users-turn-once
 */
class ChatTurnFollowUp
{

    /**
     * Constructor.
     *
     * @param RunStepBusInterface                   $runStepBus     The run step bus the tool calls are drained from.
     * @param ToolAccessRequestServiceInterface     $accessRequests Raises and resolves requests for tools an agent lacks.
     * @param TalkTurnMirrorInterface|null          $mirror         Mirrors a turn into the session's Talk room.
     * @param SessionLinks|null                     $sessionLinks   Records what the session is about when a turn is sent.
     */
    public function __construct(
        private readonly RunStepBusInterface $runStepBus,
        private readonly ToolAccessRequestServiceInterface $accessRequests,
        private readonly ?TalkTurnMirrorInterface $mirror=null,
        private readonly ?SessionLinks $sessionLinks=null,
    ) {
    }//end __construct()

    /**
     * Mirror and link the turn, then add its tool calls and pending approvals to the result.
     *
     * @param array<string, mixed> $result       The engine result.
     * @param ObjectEntity         $conversation The conversation the turn belongs to.
     * @param array<string, mixed> $params       The request parameters (message, context, agentUuid).
     * @param string               $userId       The speaker.
     *
     * @return array<string, mixed> The result with `toolCalls` and `pendingApprovals`.
     *
     * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
     */
    public function complete(array $result, ObjectEntity $conversation, array $params, string $userId): array
    {
        $uuid = (string)$conversation->getUuid();

        // A session with a Talk room gets this turn in the room too, queued so the answer never waits on Talk.
        $this->mirror?->enqueue(
            session: (array)$conversation->getObject(),
            sessionId: $uuid,
            userId: $userId,
            question: (string)$params['message'],
            answer: (string)($result['message'] ?? '')
        );

        // A SENT turn records what the page it came from shows; opening the panel records nothing.
        $this->sessionLinks?->recordTurn(sessionUuid: $uuid, context: (array)$params['context'], userId: $userId);

        // The tool calls this turn made over the governed MCP transport, and anything the agent waits on the owner for.
        $result['toolCalls']        = $this->runStepBus->drain(conversationId: $uuid);
        $result['pendingApprovals'] = $this->accessRequests->pendingApprovals(agentId: $params['agentUuid']);

        return $result;
    }//end complete()
}//end class
