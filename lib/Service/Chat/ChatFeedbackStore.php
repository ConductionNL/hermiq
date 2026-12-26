<?php

/**
 * Hermiq: The stored feedback on chat answers: find, save and the answer-cache hook of a thumbs down.
 *
 * Split out of ChatController, which keeps the route and the order of its checks.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Chat;

use OCA\Hermiq\Service\AnswerCache\AnswerCacheService;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Reads and writes the feedback objects of chat answers.
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
 */
class ChatFeedbackStore {
	use SanitizesForSaveTrait;

	private const REGISTER_SLUG = 'hermiq';

	private const FEEDBACK_SCHEMA = 'feedback';

	private const MESSAGE_SCHEMA = 'agentsessionturn';

	/**
	 * Constructor.
	 *
	 * @param ObjectService           $objectService OpenRegister object read/write.
	 * @param AnswerCacheService|null $answerCache   The answer cache, so a thumbs down removes the entry that served a reply.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ?AnswerCacheService $answerCache=null,
	) {
	}//end __construct()

	/**
	 * Save a feedback object, creating it or updating the one with the given uuid.
	 *
	 * `_rbac: false`: Feedback grants `read` only, so the default save refuses every non-admin
	 * (hermiq#1086). The callers' participation and session checks are the guard.
	 *
	 * @param array<string, mixed> $payload The feedback fields.
	 * @param string|null          $uuid    The uuid of the feedback to update, or null to create one.
	 *
	 * @return ObjectEntity The saved feedback.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
	 */
	public function save(array $payload, ?string $uuid): ObjectEntity {
		return $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $payload),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::FEEDBACK_SCHEMA),
				uuid: $uuid
			),
			_rbac: false
		);
	}//end save()

	/**
	 * The message of a conversation, read without RBAC, or null when it is not one of that conversation's.
	 *
	 * `_rbac: false`: a turn is readable by its owner only (hermiq#976), and a participant may rate
	 * a turn somebody else's request produced; the caller's participation check and this session id
	 * check scope it to the conversation.
	 *
	 * @param string $messageId        The message UUID.
	 * @param string $conversationUuid The conversation UUID.
	 *
	 * @return ObjectEntity|null The message, or null.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
	 */
	public function messageOf(string $messageId, string $conversationUuid): ?ObjectEntity {
		$message = $this->objectService->find(
			id: $messageId,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::MESSAGE_SCHEMA),
			_rbac: false
		);
		if ($message === null || ($message->getObject()['sessionId'] ?? null) !== $conversationUuid) {
			return null;
		}

		return $message;
	}//end messageOf()

	/**
	 * Find the caller's existing feedback object for a message, if any.
	 *
	 * @param string $messageId Message UUID.
	 * @param string $userId Current user id.
	 *
	 * @return ObjectEntity|null The existing feedback object, or null.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function existing(string $messageId, string $userId): ?ObjectEntity {
		$existing = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::FEEDBACK_SCHEMA)
			->findAll(
				config: [
					'filters' => [
						'messageId' => $messageId,
						'userId' => $userId,
					],
					'limit' => 1,
				]
			);

		foreach ($existing as $candidate) {
			if ($candidate instanceof ObjectEntity) {
				return $candidate;
			}
		}

		return null;
	}//end existing()

	/**
	 * Delete the answer-cache entry that served a message given a thumbs down.
	 *
	 * Anyone who may rate the turn may remove the entry, so a wrong cached
	 * answer is not served again. A message the model answered carries no entry.
	 *
	 * @param string       $type    The feedback type, `positive` or `negative`.
	 * @param ObjectEntity $message The rated message.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/models-prompt-and-answer-cache/specs/answer-cache/spec.md#requirement-cached-answers-can-be-cleared-and-expire-req-acache-004
	 */
	public function forgetCachedAnswer(string $type, ObjectEntity $message): void {
		if ($type !== 'negative' || $this->answerCache === null) {
			return;
		}

		$served = ($message->getObject()['answerCache'] ?? null);
		if (is_array($served) === false) {
			return;
		}

		$entryId = (string)($served['entryId'] ?? '');
		if ($entryId !== '') {
			$this->answerCache->remove(entryId: $entryId);
		}
	}//end forgetCachedAnswer()
}//end class
