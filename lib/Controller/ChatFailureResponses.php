<?php

/**
 * Hermiq ChatFailureResponses.
 *
 * The sentences a failed chat turn answers with and the shapes of a message and its feedback,
 * split out of `ChatController`, which keeps the routes, the conversation and the storage.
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

use Exception;
use OCA\Hermiq\Service\Agent\AgentSwitchedOffException;
use OCA\Hermiq\Service\AiFeature\DataUseViolationException;
use OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException;
use OCA\Hermiq\Service\Literacy\LiteracyRequiredException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;

/**
 * Failure sentences and message shapes of a chat turn.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */
final class ChatFailureResponses
{

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Localization service for translations.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The HTTP status for a failed turn: the exception code when it is an HTTP error
	 * status. A code outside that range is not a status — a library throwing code 0
	 * or 23 would otherwise become a nonsense response — so it becomes 500.
	 *
	 * @param Exception $exception The failure.
	 *
	 * @return int The status code.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failureStatusCode(Exception $exception): int {
		$statusCode = (int)$exception->getCode();
		if ($statusCode < 400 || $statusCode >= 600) {
			return 500;
		}

		return $statusCode;

	}//end failureStatusCode()
	/**
	 * The error sentence for a failed turn's status.
	 *
	 * @param int $statusCode The status code.
	 *
	 * @return string The translated error sentence.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function failureError(int $statusCode): string {
		return match ($statusCode) {
			400 => $this->l10n->t('Missing conversation or agentUuid'),
			401 => $this->l10n->t('Authentication required'),
			403 => $this->l10n->t('Access denied'),
			404 => $this->l10n->t('Conversation not found'),
			409 => $this->l10n->t('This agent is switched off.'),
			422 => $this->l10n->t('Message blocked by the organisation\'s guardrail policy'),
			503 => $this->l10n->t('AI service not configured'),
			default => $this->l10n->t('Failed to process message'),
		};

	}//end failureError()
	/**
	 * Replace the failure's message and code with the sentence of the first known
	 * refusal in its cause chain, so the person reads why rather than the engine's
	 * wrapped text.
	 *
	 * @param array<string, mixed> $data The failure response data.
	 * @param Exception $exception The failure.
	 *
	 * @return array<string, mixed> The response data.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function withRefusalSentence(array $data, Exception $exception): array {
		for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
			$sentence = $this->refusalSentence(cause: $cause);
			if ($sentence !== null) {
				return array_merge($data, $sentence);
			}
		}

		return $data;

	}//end withRefusalSentence()
	/**
	 * The message, stable code and (for the literacy course) link of a known refusal.
	 *
	 * @param \Throwable $cause One exception in the failure's cause chain.
	 *
	 * @return array<string, string>|null The fields to set, or null for any other exception.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function refusalSentence(\Throwable $cause): ?array {
		$errorCode = $this->refusalCode(cause: $cause);
		if ($errorCode === null) {
			return null;
		}

		$fields = ['message' => $this->refusalMessages()[$errorCode], 'errorCode' => $errorCode];
		if ($errorCode === LiteracyRequiredException::ERROR_CODE) {
			$fields['courseUrl'] = LiteracyRequiredException::COURSE_PATH;
		}

		return $fields;

	}//end refusalSentence()
	/**
	 * The stable code of a known refusal, checked in this order.
	 *
	 * @param \Throwable $cause One exception in the failure's cause chain.
	 *
	 * @return string|null The refusal's code, or null for any other exception.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function refusalCode(\Throwable $cause): ?string {
		return match (true) {
			$cause instanceof PinnedCredentialRefusedException => PinnedCredentialRefusedException::ERROR_CODE,
			$cause instanceof AgentSwitchedOffException => AgentSwitchedOffException::ERROR_CODE,
			$cause instanceof LiteracyRequiredException => LiteracyRequiredException::ERROR_CODE,
			$cause instanceof DataUseViolationException => DataUseViolationException::ERROR_CODE,
			default => null,
		};

	}//end refusalCode()
	/**
	 * The sentence the person reads for each known refusal, keyed by its code.
	 *
	 * A refused pinned credential stops the turn (operations-a-credential-per-agent);
	 * a switched-off agent gives no answer, only the sentence (agents-switch-off-and-stop);
	 * the organisation may require the course Working with AI first
	 * (compliance-ai-literacy); and it may only allow providers that never train on its
	 * data (models-no-training-guarantee).
	 *
	 * @return array<string, string> The translated sentences.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function refusalMessages(): array {
		return [
			PinnedCredentialRefusedException::ERROR_CODE => $this->l10n->t('The credential pinned to this agent cannot be used for this run.'),
			AgentSwitchedOffException::ERROR_CODE => $this->l10n->t('This agent is switched off.'),
			LiteracyRequiredException::ERROR_CODE => $this->l10n->t('Finish the short course Working with AI first.'),
			DataUseViolationException::ERROR_CODE => $this->l10n->t(
				'This assistant cannot answer: your organisation only allows AI providers that never train on its data.'
			),
		];

	}//end refusalMessages()
	/**
	 * Serialize a message object to the OR-compatible response shape.
	 *
	 * @param ObjectEntity $message The message object.
	 *
	 * @return array<string, mixed> Serialized message.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function serializeMessage(ObjectEntity $message): array {
		$data = $message->getObject();
		// The stored field is `sessionId`; the response keeps `conversationId` until the
		// frontend moves (session-api-rename). A turn written before the migration still
		// carries only the old field.
		$session = ($data['sessionId'] ?? $data['conversationId'] ?? null);

		return [
			'id' => $message->getUuid(),
			'uuid' => $message->getUuid(),
			'sessionId' => $session,
			'conversationId' => $session,
			'role' => ($data['role'] ?? null),
			'content' => ($data['content'] ?? null),
			'sources' => ($data['sources'] ?? []),
			'created' => $message->getCreated()?->format('c'),
		];
	}//end serializeMessage()
	/**
	 * Serialize a feedback object to the OR-compatible response shape.
	 *
	 * @param ObjectEntity $feedback The feedback object.
	 *
	 * @return array<string, mixed> Serialized feedback.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function serializeFeedback(ObjectEntity $feedback): array {
		$data = $feedback->getObject();

		return [
			'id' => $feedback->getUuid(),
			'uuid' => $feedback->getUuid(),
			'messageId' => ($data['messageId'] ?? null),
			'conversationId' => ($data['conversationId'] ?? null),
			'agentId' => ($data['agentId'] ?? null),
			'userId' => ($data['userId'] ?? null),
			'type' => ($data['type'] ?? null),
			'comment' => ($data['comment'] ?? null),
			'created' => $feedback->getCreated()?->format('c'),
		];
	}//end serializeFeedback()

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
	 * The fields to save for a feedback: the existing object with the new type and comment, or a fresh one.
	 *
	 * @param array<string, mixed>      $fresh    The fields of a new feedback.
	 * @param ObjectEntity|null         $existing The caller's earlier feedback on the message, if any.
	 *
	 * @return array<string, mixed> The fields to save.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
	 */
	public function feedbackPayload(array $fresh, ?ObjectEntity $existing): array {
		if ($existing === null) {
			return $fresh;
		}

		return array_merge($existing->getObject(), ['type' => $fresh['type'], 'comment' => $fresh['comment']]);
	}//end feedbackPayload()
}//end class
