<?php

/**
 * Hermiq ConversationTitleWriter.
 *
 * Generates a conversation's title from its first user message and persists it.
 * Extracted from `Engine::maybeGenerateTitle()` so the work can run off the
 * reply's critical path (`ConversationTitleJob`) while staying directly testable
 * without a job runner (session-context-performance).
 *
 * Same organisation-scoped generation and same uniqueness pass as the synchronous
 * version it replaces. Two things deliberately differ:
 *
 * 1. It runs as the conversation's OWNER (see `write()`). A job has no session, and
 *    both the credential broker and OpenRegister RBAC refuse an anonymous principal.
 * 2. The "should this be titled?" test is the placeholder ALONE. The synchronous
 *    version also required `messageCount <= 2`, meaning "only name from the first
 *    exchange". That condition cannot survive deferral: the job runs after the reply,
 *    so a user who sends a second message before it runs would push the count past the
 *    threshold and the conversation would never be named at all — re-creating, by a
 *    different route, the permanent-placeholder bug this change exists to fix. The
 *    placeholder is the invariant that actually means "unnamed", it is re-read at write
 *    time, and it is what makes a duplicate or replayed job a no-op. The visible
 *    consequence is intended: a long conversation still stuck on the placeholder now
 *    gets named from its next message rather than staying "New conversation" forever.
 *
 * @category Service
 * @package  OCA\Hermiq\Service\Engine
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
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-deferred-title-write-preserves-the-whole-conversation-object
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service\Engine;

use OCA\Hermiq\Kernel\Contracts\ConversationTitleWriterInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Names a conversation from its first user message.
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-deferred-title-write-preserves-the-whole-conversation-object
 */
class ConversationTitleWriter implements ConversationTitleWriterInterface {
	use SanitizesForSaveTrait;

	/**
	 * OpenRegister register slug holding hermiq's engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * The titles that mean "this session has not been named yet".
	 *
	 * Both spellings are kept on purpose: rows created before the session rename
	 * hold the older one, and they must still be picked up for auto-titling.
	 *
	 * @var array<int, string>
	 */
	private const PLACEHOLDER_TITLES = ['New session', 'New conversation'];

	/**
	 * Schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads the conversation, writes the title.
	 * @param ConversationManagementHandler $conversationHandler Generates + de-duplicates the title.
	 * @param IUserSession $userSession Impersonates the conversation's owner.
	 * @param IUserManager $userManager Resolves the owner's UID to an IUser.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly ConversationManagementHandler $conversationHandler,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Generate and persist a conversation's title.
	 *
	 * Re-reads the conversation rather than trusting a payload snapshot: this runs
	 * after the reply, so the object may have moved on, and `IJobList` arguments are
	 * a JSON round-trip. The re-read also makes the "already titled" test authoritative
	 * at write time, so a retried or duplicated job cannot rename a conversation the
	 * user has since titled themselves.
	 *
	 * Never throws: a missing title is cosmetic, and this runs detached from the reply
	 * that already succeeded. Failing loudly here would turn a naming hiccup into a
	 * red job with nothing to retry usefully.
	 *
	 * Runs AS the conversation's owner. A background job has no session, and both
	 * things this needs are identity-bound: OpenRegister RBAC refuses an `update` from
	 * `Anonymous`, and the credential broker refuses to resolve a provider credential
	 * for an unauthenticated principal. Without impersonation the deferred title
	 * silently degraded to a fallback string that RBAC then refused to persist — the
	 * work happened, cost a job, and changed nothing. The owner is impersonated rather
	 * than RBAC being elevated (`runAsSystem()`) because naming a conversation from a
	 * user's own message is that user's write, not a system write.
	 *
	 * @param string $conversationId The conversation UUID.
	 * @param string $userMessage The first user message to name it from.
	 * @param string $userId The conversation owner's UID, impersonated for the
	 *                       read, the generation and the write.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-deferred-title-write-preserves-the-whole-conversation-object
	 */
	public function write(string $conversationId, string $userMessage, string $userId): void {
		$user = null;
		if ($userId !== '') {
			$user = $this->userManager->get($userId);
		}

		if ($user === null) {
			$this->logger->warning(
				message: '[ConversationTitleWriter] Owner could not be resolved — skipping rather than '
					. 'writing as Anonymous, which RBAC would refuse anyway',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'conversationId' => $conversationId,
					'userId' => $userId,
				]
			);
			return;
		}

		$priorUser = $this->userSession->getUser();
		$this->userSession->setUser($user);

		try {
			$this->writeAsOwner(conversationId: $conversationId, request: new TitleRequest(userMessage: $userMessage, userId: $userId));
		} finally {
			// Restored unconditionally: this job runs in a shared worker process, so a
			// leaked session would hand the NEXT job this user's identity.
			$this->userSession->setUser($priorUser);
		}

	}//end write()

	/**
	 * Generate and persist the title, with the owner already impersonated.
	 *
	 * @param string $conversationId The conversation UUID.
	 * @param TitleRequest $request The turn a conversation title is written from.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-the-deferred-title-write-preserves-the-whole-conversation-object
	 */
	private function writeAsOwner(string $conversationId, TitleRequest $request): void {
		$conversation = $this->conversationToTitle(conversationId: $conversationId, userId: $request->userId);
		if ($conversation === null) {
			return;
		}

		$title = $this->generateTitle(conversation: $conversation, userMessage: $request->userMessage);
		if ($title === null) {
			return;
		}

		// `saveObject()` is PUT-semantic: any schema property omitted here is written
		// back as null. So the WHOLE object is carried forward and only `title` is
		// changed — never a `['title' => …]` patch, which would silently blank
		// `userId`, `agentId` and every other field on the object.
		$conversationData = $conversation->getObject();
		$conversationData['title'] = $this->uniqueTitle(title: $title, conversationData: $conversationData);

		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $conversationData),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
				uuid: $conversationId
			)
		);
	}//end writeAsOwner()

	/**
	 * The conversation to title: it still exists, it belongs to the payload's user
	 * and it still carries a placeholder title. Null when any of that fails.
	 *
	 * @param string $conversationId The conversation UUID from the job payload.
	 * @param string $userId         The owner named by the job payload.
	 *
	 * @return ObjectEntity|null The conversation, or null when there is nothing to do.
	 */
	private function conversationToTitle(string $conversationId, string $userId): ?ObjectEntity {
		$conversation = $this->findConversation(conversationId: $conversationId);
		if ($conversation === null || $this->payloadOwnerMatches(conversation: $conversation, userId: $userId) === false) {
			return null;
		}

		if ($this->needsTitle(conversationData: $conversation->getObject()) === false) {
			return null;
		}

		return $conversation;
	}//end conversationToTitle()

	/**
	 * Find the conversation; null when it is gone (deleted before the job ran).
	 *
	 * @param string $conversationId The conversation UUID.
	 *
	 * @return ObjectEntity|null The conversation, or null.
	 */
	private function findConversation(string $conversationId): ?ObjectEntity {
		try {
			return $this->objectService->find(
				id: $conversationId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
			);
		} catch (Throwable $e) {
			$this->logger->info(
				message: '[ConversationTitleWriter] Conversation gone before it could be titled — nothing to do',
				context: ['file' => __FILE__, 'line' => __LINE__, 'conversationId' => $conversationId]
			);
			return null;
		}
	}//end findConversation()

	/**
	 * The job payload is the only thing that decided whose identity to assume, so
	 * the object itself has to confirm it. A stale or malformed payload must not be
	 * able to name someone else's conversation under their own credential.
	 *
	 * @param ObjectEntity $conversation The conversation.
	 * @param string       $userId       The owner named by the job payload.
	 *
	 * @return bool False (and a warning) when the conversation names another owner.
	 */
	private function payloadOwnerMatches(ObjectEntity $conversation, string $userId): bool {
		$owner = (string)($conversation->getObject()['userId'] ?? '');
		if ($owner === '' || $owner === $userId) {
			return true;
		}

		$this->logger->warning(
			message: '[ConversationTitleWriter] Job payload owner does not match the conversation owner — '
				. 'refusing to title it',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'conversationId' => (string)$conversation->getUuid(),
				'payloadUserId' => $userId,
			]
		);
		return false;
	}//end payloadOwnerMatches()

	/**
	 * Generate the title. Tenant-model-policy: the conversation carries its own
	 * organisation, so the effective policy is enforced on this call exactly as on
	 * the synchronous path it replaces. Deferring the work must not become a way
	 * around governance.
	 *
	 * @param ObjectEntity $conversation The conversation.
	 * @param string       $userMessage  The first user message.
	 *
	 * @return string|null The title, or null when generation failed (the conversation
	 *                     keeps its placeholder, which is a pending title, not a failure).
	 */
	private function generateTitle(ObjectEntity $conversation, string $userMessage): ?string {
		try {
			return $this->conversationHandler->generateConversationTitle(
				firstMessage: $userMessage,
				organisation: (string)($conversation->getOrganisation() ?? '')
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				message: '[ConversationTitleWriter] Title generation failed — the conversation keeps its '
					. 'placeholder, which is a pending title and not a failure state',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'conversationId' => (string)$conversation->getUuid(),
					'error' => $e->getMessage(),
				]
			);
			return null;
		}
	}//end generateTitle()

	/**
	 * The title made unique among the owner's conversations with the same agent.
	 *
	 * @param string               $title            The generated title.
	 * @param array<string, mixed> $conversationData The conversation's data.
	 *
	 * @return string The title to store.
	 */
	private function uniqueTitle(string $title, array $conversationData): string {
		$agentId = ($conversationData['agentId'] ?? null);
		if (is_string($agentId) === false || $agentId === '') {
			return $title;
		}

		return $this->conversationHandler->ensureUniqueTitle(
			baseTitle: $title,
			userId: (string)($conversationData['userId'] ?? ''),
			agentId: $agentId
		);
	}//end uniqueTitle()


	/**
	 * Whether a conversation still wants a generated title.
	 *
	 * Matches the placeholder the create path writes; a user-set title is never
	 * overwritten.
	 *
	 * @param array<string, mixed> $conversationData The conversation's object data.
	 *
	 * @return bool True when a title should be generated.
	 *
	 * @spec openspec/specs/agent-engine-port/spec.md#requirement-conversation-title-generation-does-not-block-the-reply
	 */
	private function needsTitle(array $conversationData): bool {
		$currentTitle = ($conversationData['title'] ?? null);
		if ($currentTitle === null || $currentTitle === '') {
			return true;
		}

		// Both placeholders, and case-insensitively.
		//
		// The create path writes "New session" since the session rename, but every
		// row created before it says "New conversation", and the pre-existing check
		// matched "New Conversation" with a capital C. A check that recognised only
		// the current spelling would leave every older session permanently unnamed,
		// which is invisible: the row still renders, it just never gets a title.
		foreach (self::PLACEHOLDER_TITLES as $placeholder) {
			if (stripos((string)$currentTitle, $placeholder) === 0) {
				return true;
			}
		}

		return false;
	}//end needsTitle()
}//end class
