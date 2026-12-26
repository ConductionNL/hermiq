<?php

/**
 * Hermiq ChatErrorResponses.
 *
 * The JSON error answers of the chat controller: the generic error, the access refusal and the feedback refusals.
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

use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * The JSON error answers of the chat controller, split out of `ChatController`.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */
class ChatErrorResponses
{

    /**
     * Constructor.
     *
     * @param IL10N $l10n Localization service for translations.
     */
    public function __construct(
        private readonly IL10N $l10n,
    ) {
    }//end __construct()

    /**
     * The error response of a refused or failed feedback submission.
     *
     * @param int         $statusCode The HTTP status: 400 (invalid type), 403 (no access), 404 (message not in this conversation) or 500.
     * @param string|null $detail     The failure detail for a 500, null for the fixed refusals.
     *
     * @return JSONResponse The error response.
     *
     * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
     */
    public function feedbackError(int $statusCode, ?string $detail=null): JSONResponse {
        $texts = [
            400 => [$this->l10n->t('Invalid feedback type'), $this->l10n->t('type must be "positive" or "negative"')],
            403 => [$this->l10n->t('Access denied'), $this->l10n->t('You do not have access to this conversation')],
            404 => [$this->l10n->t('Message not found'), $this->l10n->t('Message does not belong to this conversation')],
            500 => [$this->l10n->t('Failed to save feedback'), (string)$detail],
        ];
        [$error, $message] = $texts[$statusCode];

        return new JSONResponse(data: ['error' => $error, 'message' => $message], statusCode: $statusCode);
    }//end feedbackError()

    /**
     * A JSON error response: `{error, message}` with the given status.
     *
     * @param string $error      The short, translated error.
     * @param string $message    The translated or raw detail.
     * @param int    $statusCode The HTTP status.
     *
     * @return JSONResponse The error response.
     *
     * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
     */
    public function error(string $error, string $message, int $statusCode): JSONResponse {
        return new JSONResponse(data: ['error' => $error, 'message' => $message], statusCode: $statusCode);
    }//end error()

    /**
     * The 403 answer for a conversation the caller may not take part in.
     *
     * @return JSONResponse The refusal.
     *
     * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
     */
    public function accessDenied(): JSONResponse {
        return $this->error(
            error: $this->l10n->t('Access denied'),
            message: $this->l10n->t('You do not have access to this conversation'),
            statusCode: 403
        );
    }//end accessDenied()

    /**
     * The 400 answer for a request that names no conversation.
     *
     * @return JSONResponse The refusal.
     *
     * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
     */
    public function missingConversation(): JSONResponse {
        return $this->error(
            error: $this->l10n->t('Missing conversationId'),
            message: $this->l10n->t('conversationId is required'),
            statusCode: 400
        );
    }//end missingConversation()
}//end class
