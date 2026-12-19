<?php

/**
 * Hermiq SessionController.
 *
 * AI conversation CRUD endpoints, ported route-for-route from OpenRegister's
 * OpenRegister ConversationController (agent-engine-port) and re-pointed at `Session`/
 * `Message`/`Feedback` objects in the `hermiq` OpenRegister register via
 * ObjectService — no OR QBMappers.
 *
 * Adaptations vs the OR ground truth:
 * - Object ids are UUID strings; organisation scoping is inherited from
 *   ObjectService multitenancy (OR filtered by OrganisationService + SQL).
 * - Soft delete (archive) is a payload-level marker (`metadata.deletedAt` /
 *   `metadata.deletedBy`) because the hermiq `conversation` schema declares no
 *   deletedAt column and ObjectService exposes no restore for its own
 *   entity-envelope soft delete. Permanent deletion delegates to
 *   `ObjectService::deleteObject()` (OR's audited delete path) — irreversible
 *   through any Hermiq surface.
 * - The `_deleted` index filter partitions the caller's conversations in PHP
 *   on that marker (bounded fetch); OR filtered in SQL.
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
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Controller;

use Exception;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\AgentAccessServiceInterface;
use OCA\Hermiq\Kernel\Contracts\AnswerProvenanceWriterInterface;
use OCA\Hermiq\Kernel\Contracts\EngineInterface;
use OCA\Hermiq\Kernel\Contracts\MemoryServiceInterface;
use OCA\Hermiq\Kernel\Contracts\SessionPendingApprovalsInterface;
use OCA\Hermiq\Kernel\Contracts\SessionShareServiceInterface;
use OCA\Hermiq\Kernel\Contracts\TalkSessionRoomInterface;
use OCA\Hermiq\Service\Chat\SessionArchive;
use OCA\Hermiq\Service\Chat\SessionBulk;
use OCA\Hermiq\Service\Chat\SessionCollaborators;
use OCA\Hermiq\Service\Chat\SessionLinkScope;
use OCA\Hermiq\Service\Chat\SessionProjects;
use OCA\Hermiq\Service\Chat\SessionResponses;
use OCA\Hermiq\Service\Chat\SessionSchemas;
use OCA\Hermiq\Service\Chat\SessionSerializer;
use OCA\Hermiq\Service\Chat\SessionLinks;
use OCA\Hermiq\Service\Chat\SessionSubject;
use OCA\Hermiq\Service\Engine\SanitizesForSaveTrait;
use OCA\Hermiq\Service\MemoryService;
use OCA\Hermiq\Service\SessionSearchService;
use OCA\Hermiq\Service\SessionShareService;
use OCA\Hermiq\Service\Talk\ConversationParticipation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * CRUD operations for conversations with per-object ownership guards.
 *
 * Every `@NoAdminRequired` method that takes a conversation uuid verifies
 * `userId` ownership on the payload in the method body (gate-7 no-admin-idor);
 * organisation isolation is applied by ObjectService multitenancy on the read
 * itself.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   Ported conversation surface
 * composes the engine facade (title generation), the OR object read/write path,
 * session and logging.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Route-for-route port of OR's
 * OpenRegister ConversationController (8 endpoints incl. the archive/restore lifecycle);
 * splitting would break the structural-parity review against the OR original.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)     Same reason, and the class sat
 * just under the 1000-line threshold before talk-agent-sessions pushed it over.
 * Everything that could honestly leave did leave: creating the session's room,
 * recording it, and deciding whether a rename may touch it all live in
 * TalkSessionRoom, so this class only calls them. What remains is the ported
 * endpoint surface itself, which is exactly what must not be split.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) carried in with session-entity-links; splitting it is follow-
 * up work, not part of this merge.
 */
class SessionController extends Controller {
	use SanitizesForSaveTrait;

	/**
	 * OpenRegister register slug that holds Hermiq agent-engine objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = SessionSchemas::REGISTER_SLUG;

	/**
	 * Schema slug for conversation objects.
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = SessionSchemas::CONVERSATION_SCHEMA;

	/**
	 * Schema slug for message objects.
	 *
	 * @var string
	 */
	private const MESSAGE_SCHEMA = SessionSchemas::MESSAGE_SCHEMA;

	/**
	 * Upper bound on the per-user conversation fetch used by index() to
	 * partition active vs archived threads in PHP (see class docblock
	 * adaptation note).
	 *
	 * @var int
	 */
	private const MAX_CONVERSATION_SCAN = SessionSchemas::MAX_CONVERSATION_SCAN;

	/**
	 * Creates and renames the Talk room a session owns.
	 *
	 * @var TalkSessionRoomInterface
	 */
	private readonly TalkSessionRoomInterface $sessionRoom;

	/**
	 * Decides whether the caller may use an agent.
	 *
	 * @var AgentAccessServiceInterface
	 */
	private readonly AgentAccessServiceInterface $agentAccess;

	/**
	 * Reads and filters on the record a session is about.
	 *
	 * @var SessionSubject
	 */
	private readonly SessionSubject $subject;

	/**
	 * The approvals a session's agent waits on.
	 *
	 * @var SessionPendingApprovalsInterface
	 */
	private readonly SessionPendingApprovalsInterface $pendingApprovals;

	/**
	 * Finds the caller's own sessions by title and turn text, built on first use.
	 *
	 * @var SessionSearchService|null
	 */
	private ?SessionSearchService $sessionSearch = null;

	/**
	 * Records and removes what a session is about (session-entity-links).
	 *
	 * @var SessionLinks|null
	 */
	private readonly ?SessionLinks $links;

	/**
	 * The archive, restore and delete operations of a conversation.
	 *
	 * @var SessionArchive
	 */
	private readonly SessionArchive $archive;

	/**
	 * The API shape of conversations and turns.
	 *
	 * @var SessionSerializer
	 */
	private readonly SessionSerializer $serializer;

	/**
	 * The standard error responses.
	 *
	 * @var SessionResponses
	 */
	private readonly SessionResponses $responses;

	/**
	 * The project a new conversation starts in.
	 *
	 * @var SessionProjects
	 */
	private readonly SessionProjects $projects;

	/**
	 * The scope a list is narrowed to by a linked object.
	 *
	 * @var SessionLinkScope
	 */
	private readonly SessionLinkScope $linkScope;

	/**
	 * Bulk archive, restore and delete.
	 *
	 * @var SessionBulk
	 */
	private readonly SessionBulk $bulk;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request object.
	 * @param EngineInterface $engine In-app agent engine facade (unique-title generation).
	 * @param ObjectService $objectService OpenRegister object read/write (single write-path).
	 * @param IUserSession $userSession Resolves the requesting user.
	 * @param LoggerInterface $logger PSR-3 logger.
	 * @param SessionCollaborators $collaborators The Talk room, agent access, subject and pending approvals.
	 * @param ConversationParticipation $participation Owner-or-listed-participant read check.
	 * @param AnswerProvenanceWriterInterface|null $provenanceWriter How an answer came about, in the reader's language.
	 * @param SessionShareServiceInterface|null $shares Who a session is shared with, read-only (chat-fork-and-share-link).
	 * @param MemoryServiceInterface|null $memoryService Names a new project's memory when a session starts in it
	 *                                                   (memory-project-scopes); null on an older wiring.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) carried in with this batch's feature work; splitting it
	 * is follow-up work, not part of this merge.
	 */
	public function __construct(
		IRequest $request,
		private readonly EngineInterface $engine,
		private readonly ObjectService $objectService,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		SessionCollaborators $collaborators,
		private readonly ConversationParticipation $participation = new ConversationParticipation(),
		private readonly ?AnswerProvenanceWriterInterface $provenanceWriter = null,
		private readonly ?SessionShareServiceInterface $shares = null,
		private readonly ?MemoryServiceInterface $memoryService = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
		$this->sessionRoom = $collaborators->sessionRoom;
		$this->agentAccess = $collaborators->agentAccess;
		$this->subject = $collaborators->subject;
		$this->pendingApprovals = $collaborators->pendingApprovals;
		$this->links = $collaborators->links;
		[$this->archive, $this->serializer, $this->responses, $this->bulk, $this->linkScope, $this->projects] = $this->buildHelpers();
	}//end __construct()

	/**
	 * Build the session helpers (archive, serializer, responses, bulk, link scope, projects).
	 *
	 * @return array{0: SessionArchive, 1: SessionSerializer, 2: SessionResponses, 3: SessionBulk, 4: SessionLinkScope, 5: SessionProjects}
	 */
	private function buildHelpers(): array {
		$archive = new SessionArchive(objectService: $this->objectService, logger: $this->logger);
		$serializer = new SessionSerializer(
			participation: $this->participation,
			subject: $this->subject,
			provenanceWriter: $this->provenanceWriter,
			shares: $this->shares
		);
		$responses = new SessionResponses();
		$bulk = new SessionBulk(archive: $archive, logger: $this->logger);
		$linkScope = new SessionLinkScope();
		$projects = new SessionProjects(memoryService: $this->memoryService);

		return [$archive, $serializer, $responses, $bulk, $linkScope, $projects];
	}//end buildHelpers()

	/**
	 * List conversations for the current user.
	 *
	 * Supports filtering with query parameters:
	 * - _deleted: boolean (true = archived conversations, false/default = active)
	 * - subject: string (only sessions about this record, latest activity first)
	 * - linkedType + linkedId: string (only sessions linked to this entity, the most
	 *   recently used link first; the response then names the `scope` and its label)
	 * - search: string (at least two characters: only the caller's own sessions whose
	 *   title or turn text matches, each with its `match`)
	 * - limit / _limit: int (default: 50)
	 * - offset / _offset: int (default: 0)
	 *
	 * @return JSONResponse JSON response with the list of conversations.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/session-surface/spec.md#requirement-the-session-list-can-be-narrowed-to-one-record
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-search-their-own-sessions-by-title-and-content-req-ssrch-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionLinks is a set of pure functions over session data; it
	 * holds no state to inject.
	 */
	public function index(): JSONResponse {
		try {
			$userId = $this->requireUserId();

			// Get query parameters.
			$params = $this->request->getParams();
			$limit = (int)($params['limit'] ?? $params['_limit'] ?? 50);
			$offset = (int)($params['offset'] ?? $params['_offset'] ?? 0);
			$showDeleted = filter_var(($params['_deleted'] ?? false), FILTER_VALIDATE_BOOLEAN);
			if (filter_var(($params['shared'] ?? false), FILTER_VALIDATE_BOOLEAN) === true) {
				return $this->sharedIndex(userId: $userId, limit: $limit, offset: $offset);
			}

			// Fetch the caller's conversations (org-scoped by ObjectService
			// multitenancy, user-scoped by the payload filter) and partition
			// on the archive marker.
			$all = $this->subject->about(
				sessions: $this->listReadableSessions(userId: $userId),
				objectUuid: ($params['subject'] ?? null)
			);
			// Session-entity-links D3: the scoped list is filtered here, over every
			// readable session, never over a page the client already has.
			$scope = $this->linkScope->linkScope(params: $params);
			$all = SessionLinks::about(sessions: $all, type: $scope['type'], id: $scope['id']);

			$matching = [];
			foreach ($all as $conversation) {

				if ($this->archive->isArchived(conversation: $conversation) === $showDeleted) {
					$matching[] = $conversation;
				}
			}

			$term = (string)($params['search'] ?? '');
			if (SessionSearchService::searches(term: $term) === true) {
				return $this->searchResponse(
					userId: $userId,
					term: trim($term),
					sessions: $matching,
					window: ['limit' => $limit, 'offset' => $offset, 'truncated' => count($all) >= self::MAX_CONVERSATION_SCAN]
				);
			}

			$total = count($matching);
			$page = array_slice($matching, $offset, $limit);

			$data = [
				'results' => array_map(
					fn (ObjectEntity $conv): array => $this->serializer->serializeConversation(conversation: $conv, userId: $userId),
					$page
				),
				'total' => $total,
				'limit' => $limit,
				'offset' => $offset,
			];
			if ($scope['type'] !== '' && $scope['id'] !== '') {
				$data['scope'] = $this->linkScope->scopeOf(scope: $scope, sessions: $matching);
			}

			return new JSONResponse(data: $data, statusCode: 200);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to list conversations',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to fetch conversations',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end index()

	/**
	 * Remove one link from a session (DELETE /api/sessions/{uuid}/links?type=&id=).
	 *
	 * A link is recorded automatically when a turn is sent, so the person it
	 * describes must be able to remove it (session-entity-links). Only the
	 * owner may; afterwards the session no longer shows in that entity's
	 * scoped list.
	 *
	 * @param string $uuid The session.
	 *
	 * @return JSONResponse 200 with the session; 400 without type or id; 403 not the owner;
	 *                      404 unknown session or no such link; 503 when links are unavailable.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/specs/session-entity-links/spec.md
	 */
	public function removeLink(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$session = $this->archive->findSession(uuid: $uuid);
			if ($session === null) {
				return $this->responses->notFoundResponse();
			}

			// Modify guard (gate-7): only the owning user may change what a session says it is about.
			if (($session->getObject()['userId'] ?? null) !== $userId) {
				return $this->responses->accessDeniedResponse(action: 'modify');
			}

			$scope = $this->linkScope->linkScope(params: ['linkedType' => $this->request->getParam('type'), 'linkedId' => $this->request->getParam('id')]);
			if ($scope['type'] === '' || $scope['id'] === '') {
				return new JSONResponse(
					data: ['error' => 'Bad request', 'message' => 'Name the link to remove with type and id.'],
					statusCode: 400
				);
			}

			if ($this->links === null) {
				return new JSONResponse(
					data: ['error' => 'Unavailable', 'message' => 'Session links are not available.'],
					statusCode: 503
				);
			}

			$updated = $this->links->remove(session: $session, type: $scope['type'], id: $scope['id']);
			if ($updated === null) {
				return new JSONResponse(
					data: ['error' => 'Not found', 'message' => 'This session has no such link.'],
					statusCode: 404
				);
			}

			return new JSONResponse(data: $this->serializer->serializeConversation(conversation: $updated, userId: $userId), statusCode: 200);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Could not remove a session link',
				context: ['session' => $uuid, 'error' => $e->getMessage()]
			);

			$status = 500;
			if ((int)$e->getCode() === 401) {
				$status = 401;
			}

			return new JSONResponse(
				data: ['error' => 'Failed to remove the link', 'message' => $e->getMessage()],
				statusCode: $status
			);
		}//end try
	}//end removeLink()

	/**
	 * The list envelope of a search: the caller's own matching sessions in the
	 * tab, each serialised with its `match`.
	 *
	 * @param string                                          $userId   The caller.
	 * @param string                                          $term     The search term.
	 * @param ObjectEntity[]                                  $sessions The sessions of the current tab.
	 * @param array{limit: int, offset: int, truncated: bool} $window   The page, and whether the session scan hit its cap.
	 *
	 * @return JSONResponse The list envelope.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-search-their-own-sessions-by-title-and-content-req-ssrch-001
	 */
	private function searchResponse(string $userId, string $term, array $sessions, array $window): JSONResponse {
		$this->sessionSearch ??= new SessionSearchService(objectService: $this->objectService);
		$hits = $this->sessionSearch->search(userId: $userId, term: $term, sessions: $sessions);
		$page = array_slice($hits, $window['offset'], $window['limit']);

		return new JSONResponse(
			data: [
				'results' => array_map(
					fn (array $hit): array => $this->serializer->serializeConversation(conversation: $hit['session'], userId: $userId) + ['match' => $hit['match']],
					$page
				),
				'total' => count($hits),
				'limit' => $window['limit'],
				'offset' => $window['offset'],
				'search' => $term,
				'truncated' => $window['truncated'],
			],
			statusCode: 200
		);
	}//end searchResponse()

	/**
	 * Get a single conversation (without messages).
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response with conversation details.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function show(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$sharedResponse = $this->sharedShow(uuid: $uuid, userId: $userId);
			if ($sharedResponse !== null) {
				return $sharedResponse;
			}

			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Ownership guard (gate-7): only the owner or a listed participant may read the thread.
			if ($this->participation->mayTakeTurn(conversationData: $conversation->getObject(), userId: $userId) === false) {
				return $this->responses->accessDeniedResponse(action: 'access');
			}

			// Build response without messages; message count fetched separately.
			$response = $this->serializer->serializeConversation(conversation: $conversation, userId: $userId);

			$response['messageCount'] = $this->archive->countMessages(conversationId: $uuid);

			return new JSONResponse(data: $response, statusCode: 200);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to get conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to fetch conversation',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end show()

	/**
	 * Get messages for a conversation.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response with conversation messages.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/session-surface/spec.md#requirement-a-sessions-messages-come-with-the-approvals-waiting-on-its-owner
	 */
	public function messages(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$sharedResponse = $this->sharedMessages(uuid: $uuid, userId: $userId);
			if ($sharedResponse !== null) {
				return $sharedResponse;
			}

			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Ownership guard (gate-7): only the owner or a listed participant may read the thread.
			if ($this->participation->mayTakeTurn(conversationData: $conversation->getObject(), userId: $userId) === false) {
				return $this->responses->accessDeniedResponse(action: 'access');
			}

			return $this->messagePage(
				uuid: $uuid,
				pendingApprovals: $this->pendingApprovals->forSession(session: $conversation->getObject(), uid: $userId)
			);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to get messages',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to fetch messages',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end messages()

	/**
	 * One page of a session's turns, oldest first, with the unpaged total and
	 * the approvals the session's agent waits on.
	 *
	 * The caller has already checked that the user may read the thread.
	 *
	 * @param string $uuid Conversation UUID.
	 * @param array<int, array<string, mixed>> $pendingApprovals The session's pending approvals.
	 *
	 * @return JSONResponse The page of turns.
	 *
	 * @throws Exception If the turn read fails; messages() turns it into its error envelope.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/session-surface/spec.md#requirement-a-sessions-messages-come-with-the-approvals-waiting-on-its-owner
	 */
	private function messagePage(string $uuid, array $pendingApprovals): JSONResponse {
		// Get query parameters for pagination.
		$params = $this->request->getParams();
		$limit = (int)($params['limit'] ?? $params['_limit'] ?? 50);
		$offset = (int)($params['offset'] ?? $params['_offset'] ?? 0);

		// Get messages with pagination (oldest-first, mirroring OR).
		// _rbac false: a SessionTurn is readable by its owner only (hermiq#976), and
		// in a shared session the other participants' turns are owned by them. The
		// ownership guard in messages() already decided this caller may read the thread.
		$messages = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::MESSAGE_SCHEMA)
			->findAll(
				config: [
					'filters' => ['sessionId' => $uuid],
					'sort' => ['_created' => 'ASC'],
					'limit' => $limit,
					'offset' => $offset,
				],
				_rbac: false
			);
		$messages = array_values(array_filter($messages, static fn ($msg): bool => $msg instanceof ObjectEntity));

		return new JSONResponse(
			data: [
				'results' => array_map(
					fn (ObjectEntity $msg): array => $this->serializer->serializeMessage(message: $msg),
					$messages
				),
				'total' => $this->archive->countMessages(conversationId: $uuid),
				'limit' => $limit,
				'offset' => $offset,
				'pendingApprovals' => $pendingApprovals,
			],
			statusCode: 200
		);
	}//end messagePage()

	/**
	 * Create a new conversation.
	 *
	 * Mirrors OR ConversationController::create(); accepts `agentId` or
	 * `agentUuid` (both are the agent object UUID in hermiq). The organisation
	 * is assigned by ObjectService multitenancy on save.
	 *
	 * 🔑 WHO MAY CREATE IS DECIDED HERE, NOT IN THE REGISTER (hermiq#1086). The
	 * Session schema grants an owner-scoped `read` and lists no `create`, on
	 * purpose (hermiq#319, PrivateSchemaReadRulesTest::testWriteActionsStayOmitted):
	 * a `create` grant would let any signed-in user POST a session with somebody
	 * else's `userId` through the object API. OpenRegister therefore refuses the
	 * default `_rbac: true` save to every non-admin, which made chat admin-only.
	 * This method is the guard instead: the caller is resolved, the agent must be
	 * one the caller may use, and `userId` is always the caller. The save then runs
	 * with `_rbac: false`, as GoalService::set() does for the owner-scoped Goal
	 * schema. OpenRegister still stamps `_owner` from the user session, so the
	 * owner-only read and the owner admit on later updates keep working.
	 *
	 * @return JSONResponse Created conversation.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 */
	public function create(): JSONResponse {
		try {
			$userId = $this->requireUserId();

			// Get request data.
			$data = $this->request->getParams();

			$requested = (string)($data['agentId'] ?? $data['agentUuid'] ?? '');
			if ($requested === '') {
				return new JSONResponse(
					data: [
						'error' => 'Agent required',
						'message' => 'Choose an agent to start a session with.',
					],
					statusCode: 400
				);
			}

			// A private agent the caller may not use answers exactly like a missing
			// one, so this path cannot confirm that it exists (ADR-005 Rule 3).
			$agent = $this->agentAccess->loadAccessibleAgent(agentId: $requested, userId: $userId);
			if ($agent === null) {
				return new JSONResponse(
					data: [
						'error' => 'Agent not found',
						'message' => 'This agent does not exist or is not shared with you.',
					],
					statusCode: 404
				);
			}

			$project = self::requestedProject(data: $data);
			if ($project === false) {
				return $this->projects->invalidProjectResponse();
			}

			$start = [
				'agentId' => (string)$agent->getUuid(),
				'title' => ($data['title'] ?? null),
				'metadata' => $this->subject->checkedMetadata(metadata: ($data['metadata'] ?? []), stored: null),
			];

			$conversation = $this->startSession(userId: $userId, start: $this->projects->inProject(start: $start, project: $project));

			return $this->createdResponse(conversation: $conversation, userId: $userId);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to create conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to create conversation',
					'message' => $e->getMessage(),
				],
				statusCode: $this->responses->failureStatus(error: $e)
			);
		}//end try
	}//end create()

	/**
	 * Save a new session for the caller and attach its Talk room.
	 *
	 * The caller has already been resolved and allowed to use the agent; `userId`
	 * is always the caller. The save runs with `_rbac: false` (see create()), and
	 * uuid, timestamps and organisation are assigned by ObjectService.
	 *
	 * @param string $userId The caller.
	 * @param array{agentId: string, title: mixed, metadata: mixed, projectKey?: string} $start The agent, the requested title
	 *                                                                                         (null for a generated one), the
	 *                                                                                         metadata and the project, if any.
	 *
	 * @return ObjectEntity The saved session with its room.
	 *
	 * @throws Exception If the save fails; create() turns it into its error envelope.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function startSession(string $userId, array $start): ObjectEntity {
		$agentId = $start['agentId'];

		// Generate unique title if not provided.
		$title = $start['title'];
		if ($title === null) {
			$title = $this->engine->ensureUniqueTitle(
				baseTitle: 'New Conversation',
				userId: $userId,
				agentId: $agentId
			);
		}

		$session = [
			'userId' => $userId,
			'agentId' => $agentId,
			'title' => $title,
			'metadata' => $start['metadata'],
		];
		// The project is fixed for the life of the session: update() never writes it.
		if (isset($start['projectKey']) === true) {
			$session['projectKey'] = $start['projectKey'];
		}

		$conversation = $this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $session),
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)),
			_rbac: false
		);

		return $this->sessionRoom->attachToSession(
			conversation: $conversation,
			title: (string)$title,
			ownerUid: $userId,
			agentId: $agentId
		);
	}//end startSession()

	/**
	 * The project a new session asks for: none (null), a key and name, or false
	 * when the key is malformed. A new project may be named without a key; its
	 * key is then made from the name.
	 *
	 * @param array<string, mixed> $data The request parameters (`projectKey`, `projectName`).
	 *
	 * @return array{projectKey: string, projectName: string}|false|null
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) MemoryService is used through its static API (a pure helper or
	 * named constructor) with no state to inject.
	 */
	public static function requestedProject(array $data): array|false|null {
		$key  = trim((string)($data['projectKey'] ?? ''));
		$name = trim((string)($data['projectName'] ?? ''));
		if ($key === '' && $name === '') {
			return null;
		}

		if ($key === '') {
			$key = self::projectKeyFromName(name: $name);
		}

		if (MemoryService::isProjectKey(key: $key) === false) {
			return false;
		}

		return ['projectKey' => $key, 'projectName' => mb_substr($name, 0, 200)];
	}//end requestedProject()

	/**
	 * A project key made from a readable name: lower case, letters and digits
	 * kept, everything else one hyphen, at most 64 characters.
	 *
	 * @param string $name The project's name.
	 *
	 * @return string The key; '' when the name has no letter or digit.
	 *
	 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
	 */
	public static function projectKeyFromName(string $name): string {
		$ascii = $name;
		if (function_exists('iconv') === true) {
			$converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
			if ($converted !== false) {
				$ascii = $converted;
			}
		}

		$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');

		return rtrim(substr($slug, 0, 64), '-');
	}//end projectKeyFromName()

	/**
	 * Log a started session and answer 201 with it.
	 *
	 * @param ObjectEntity $conversation The saved session.
	 * @param string $userId The caller.
	 *
	 * @return JSONResponse The created session.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function createdResponse(ObjectEntity $conversation, string $userId): JSONResponse {
		$this->logger->info(
			message: '[SessionController] Conversation created',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'uuid' => $conversation->getUuid(),
				'userId' => $userId,
				'organisation' => $conversation->getOrganisation(),
			]
		);

		return new JSONResponse(data: $this->serializer->serializeConversation(conversation: $conversation), statusCode: 201);
	}//end createdResponse()

	/**
	 * Update a conversation (e.g., rename).
	 *
	 * SECURITY: only `title` and `metadata` are writable; immutable fields
	 * (userId, agentId, and the entity-level owner/organisation, which live
	 * outside the payload entirely) are never taken from the request.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response with the updated conversation.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function update(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Modify guard (gate-7): only the owning user may modify.
			if (($conversation->getObject()['userId'] ?? null) !== $userId) {
				return $this->responses->accessDeniedResponse(action: 'modify');
			}

			// Get request data.
			$data = $this->request->getParams();

			$payload = $this->subject->writablePayload(stored: $conversation->getObject(), data: $data);

			$updated = $this->objectService->saveObject(
				object: $this->sanitizeForSave(data: $payload),
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
					uuid: $uuid
				)
			);

			if (($data['title'] ?? null) !== null) {
				$this->sessionRoom->renameIfOwned(session: $payload);
			}

			$this->logger->info(
				message: '[SessionController] Conversation updated',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
				]
			);

			return new JSONResponse(data: $this->serializer->serializeConversation(conversation: $updated), statusCode: 200);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to update conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to update conversation',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end update()

	/**
	 * Soft delete a conversation (archive); a second delete on an already
	 * archived conversation deletes it permanently — mirroring OR's
	 * two-step destroy() semantics.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response confirming the deletion.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function destroy(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Modify guard (gate-7): only the owning user may delete.
			if (($conversation->getObject()['userId'] ?? null) !== $userId) {
				return $this->responses->accessDeniedResponse(action: 'delete');
			}

			// Already archived: a second delete is permanent.
			if ($this->archive->isArchived(conversation: $conversation) === true) {
				$this->logger->info(
					message: '[SessionController] Permanently deleting archived conversation',
					context: [
						'file' => __FILE__,
						'line' => __LINE__,
						'uuid' => $uuid,
					]
				);

				// Feedback, then messages, then the conversation (OR's ordering).
				return $this->archive->purgeConversation(uuid: $uuid);
			}

			// First delete - perform soft delete (archive marker on the payload).
			$this->archive->setArchiveMarker(conversation: $conversation, deletedBy: $userId);
			return $this->archive->archivedResponse(uuid: $uuid);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to delete conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to delete conversation',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end destroy()

	/**
	 * Restore a soft-deleted (archived) conversation.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response with the restored conversation.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function restore(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Modify guard (gate-7): only the owning user may restore.
			if (($conversation->getObject()['userId'] ?? null) !== $userId) {
				return $this->responses->accessDeniedResponse(action: 'restore');
			}

			$restored = $this->archive->clearArchiveMarker(conversation: $conversation, uuid: $uuid);

			$this->logger->info(
				message: '[SessionController] Conversation restored',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
				]
			);

			return new JSONResponse(data: $this->serializer->serializeConversation(conversation: $restored), statusCode: 200);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to restore conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to restore conversation',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end restore()

	/**
	 * Archive, restore or permanently delete several of the caller's sessions.
	 *
	 * Body `{action, uuids}`: `action` is `archive`, `restore` or `delete`, and
	 * `uuids` names 1 to 100 sessions. Each uuid is checked as the caller's own,
	 * like the single routes; one that is not, or that does not exist, answers
	 * `not_found`, so the route cannot probe other people's sessions. A request
	 * that does not fit answers 400 and changes nothing.
	 *
	 * @return JSONResponse Each uuid with `ok`, `not_found` or `refused`.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-session-search-and-bulk-delete/specs/session-surface/spec.md#requirement-a-person-can-archive-restore-or-delete-several-sessions-in-one-action-req-ssrch-002
	 */
	public function bulk(): JSONResponse {
		try {
			$userId = $this->requireUserId();
		} catch (Exception $e) {
			return new JSONResponse(data: ['error' => 'Authentication required'], statusCode: 401);
		}

		$action = $this->request->getParam('action');
		$uuids = $this->request->getParam('uuids');
		$refusal = $this->bulk->bulkRefusal(action: $action, uuids: $uuids);
		if ($refusal !== null) {
			return new JSONResponse(data: ['error' => $refusal], statusCode: 400);
		}

		$results = [];
		foreach (array_values(array_unique(array_map('strval', $uuids))) as $uuid) {
			$results[] = ['uuid' => $uuid, 'status' => $this->bulk->bulkOne(action: (string)$action, uuid: $uuid, userId: $userId)];
		}

		return new JSONResponse(data: ['action' => $action, 'results' => $results], statusCode: 200);
	}//end bulk()

	/**
	 * Hard delete a conversation permanently.
	 *
	 * Mirrors OR ConversationController::destroyPermanent(): deletes the
	 * conversation's feedback, then its messages, then the conversation itself.
	 *
	 * @param string $uuid Conversation UUID.
	 *
	 * @return JSONResponse JSON response confirming permanent deletion.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	public function destroyPermanent(string $uuid): JSONResponse {
		try {
			$userId = $this->requireUserId();
			$conversation = $this->archive->findSession(uuid: $uuid);
			if ($conversation === null) {
				return $this->responses->notFoundResponse();
			}

			// Modify guard (gate-7): only the owning user may delete.
			if (($conversation->getObject()['userId'] ?? null) !== $userId) {
				return $this->responses->accessDeniedResponse(action: 'delete');
			}

			return $this->archive->purgeConversation(uuid: $uuid);
		} catch (Exception $e) {
			$this->logger->error(
				message: '[SessionController] Failed to permanently delete conversation',
				context: [
					'file' => __FILE__,
					'line' => __LINE__,
					'uuid' => $uuid,
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString(),
				]
			);

			return new JSONResponse(
				data: [
					'error' => 'Failed to permanently delete conversation',
					'message' => $e->getMessage(),
				],
				statusCode: 500
			);
		}//end try
	}//end destroyPermanent()

	/**
	 * Every session the user may read: the ones they own, then the ones they are listed
	 * in, de-duplicated, newest first. The participants filter is a JSON-array contains
	 * match in OpenRegister; the permission is re-checked here, so a wider match can
	 * never list a session the user may not read.
	 *
	 * @param string $userId The caller.
	 *
	 * @return ObjectEntity[] The sessions.
	 *
	 * @spec openspec/specs/session-participants/spec.md#requirement-an-invited-colleague-reads-and-takes-turns-req-spart-002
	 */
	private function listReadableSessions(string $userId): array {
		$sessions = [];
		foreach (['userId', 'participants'] as $field) {
			$found = $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::CONVERSATION_SCHEMA)
				->findAll(
					config: [
						'filters' => [$field => $userId],
						'sort' => ['_updated' => 'DESC'],
						'limit' => self::MAX_CONVERSATION_SCAN,
					]
				);
			foreach ($found as $session) {
				if (($session instanceof ObjectEntity) === true
					&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true
				) {
					$sessions[(string)$session->getUuid()] = $session;
				}
			}
		}

		$sessions = array_values($sessions);
		usort(
			$sessions,
			static fn (ObjectEntity $a, ObjectEntity $b): int => ($b->getUpdated()?->getTimestamp() ?? 0) <=> ($a->getUpdated()?->getTimestamp() ?? 0)
		);

		return $sessions;
	}//end listReadableSessions()

	/**
	 * How the caller reads the session through a share. `owner` covers the
	 * owner and a participant, who read through the normal path below;
	 * `recipient` is a user the session is shared with, directly or through a
	 * group, who reads and does nothing else; `refused` is anyone else, who
	 * gets the same 404 as a session that does not exist. A session that
	 * cannot be read at all is left to the normal path too.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return array{0: string, 1: ObjectEntity|null} The way in and, for a recipient, the session.
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	private function readThroughShare(string $uuid, string $userId): array {
		if ($this->shares === null) {
			return ['owner', null];
		}

		// An unreadable session is left to the owner path, which answers it as before.
		$session = $this->archive->findUnchecked(uuid: $uuid);
		if ($session === null || $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === true) {
			return ['owner', null];
		}

		if ($this->shares->shareFor(sessionData: $session->getObject(), uid: $userId) !== null) {
			return ['recipient', $session];
		}

		return ['refused', null];
	}//end readThroughShare()

	/**
	 * The answer of `show` for a caller who is not the owner: not found when
	 * refused, the shared read-only view for a share recipient, else null so
	 * the owner path runs.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return JSONResponse|null
	 */
	private function sharedShow(string $uuid, string $userId): ?JSONResponse {
		[$readAs, $shared] = $this->readThroughShare(uuid: $uuid, userId: $userId);
		if ($readAs === 'refused') {
			return $this->responses->notFoundResponse();
		}

		if ($readAs !== 'recipient' || $shared === null) {
			return null;
		}

		$response = $this->serializer->serializeSharedConversation(conversation: $shared, userId: $userId);
		$response['messageCount'] = $this->archive->countMessages(conversationId: $uuid);

		return new JSONResponse(data: $response, statusCode: 200);
	}//end sharedShow()

	/**
	 * The answer of `messages` for a caller who is not the owner: not found
	 * when refused, the turns without pending approvals for a share
	 * recipient, else null so the owner path runs.
	 *
	 * @param string $uuid   The session uuid.
	 * @param string $userId The caller.
	 *
	 * @return JSONResponse|null
	 */
	private function sharedMessages(string $uuid, string $userId): ?JSONResponse {
		[$readAs] = $this->readThroughShare(uuid: $uuid, userId: $userId);
		if ($readAs === 'refused') {
			return $this->responses->notFoundResponse();
		}

		if ($readAs === 'recipient') {
			// A recipient reads the turns and acts on nothing: no pending approvals.
			return $this->messagePage(uuid: $uuid, pendingApprovals: []);
		}

		return null;
	}//end sharedMessages()

	/**
	 * The sessions shared with the caller, for the "Shared with you" group on /chat.
	 *
	 * @param string $userId The caller.
	 * @param int    $limit  The page size.
	 * @param int    $offset The page start.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/2026-11-24-chat-fork-and-share-link/specs/session-sharing/spec.md#requirement-a-share-recipient-can-read-and-do-nothing-else-req-sshare-002
	 */
	private function sharedIndex(string $userId, int $limit, int $offset): JSONResponse {
		$shared = [];
		foreach (($this->shares?->sharedWith(uid: $userId) ?? []) as $session) {
			if ($this->archive->isArchived(conversation: $session) === false
				&& $this->participation->mayTakeTurn(conversationData: $session->getObject(), userId: $userId) === false
			) {
				$shared[] = $session;
			}
		}

		return new JSONResponse(
			data: [
				'results' => array_map(
					fn (ObjectEntity $conv): array => $this->serializer->serializeSharedConversation(conversation: $conv, userId: $userId),
					array_slice($shared, $offset, $limit)
				),
				'total' => count($shared),
				'limit' => $limit,
				'offset' => $offset,
			],
			statusCode: 200
		);
	}//end sharedIndex()

	/**
	 * Resolve the current user id or throw a 401-coded exception.
	 *
	 * @return string The current user id.
	 *
	 * @throws Exception If no user is authenticated (code 401).
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-4-1
	 */
	private function requireUserId(): string {
		$this->noteDeprecatedAlias();

		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new Exception('Authentication required', 401);
		}

		return $user->getUID();
	}//end requireUserId()

	/**
	 * Record that a caller reached this controller through a deprecated path.
	 *
	 * 🔑 HERE, IN `requireUserId()`, RATHER THAN IN EACH ENDPOINT. Every endpoint on this
	 * controller calls it, so the alias cannot be forgotten when an endpoint is added, and
	 * there is exactly one line to delete when the old family is finally retired.
	 *
	 * Retirement should be decided on this signal rather than on optimism: `/api/sessions`
	 * being available says nothing about whether anything still calls
	 * `/api/conversations`, and removing it while an integration depends on it 404s that
	 * integration with no warning.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-session-api-rename/tasks.md#3-add-the-new-routes-and-keep-the-old-ones-as-aliases
	 */
	private function noteDeprecatedAlias(): void {
		$path = (string) $this->request->getPathInfo();
		if (str_contains($path, '/api/conversations') === false) {
			return;
		}

		$this->logger->info(
			message: '[SessionController] deprecated /api/conversations path used',
			context: [
				'file' => __FILE__,
				'line' => __LINE__,
				'path' => $path,
				'replacement' => str_replace('/api/conversations', '/api/sessions', $path),
			]
		);
	}//end noteDeprecatedAlias()
}//end class
