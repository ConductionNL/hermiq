<?php

/**
 * Unit tests for the feedback error answers and payload of ChatFailureResponses.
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
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use OCA\Hermiq\Controller\ChatErrorResponses;
use OCA\Hermiq\Controller\ChatFailureResponses;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * The refusals of a feedback submission and the fields it saves.
 */
class ChatFeedbackResponsesTest extends TestCase
{

    /**
     * The responses under test, with a pass-through translator.
     *
     * @return ChatFailureResponses
     */
    private function responses(): ChatFailureResponses
    {
        return new ChatFailureResponses(l10n: $this->translator());
    }//end responses()

    /**
     * A pass-through translator.
     *
     * @return IL10N
     */
    private function translator(): IL10N
    {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        return $l10n;
    }//end translator()

    /**
     * Each refusal answers its status and sentences; a failure carries its detail.
     *
     * @return void
     */
    public function testFeedbackErrorAnswersEachStatus(): void
    {
        $responses = new ChatErrorResponses(l10n: $this->translator());

        $denied = $responses->feedbackError(statusCode: 403);
        self::assertSame(403, $denied->getStatus());
        self::assertSame('Access denied', $denied->getData()['error']);
        self::assertSame('You do not have access to this conversation', $denied->getData()['message']);

        $missing = $responses->feedbackError(statusCode: 404);
        self::assertSame('Message not found', $missing->getData()['error']);

        $invalid = $responses->feedbackError(statusCode: 400);
        self::assertSame('Invalid feedback type', $invalid->getData()['error']);

        $failed = $responses->feedbackError(statusCode: 500, detail: 'boom');
        self::assertSame(500, $failed->getStatus());
        self::assertSame('boom', $failed->getData()['message']);
    }//end testFeedbackErrorAnswersEachStatus()

    /**
     * A new feedback saves its fresh fields; an update keeps the stored ones and takes the new type and comment.
     *
     * @return void
     */
    public function testFeedbackPayloadKeepsStoredFieldsOnUpdate(): void
    {
        $fresh = ['messageId' => 'm', 'userId' => 'u', 'type' => 'negative', 'comment' => 'no'];
        $responses = $this->responses();
        self::assertSame($fresh, $responses->feedbackPayload(fresh: $fresh, existing: null));

        $existing = $this->createMock(ObjectEntity::class);
        $existing->method('getObject')->willReturn(['messageId' => 'm', 'userId' => 'u', 'type' => 'positive', 'comment' => '', 'agentId' => 'a']);
        $merged = $responses->feedbackPayload(fresh: $fresh, existing: $existing);
        self::assertSame('negative', $merged['type']);
        self::assertSame('no', $merged['comment']);
        self::assertSame('a', $merged['agentId']);
    }//end testFeedbackPayloadKeepsStoredFieldsOnUpdate()
}//end class
