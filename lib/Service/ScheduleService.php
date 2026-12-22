<?php

/**
 * Hermiq ScheduleService.
 *
 * The dispatch engine behind ScheduleTask. On each tick it selects due, enabled
 * Schedule objects from OpenRegister (register `hermiq`, schema `schedule`),
 * advances their run-state BEFORE firing (at-most-once crash safety), impersonates
 * the schedule owner, invokes OpenRegister's agent runtime (ChatService) with the
 * bound agent and prompt, calls a delivery hook, and manages repeat accounting and
 * lifecycle. Hermiq owns no LLM/tool engine — all execution and persistence go
 * through OpenRegister's single write-path (ADR-001, ADR-002, ADR-004).
 *
 * This is the recognised ADR-031 imperative exception: scheduled bulk work that
 * fires agents, not a derived value or declarative lifecycle transition.
 *
 * @category Service
 * @package  OCA\Hermiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
 */

declare(strict_types=1);

namespace OCA\Hermiq\Service;

use Cron\CronExpression;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Hermiq\BackgroundJob\ScheduleRunJob;
use OCA\Hermiq\BackgroundJob\SkillLearningsCaptureJob;
use OCA\Hermiq\Kernel\AppIdentity;
use OCA\Hermiq\Kernel\Contracts\ScheduleServiceInterface;
use OCA\Hermiq\Service\Agent\AgentAvailability;
use OCA\Hermiq\Service\Agent\AgentSwitchedOffException;
use OCA\Hermiq\Service\Agent\StartFields;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Run\OccurrenceClaim;
use OCA\Hermiq\Service\Run\RunConcurrencySettings;
use OCA\Hermiq\Service\Schedule\CoarseStepTimeline;
use OCA\Hermiq\Service\Schedule\DispatchOptions;
use OCA\Hermiq\Service\Schedule\EngineRunRequest;
use OCA\Hermiq\Service\Schedule\FailedAttempt;
use OCA\Hermiq\Service\Schedule\GateSkip;
use OCA\Hermiq\Service\Schedule\OutputHold;
use OCA\Hermiq\Service\Schedule\RunAuditRecord;
use OCA\Hermiq\Service\Schedule\RunAuditWriter;
use OCA\Hermiq\Service\Schedule\ScheduleRecordNormaliser;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ChatMessageRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Mcp\Db\Conversation;
use OCA\OpenRegister\Mcp\Db\ConversationMapper;
use OCA\OpenRegister\Mcp\Service\ChatService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Selects and dispatches due Hermiq schedules against OpenRegister agents.
 *
 * The register slug is `hermiq` and the schema slug is `schedule` (owned upstream
 * by the agent-schedule-schema change). Every state mutation flows through
 * OpenRegister's ObjectService so tenancy and the ADR-004 audit-trail are inherited.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   Dispatcher coordinates OR services.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Sum of many small single-purpose
 *   defensive helpers (date/repeat sanitisers, per-kind next-run, impersonation);
 *   each method stays simple, but a poll-dispatch job legitimately has many of them.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)     The agent-engine-port feature-flag
 *   pivot (runAgentAsOwner dual path) pushed the dispatcher just over the 1000-line
 *   threshold; the flag-off branch is removed wholesale by or-chat-proxy-deprecation,
 *   which brings the class back under it — splitting now would be churn.
 * @SuppressWarnings(PHPMD.TooManyMethods)           run-reliability's retry/dead-letter/
 *   circuit-breaker logic is a set of small, single-purpose private helpers
 *   (beginOccurrence/beginRetryAttempt/beginFreshOccurrence/applySuccessOutcome/
 *   applyFailureOutcome/scheduleRetry/markDeadLetter/…) kept deliberately tiny to stay
 *   under the per-method complexity threshold; design.md's Trade-offs rejected a
 *   separate RetryPolicyService because it would duplicate the kill-switch/approval
 *   gate call site instead of inheriting it for free from dispatch().
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)     gateFor() is public so a standing
 *   goal's turn passes the very same gates as a scheduled run (agents-standing-goal)
 *   instead of copying them.
 * @SuppressWarnings(PHPMD.LongVariable)             $guardrailPolicyService is a promoted
 *   constructor collaborator named after its class (GuardrailPolicyService) — the
 *   length IS the clarity.
 *
 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
 * @spec openspec/changes/archive/2026-07-12-run-reliability/design.md
 */
class ScheduleService implements ScheduleServiceInterface {

	/**
	 * OpenRegister register slug that holds Hermiq schedule objects.
	 *
	 * @var string
	 */
	private const REGISTER_SLUG = 'hermiq';

	/**
	 * OpenRegister schema slug for schedule objects.
	 *
	 * @var string
	 */
	private const SCHEMA_SLUG = 'schedule';

	/**
	 * The error a lost worker's occurrence is recorded with (operations-parallel-run-workers).
	 *
	 * @var string
	 */
	public const LOST_WORKER_MESSAGE = 'The worker stopped before the run finished.';

	/**
	 * OpenRegister schema slug for agent objects (agent-engine-port; only read
	 * when the in-app engine feature flag is on).
	 *
	 * @var string
	 */
	private const AGENT_SCHEMA = 'agent';

	/**
	 * OpenRegister schema slug for conversation objects (agent-engine-port;
	 * only written when the in-app engine feature flag is on).
	 *
	 * @var string
	 */
	private const CONVERSATION_SCHEMA = 'agentsession';

	/**
	 * OpenRegister schema slug for message objects (run-replay-and-dry-run:
	 * deleted, along with their scratch conversation, once a dry-run turn
	 * completes).
	 *
	 * @var string
	 */
	private const MESSAGE_SCHEMA = 'agentsessionturn';

	/**
	 * IAppConfig key (app `hermiq`) gating which engine runAgentAsOwner()
	 * calls: 'true' routes through the in-app Engine facade against
	 * hermiq-register objects; anything else (default 'false') keeps the
	 * OpenRegister ChatService path byte-for-byte unchanged.
	 *
	 * @var string
	 */
	private const ENGINE_FLAG_KEY = 'engine.enabled';

	/**
	 * Per-run LLM token/latency usage captured from OpenRegister's ChatService result, so
	 * writeRunAudit can record it for run-analytics (run-cost recording). Reset per run.
	 *
	 * @var array<string, int|float>
	 */
	private array $lastRunUsage = [];

	/**
	 * The identity that actually ran the last agent turn (schedule owner, unless
	 * `Agent.actingUser` was set and resolved to a valid, active user), so
	 * writeRunAudit can record it (agent-capability-profile). Reset per run.
	 *
	 * @var string
	 */
	private string $lastRunAsUser = '';

	/**
	 * The last run's ordered step timeline (run-trace-observability), captured
	 * from either the in-app Engine's `RunTraceCollector` (context/history/tool/
	 * llm — fine-grained tool steps included) or, on the default OpenRegister
	 * `ChatService` path, coarse context/history/llm steps derived from its
	 * `timings` return value (no tool-type step is ever fabricated for that
	 * path). `runDue()` appends a final `delivery` step once `deliver()`
	 * resolves. Reset per run, read by `writeRunAudit`.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $lastRunSteps = [];

	/**
	 * The provider disclosure the last run's collector recorded: provider, model,
	 * residency and the data-use term in force (models-no-training-guarantee).
	 * Copied onto the run record so a later declaration cannot rewrite it. Null
	 * when the run never reached a provider. Reset per run, read by writeRunAudit.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $lastRunDisclosure = null;

	/**
	 * The question the last engine-path run asked a person with
	 * hermiq.askPerson (oversight-ask-and-hold), or null. Reset per run.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $lastRunQuestion = null;

	/**
	 * The last run's attempts at a provider: provider, model, outcome, reason and
	 * duration, in order (models-several-models-per-turn). Reset per run, read by writeRunAudit.
	 *
	 * @var array<int, array<string, mixed>>
	 *
	 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
	 */
	private array $lastRunProviderAttempts = [];

	/**
	 * The answers of the last run's reference models, in an ensemble turn
	 * (models-several-models-per-turn); empty otherwise.
	 *
	 * @var array<int, array{provider: string, model: string, text: string}>
	 */
	private array $lastRunReferenceAnswers = [];

	/**
	 * The last (top-level or delegated) run's own fresh run identifier
	 * (sub-agent-delegation), generated in `runAgentViaEngine()` and pushed
	 * onto `DelegationContext` — empty on the legacy (flag-off) ChatService
	 * path, which never pushes a frame. Reset per run, read by
	 * `writeRunAudit()` and `DelegationService` (via `getLastRunId()`).
	 *
	 * @var string
	 */
	private string $lastRunId = '';

	/**
	 * The conversation UUID the last engine-path run produced.
	 *
	 * Handed to `DeliveryService::deliver()` so that a run whose output lands
	 * in a Talk room gets that room bound to THIS conversation — which is what
	 * makes a delivered report repliable instead of a dead end
	 * (talk-chat-bridge). Empty for the flag-off path and for dry runs.
	 *
	 * @var string
	 */
	private string $lastRunConversationUuid = '';

	/**
	 * The conversation the LAST `runAgentAsOwner()` produced, if any.
	 *
	 * Read straight after a turn by callers that need to point AT the session
	 * rather than copy it — the flow run log links a step to the conversation
	 * its agent created, so an operator can read the reasoning instead of
	 * having it duplicated into the log.
	 *
	 * Exposed as a getter rather than by widening `runAgentAsOwner()`'s return
	 * or adding an out-parameter: that method has 43 call sites across nine
	 * files and runs inside user impersonation, and none of the other 42 want
	 * this. The field already existed for Talk-room binding; this only reads it.
	 *
	 * Empty for a dry run and for the flag-off legacy path, both of which
	 * deliberately produce no bindable conversation. Empty means "no session to
	 * link", never "the link is missing" — a caller must treat it as absence,
	 * not as an error.
	 *
	 * @return string The conversation uuid, or '' when there is none.
	 *
	 * @spec openspec/changes/archive/2026-09-02-consume-or-flow-engine/specs/or-flow-consumer/spec.md
	 */
	public function lastRunConversationUuid(): string {
		return $this->lastRunConversationUuid;
	}//end lastRunConversationUuid()

	/**
	 * The skill uuids actually exposed to the last run's context by the
	 * run-loop skill-exposure seam (skill-evals: `ContextAssembler::
	 * assembleSkillsForRun()` — active skills of the effective set, override
	 * else stored installs). Recorded on EVERY run's audit entry as
	 * `skillsUsed` (skill-learnings consumes it later); empty on the legacy
	 * (flag-off) ChatService path, which exposes no skills. Reset per run.
	 *
	 * @var array<int, string>
	 */
	private array $lastRunSkillsUsed = [];

	/**
	 * The organisation kill-switch reader, built from this service's own
	 * ObjectService and logger.
	 *
	 * @var TenantKillSwitch
	 */
	private readonly TenantKillSwitch $tenantKillSwitch;

	/**
	 * The per-department AI switch (oversight-switch-ai-off-per-department).
	 *
	 * @var DepartmentSwitch
	 */
	private readonly DepartmentSwitch $departmentSwitch;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister object read/write (single write-path).
	 * @param AgentMapper $agentMapper Resolves an agent UUID to an Agent entity.
	 * @param ConversationMapper $conversationMapper Creates the conversation row the agent runs against.
	 * @param ChatService $chatService OpenRegister agent runtime (processMessage).
	 * @param IUserSession $userSession Session used to impersonate the schedule owner.
	 * @param IUserManager $userManager Resolves the owner UID to an IUser.
	 * @param IConfig $config Reads owner/instance timezone.
	 * @param LoggerInterface $logger PSR-3 logger (delivery seam + diagnostics).
	 * @param DeliveryService $deliveryService Real Talk/notification delivery (talk-delivery).
	 * @param RunAuditWriter $runAuditWriter Writes the explicit per-run AuditTrail entry, with its
	 *                                       version pins, retention stamp and trace export (run-audit-log).
	 * @param RedactionService $redactionService Masks secrets/PII BEFORE the audit write (run-audit-log).
	 * @param ApprovalService $approvalService Human-approval gate: ensures a pending Approval
	 *                                         for gated runs (human-approval-gate-enforcement).
	 * @param IAppConfig $appConfig Reads the `hermiq`.`engine.enabled` feature flag (agent-engine-port).
	 * @param Engine $engine In-app agent engine facade, used only when the flag is on (agent-engine-port).
	 * @param BudgetService $budgetService Budget hard-cap gate + soft-threshold warning (cost-guardrails).
	 * @param GuardrailPolicyService $guardrailPolicyService Resolves + applies the effective GuardrailPolicy's
	 *                                                       input filter (legacy ChatService branch only —
	 *                                                       the Engine branch already applies it internally)
	 *                                                       and the defense-in-depth output filter at
	 *                                                       runAgentAsOwner()'s single return point
	 *                                                       (agent-guardrails).
	 * @param DelegationContext $delegationContext Request-scoped delegation call-stack
	 *                                             (sub-agent-delegation): pushed/popped around
	 *                                             every Engine-path turn so a mid-turn
	 *                                             `hermiq.delegateAgent` call sees this run's
	 *                                             true depth/ancestry/fan-out/anchor.
	 * @param IJobList $jobList Enqueues the post-run learnings capture
	 *                          QueuedJob AFTER the run's audit entry is
	 *                          written (skill-learnings) — try/catch
	 *                          wrapped; capture never sits on the run's
	 *                          critical path.
	 * @param RunDoneNotifier|null $runDoneNotifier Tells the schedule owner a run is
	 *                          done when they asked for it (personal-preferences).
	 *                          Nullable, after the required ones: a service built by
	 *                          hand in a test sends no such notification.
	 * @param OccurrenceClaim|null $occurrenceClaim Claims a queued occurrence for one worker
	 *                          (operations-parallel-run-workers). Nullable and trailing: a
	 *                          service built by hand without it runs every due schedule in
	 *                          the tick's own process, as before.
	 * @param RunConcurrencySettings|null $runConcurrency The administrator's limits on parallel
	 *                          scheduled runs; without it a worker applies none.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI: each parameter is
	 *   a distinct injected collaborator, not a logic-bearing argument list.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly AgentMapper $agentMapper,
		private readonly ConversationMapper $conversationMapper,
		private readonly ChatService $chatService,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
		private readonly DeliveryService $deliveryService,
		private readonly RunAuditWriter $runAuditWriter,
		private readonly RedactionService $redactionService,
		private readonly ApprovalService $approvalService,
		private readonly IAppConfig $appConfig,
		private readonly Engine $engine,
		private readonly BudgetService $budgetService,
		private readonly GuardrailPolicyService $guardrailPolicyService,
		private readonly DelegationContext $delegationContext,
		private readonly IJobList $jobList,
		private readonly ?RunDoneNotifier $runDoneNotifier = null,
		private readonly ?OccurrenceClaim $occurrenceClaim = null,
		private readonly ?RunConcurrencySettings $runConcurrency = null,
	) {
		$this->tenantKillSwitch = new TenantKillSwitch(objectService: $objectService, logger: $logger);
		$this->departmentSwitch = new DepartmentSwitch(objectService: $objectService, logger: $logger);
	}//end __construct()

	/**
	 * Dispatch every due schedule for this tick.
	 *
	 * Selects enabled Schedule objects whose `nextRun` is at or before now, then
	 * processes each in isolation: a failure on one schedule is recorded and does
	 * not abort the rest of the tick.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 */
	public function run(): void {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		try {
			$due = $this->findDueSchedules(now: $now);
		} catch (Throwable $e) {
			$this->logger->error(
				'Hermiq dispatcher could not load due schedules: ' . $e->getMessage(),
				['exception' => $e]
			);
			return;
		}

		// Load engaged kill-switches ONCE per tick: any schedule whose organisation is
		// in this set is halted synchronously before its agent runs (ADR-004 Art. 14).
		$engagedOrganisations = $this->tenantKillSwitch->engagedOrganisations();

		// Operations-parallel-run-workers: with a claim wired the tick only decides
		// and commits; a background worker runs each occurrence. Without one the
		// tick runs them itself, one after the other, as it always did.
		$mode = DispatchOptions::MODE_INLINE;
		$queues = $this->claimsOccurrences();
		if ($queues === true) {
			$mode = DispatchOptions::MODE_QUEUE;
			$this->sweepLostOccurrences(now: $now);
		}

		foreach ($due as $schedule) {
			// An occurrence already in flight is a worker's; the tick does not queue a second one.
			if ($queues === true && OccurrenceClaim::pendingOf(data: $schedule->getObject()) !== '') {
				continue;
			}

			// Per-schedule isolation: one bad schedule must not block the tick.
			try {
				$this->dispatch(schedule: $schedule, options: new DispatchOptions(now: $now, engagedOrganisations: $engagedOrganisations, mode: $mode));
			} catch (Throwable $e) {
				$this->recordFailure(schedule: $schedule, error: $e);
			}
		}

		// Oversight-ask-and-hold: a question nobody answered within 7 days
		// expires as denied. Never fatal to the tick.
		try {
			$this->approvalService->expireUnansweredQuestions(now: $now);
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq could not expire unanswered questions: ' . $e->getMessage(), ['exception' => $e]);
		}

	}//end run()

	/**
	 * Whether the given organisation's kill-switch (TenantControl) is currently
	 * engaged — GATE 1 for any governed run, not just a Schedule tick.
	 *
	 * Kept for the callers that still reach the kill-switch through the
	 * dispatcher (`FlowAgentRunService`, `WebhookAgentRunService`,
	 * `EvalRunService`, `DelegationService`, `CourseRecommendationEngine`);
	 * the check itself lives in `TenantKillSwitch`, the one source of truth.
	 *
	 * @param string $organisation The organisation identifier to check.
	 *
	 * @return bool True when the organisation's kill-switch is engaged.
	 *
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 */
	public function isOrganisationEngaged(string $organisation): bool {
		return $this->tenantKillSwitch->isOrganisationEngaged(organisation: $organisation);
	}//end isOrganisationEngaged()

	/**
	 * Whether the department an agent runs for has AI switched off.
	 *
	 * The per-department switch every governed run asks after the organisation
	 * kill-switch (oversight-switch-ai-off-per-department).
	 *
	 * @param string $agentId The agent's uuid.
	 *
	 * @return bool True when the agent's runs are refused.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-an-admin-shall-be-able-to-switch-ai-off-for-one-department
	 */
	public function isAgentDepartmentOff(string $agentId): bool {
		return $this->departmentSwitch->offDepartmentOf(agentId: $agentId) !== null;
	}//end isAgentDepartmentOff()

	/**
	 * Offboarding: pause every Schedule owned by, or whose Agent's `actingUser`
	 * resolves to, the given (deleted/disabled) Nextcloud user, and flag each
	 * affected Agent for reassignment (agent-lifecycle-governance).
	 *
	 * Runs system-wide (`_rbac:false`, `_multitenancy:false`) — mirrors
	 * findDueSchedules()/TenantKillSwitch::engagedOrganisations() — because the caller
	 * (UserLifecycleListener) fires outside any user session and must see every
	 * tenant's schedules to find the ones owned by the affected user. Reuses the
	 * SAME `enabled=false` + persist() mechanic recordGateSkip() already uses, but
	 * writes its own minimal audit entry rather than calling the private
	 * writeRunAudit() helper: that helper reads $this->lastRunUsage/lastRunSteps/
	 * lastRunAsUser, which are per-dispatch instance state that would otherwise
	 * leak a stale, unrelated schedule's last-run data into this pause's audit
	 * entry (this method never goes through dispatch(), so those fields are not
	 * reset here).
	 *
	 * A schedule already disabled is left untouched (no redundant persist/audit)
	 * but its Agent is still flagged when it matches — an already-paused schedule
	 * still means its owning human is gone. A currently in-progress run is
	 * unaffected: only `enabled`/`lastStatus` change here, exactly like every
	 * other gate skip — the running turn already in flight completes normally.
	 *
	 * @param string $uid The Nextcloud user id that was deleted or disabled.
	 *
	 * @return int The number of schedules actually paused (flipped from enabled to disabled).
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 *
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) One linear sweep whose per-schedule
	 *   guards (entity check, owner/actingUser match, already-disabled skip) each add
	 *   a branch; no nested decision logic.
	 * @SuppressWarnings(PHPMD.NPathComplexity)      Same reasoning: independent
	 *   early-continue guards multiply paths without nesting.
	 */
	public function pauseForUser(string $uid): int {
		$uid = trim($uid);
		if ($uid === '') {
			return 0;
		}

		try {
			$schedules = $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::SCHEMA_SLUG)
				->findAll(config: ['limit' => 1000], _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->error(
				sprintf('Hermiq offboarding pause could not load schedules for user %s: %s', $uid, $e->getMessage()),
				['exception' => $e]
			);
			return 0;
		}

		$flaggedAgentIds = [];
		$pausedCount     = $this->pauseOwnedSchedules(schedules: $schedules, uid: $uid, flaggedAgentIds: $flaggedAgentIds);

		foreach (array_keys($flaggedAgentIds) as $agentId) {
			$this->flagAgentForReassignment(agentId: $agentId);
		}

		return $pausedCount;
	}//end pauseForUser()

	/**
	 * Pause every enabled schedule that belongs to a user and collect their agents.
	 *
	 * A schedule belongs to a user when the user owns it or acts for its agent. The
	 * agent of every such schedule is flagged for reassignment, also when the
	 * schedule was already disabled.
	 *
	 * @param iterable<mixed> $schedules The loaded schedules.
	 * @param string $uid The offboarded user.
	 * @param array<string,bool> $flaggedAgentIds The agents to flag (by reference, keyed by agentId).
	 *
	 * @return int How many schedules were paused.
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 */
	private function pauseOwnedSchedules(iterable $schedules, string $uid, array &$flaggedAgentIds): int {
		$actingUserCache = [];
		$pausedCount     = 0;

		foreach ($schedules as $schedule) {
			if (($schedule instanceof ObjectEntity) === false) {
				continue;
			}

			$data    = $schedule->getObject();
			$agentId = (string)($data['agentId'] ?? '');
			if ($this->belongsToUser(schedule: $schedule, agentId: $agentId, uid: $uid, actingUserCache: $actingUserCache) === false) {
				continue;
			}

			if ($agentId !== '') {
				$flaggedAgentIds[$agentId] = true;
			}

			if (($data['enabled'] ?? false) !== true) {
				// Already disabled — the Agent above is still flagged, but there is
				// nothing further to pause/persist/audit for this schedule.
				continue;
			}

			$data['enabled']    = false;
			$data['lastStatus'] = 'paused_offboarding';

			$this->persist(schedule: $schedule, data: $data);
			$this->writeOffboardingAudit(schedule: $schedule, uid: $uid);
			$pausedCount++;
		}//end foreach

		return $pausedCount;
	}//end pauseOwnedSchedules()

	/**
	 * Whether a schedule belongs to a user: they own it, or they act for its agent.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param string $agentId The schedule's agent, or an empty string.
	 * @param string $uid The user.
	 * @param array<string,string|null> $actingUserCache Per-call acting-user cache (by reference).
	 *
	 * @return bool Whether it belongs to the user.
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 */
	private function belongsToUser(ObjectEntity $schedule, string $agentId, string $uid, array &$actingUserCache): bool {
		if ((string)($schedule->getOwner() ?? '') === $uid) {
			return true;
		}

		return ($agentId !== '' && $this->rawAgentActingUser(agentId: $agentId, cache: $actingUserCache) === $uid);
	}//end belongsToUser()

	/**
	 * Read an Agent's raw, unresolved `actingUser` field (no fallback, no
	 * live-user validity check) — deliberately distinct from resolveActingUser(),
	 * which falls back to the schedule owner for an invalid/disabled actingUser
	 * and would therefore never match a JUST-disabled/deleted user (the exact
	 * case pauseForUser() needs to detect). Cached per agentId within one
	 * pauseForUser() call so a fleet of schedules sharing one agent reads it once.
	 *
	 * @param string $agentId The bound agent UUID.
	 * @param array<string,string|null> $cache Per-call cache (by reference), keyed by agentId.
	 *
	 * @return string|null The raw actingUser value, or null when unset/unresolvable.
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 */
	private function rawAgentActingUser(string $agentId, array &$cache): ?string {
		if ($agentId === '') {
			return null;
		}

		if (array_key_exists($agentId, $cache) === true) {
			return $cache[$agentId];
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$cache[$agentId] = null;
			return null;
		}

		if ($agent === null) {
			$cache[$agentId] = null;
			return null;
		}

		$actingUser = trim((string)($agent->getObject()['actingUser'] ?? ''));

		$resolved = $actingUser;
		if ($actingUser === '') {
			$resolved = null;
		}

		$cache[$agentId] = $resolved;
		return $resolved;
	}//end rawAgentActingUser()

	/**
	 * Whether the agent is switched off (agents-switch-off-and-stop). An agent
	 * that cannot be read is not called switched off: the run path that loads it
	 * reports that failure itself.
	 *
	 * @param string $agentId The bound agent UUID.
	 *
	 * @return bool True when the stored agent's `active` is false.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-a-switched-off-agent-does-not-run-on-any-path-req-agoff-002
	 */
	private function agentIsSwitchedOff(string $agentId): bool {
		if ($agentId === '') {
			return false;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return false;
		}

		return (new AgentAvailability())->isOn(agent: $agent) === false;
	}//end agentIsSwitchedOff()

	/**
	 * The AI feature an agent's runs belong to, when it declares one.
	 *
	 * Read here rather than threaded through the run, because the retention stamp
	 * is the only thing that needs it and a run that cannot resolve its agent still
	 * has to be recorded with the instance default rather than with nothing.
	 *
	 * @param string $agentId The bound agent UUID.
	 *
	 * @return string|null The feature slug, or null when the agent names none.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#scenario-a-feature-may-keep-less
	 */
	private function aiFeatureForAgent(string $agentId): ?string {
		if ($agentId === '') {
			return null;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		if ($agent === null) {
			return null;
		}

		$slug = trim((string)($agent->getObject()['aiFeature'] ?? ''));
		if ($slug === '') {
			return null;
		}

		return $slug;
	}//end aiFeatureForAgent()

	/**
	 * Flag an Agent for reassignment (agent-lifecycle-governance offboarding).
	 *
	 * Non-fatal by contract: a flag-write failure is logged, never thrown — the
	 * schedules for this user are still paused even if the Agent flag write fails.
	 *
	 * @param string $agentId The Agent UUID to flag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 */
	private function flagAgentForReassignment(string $agentId): void {
		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
			if ($agent === null) {
				return;
			}

			$data = $agent->getObject();
			$data['reassignmentFlag'] = true;

			$this->objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
					uuid: (string)$agent->getUuid()
				),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq could not flag agent %s for reassignment: %s', $agentId, $e->getMessage()),
				['exception' => $e]
			);
		}//end try

	}//end flagAgentForReassignment()

	/**
	 * Write a minimal, explicit AuditTrail entry for an offboarding pause.
	 *
	 * Deliberately does NOT call the private writeRunAudit() helper — see
	 * pauseForUser()'s docblock for why reusing it here would risk leaking stale
	 * per-dispatch instance state into this entry. Non-fatal by contract.
	 *
	 * @param ObjectEntity $schedule The schedule that was paused.
	 * @param string $uid The offboarded user id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#requirement-automatic-offboarding-pause-on-nextcloud-user-deletion-or-disable
	 */
	private function writeOffboardingAudit(ObjectEntity $schedule, string $uid): void {
		try {
			$this->runAuditWriter->record(
				schedule: $schedule,
				context: [
					'status' => 'paused_offboarding',
					'offboardedUser' => $uid,
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not write offboarding-pause audit for schedule %s: %s',
					(string)$schedule->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
		}

	}//end writeOffboardingAudit()

	/**
	 * Run one schedule immediately, on demand (the "Run now" action).
	 *
	 * Reuses the SAME run-one path as a scheduler tick: it delegates to the private
	 * dispatch() — compute + commit run-state (at-most-once), impersonate the owner,
	 * invoke the OpenRegister agent, deliver, and write the explicit `action='run'`
	 * AuditTrail entry — so a manual run is indistinguishable from a scheduled one and
	 * there is zero duplicated dispatch logic. Because dispatch() shares the tick's
	 * commit-before-run semantics, running a `once` schedule consumes it (disables it)
	 * and a finite `repeat` bumps `completed`, exactly as a tick would.
	 *
	 * An OpenRegister agent-turn error is caught INSIDE dispatch(), recorded on the
	 * schedule as `lastStatus='error'` and audited, so this method returns normally for
	 * that (expected, given the OR agent-execution WIP) case; the caller reads the
	 * refreshed schedule status to surface the error in the UI. Only a catastrophic
	 * failure (e.g. the commit write itself) escapes dispatch(): it is recorded via the
	 * same recordFailure() isolation as the tick and re-thrown so the controller can
	 * return a graceful error response.
	 *
	 * The kill-switch and the human-approval gate apply here exactly as on a tick: a
	 * "Run now" on a gated schedule creates a pending Approval instead of running, and
	 * a run for a halted organisation is skipped. The one exception is the authorised
	 * approval-run: ApprovalService approves the Approval and calls this method with
	 * `bypassApprovalGate=true`, which runs THIS occurrence without re-gating (the
	 * kill-switch still applies).
	 *
	 * @param ObjectEntity $schedule The schedule to run right now.
	 * @param bool $bypassApprovalGate When true, skip the requiresApproval gate
	 *                                 for this authorised occurrence (approval-run).
	 * @param string|null $prompt The prompt for this occurrence instead of the schedule's own
	 *                            (oversight-ask-and-hold: the run continues with the person's answer).
	 *
	 * @return void
	 *
	 * @throws Throwable When the run fails catastrophically (re-thrown after recording).
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The bypass is a genuine two-mode
	 *   authorisation input (normal run vs. an already-approved occurrence), not a
	 *   responsibility split — both modes share the identical dispatch path.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#1-backend-thin-run-now-endpoint
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#4-approve-deny-endpoints-reviewer-admin-guarded
	 */
	public function runNow(ObjectEntity $schedule, bool $bypassApprovalGate = false, ?string $prompt = null): void {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		try {
			$this->dispatch(
				schedule: $schedule,
				options: new DispatchOptions(
					now: $now,
					engagedOrganisations: $this->tenantKillSwitch->engagedOrganisations(),
					bypassApprovalGate: $bypassApprovalGate,
					prompt: $prompt
				)
			);
		} catch (Throwable $e) {
			// Same isolation as the tick loop, then re-throw so the caller can surface it.
			$this->recordFailure(schedule: $schedule, error: $e);
			throw $e;
		}

	}//end runNow()

	/**
	 * Record that an OpenRegister flow now owns this schedule's clock.
	 *
	 * Writes the mirror flow's uuid into `engineFlowId` through the SAME
	 * sanitised persist every dispatcher write uses, so the full-object save
	 * survives OpenRegister's own read-side artifacts (date format, nullable
	 * repeat). While the marker is set, findDueSchedules() no longer selects
	 * the schedule as due by nextRun; only the engine fires its occurrences.
	 *
	 * @param ObjectEntity $schedule The schedule being delegated.
	 * @param string $flowId The mirror flow's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	public function markEngineDelegation(ObjectEntity $schedule, string $flowId): void {
		$data = $schedule->getObject();
		$data['engineFlowId'] = trim($flowId);
		$this->persist(schedule: $schedule, data: $data);

	}//end markEngineDelegation()

	/**
	 * Return this schedule's clock to the app-local dispatcher.
	 *
	 * Clears `engineFlowId` through the sanitised persist, after which
	 * findDueSchedules() selects the schedule as due by nextRun again. The
	 * caller (bridge retire, rollback command) deletes the mirror flow AFTER
	 * this write: a crash between the two leaves a mirror whose delegation
	 * check refuses to fire, never a double clock.
	 *
	 * @param ObjectEntity $schedule The schedule being taken back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-in-flight-schedules-migrate-and-roll-back
	 */
	public function clearEngineDelegation(ObjectEntity $schedule): void {
		$data = $schedule->getObject();
		$data['engineFlowId'] = '';
		$this->persist(schedule: $schedule, data: $data);

	}//end clearEngineDelegation()

	/**
	 * Record that an OpenRegister one-shot timer now owns a once schedule's clock.
	 *
	 * Writes the timer's uuid into `engineTimerId` through the same sanitised
	 * persist as `markEngineDelegation()`. While the marker is set,
	 * findDueSchedules() no longer selects the schedule as due by nextRun; the
	 * timer's firing runs it through `runNow()`.
	 *
	 * @param ObjectEntity $schedule The once schedule being delegated.
	 * @param string $timerId The armed timer's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function markEngineTimer(ObjectEntity $schedule, string $timerId): void {
		$data = $schedule->getObject();
		$data['engineTimerId'] = trim($timerId);
		$this->persist(schedule: $schedule, data: $data);

	}//end markEngineTimer()

	/**
	 * Return a once schedule's clock to the app-local dispatcher.
	 *
	 * Clears `engineTimerId` BEFORE the caller cancels the timer, so a crash
	 * between the two leaves a timer whose firing the listener refuses (the
	 * schedule no longer names it), never a double clock.
	 *
	 * @param ObjectEntity $schedule The schedule being taken back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 */
	public function clearEngineTimer(ObjectEntity $schedule): void {
		$data = $schedule->getObject();
		$data['engineTimerId'] = '';
		$this->persist(schedule: $schedule, data: $data);

	}//end clearEngineTimer()

	/**
	 * Record that an OpenRegister one-shot timer now owns a flow-delegated
	 * schedule's next retry attempt.
	 *
	 * Writes the timer's uuid into `engineRetryTimerId` through the same
	 * sanitised persist as `markEngineTimer()`. While the marker is set,
	 * findDueSchedules() no longer selects the schedule as due by
	 * `retryState.nextAttemptAt`; the timer's firing runs the attempt through
	 * `runNow()`.
	 *
	 * @param ObjectEntity $schedule The schedule with an open retry sequence.
	 * @param string $timerId The armed timer's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function markEngineRetryTimer(ObjectEntity $schedule, string $timerId): void {
		$data = $schedule->getObject();
		$data['engineRetryTimerId'] = trim($timerId);
		$this->persist(schedule: $schedule, data: $data);

	}//end markEngineRetryTimer()

	/**
	 * Return a schedule's retry clock to the app-local dispatcher.
	 *
	 * Clears `engineRetryTimerId` BEFORE the caller cancels the timer, so a
	 * crash between the two leaves a timer whose firing the listener refuses.
	 *
	 * @param ObjectEntity $schedule The schedule being taken back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 */
	public function clearEngineRetryTimer(ObjectEntity $schedule): void {
		$data = $schedule->getObject();
		$data['engineRetryTimerId'] = '';
		$this->persist(schedule: $schedule, data: $data);

	}//end clearEngineRetryTimer()

	/**
	 * Show the engine's next run on a flow-delegated schedule.
	 *
	 * Writes `nextRun` through the same sanitised persist as the delegation
	 * markers, so the schedule list reads the clock that fires the schedule
	 * (task 3.3). Nothing else on the schedule changes.
	 *
	 * @param ObjectEntity $schedule The flow-delegated schedule.
	 * @param DateTimeInterface $nextRun The engine's next run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedule-shows-the-engines-next-run
	 */
	public function markEngineNextRun(ObjectEntity $schedule, DateTimeInterface $nextRun): void {
		$data = $schedule->getObject();
		$data['nextRun'] = (new DateTimeImmutable('@' . $nextRun->getTimestamp()))->format('c');
		$this->persist(schedule: $schedule, data: $data);

	}//end markEngineNextRun()

	/**
	 * Find enabled schedules that are due at or before the given moment.
	 *
	 * Enabled schedules are fetched register/schema-wide (RBAC/multi-tenancy off —
	 * the tick runs system-wide, then impersonates each owner before firing) and a
	 * schedule is due when EITHER its own `nextRun <= now` OR (run-reliability) it
	 * carries an open retry sequence whose `retryState.nextAttemptAt <= now` — the
	 * latter fires a schedule whose regular `nextRun` has not arrived yet, so a
	 * pending retry is never silently skipped. Both cuts are applied in PHP for
	 * operator-independent correctness.
	 *
	 * @param DateTimeImmutable $now The current UTC moment.
	 *
	 * @return array<int, ObjectEntity> The due, enabled schedule objects.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 */
	private function findDueSchedules(DateTimeImmutable $now): array {
		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SCHEMA_SLUG)
			->findAll(
				config: ['filters' => ['enabled' => true]],
				_rbac: false,
				_multitenancy: false
			);

		$due = [];
		foreach ($objects as $object) {
			if (($object instanceof ObjectEntity) === false) {
				continue;
			}

			$data = $object->getObject();
			if (($data['enabled'] ?? false) !== true) {
				continue;
			}

			if ($this->isDueAt(data: $data, now: $now) === true) {
				$due[] = $object;
			}
		}//end foreach

		return $due;
	}//end findDueSchedules()

	/**
	 * Whether one enabled schedule is due at the given moment.
	 *
	 * Due by `nextRun` UNLESS the clock is delegated to the engine
	 * (schedules-onto-engine-triggers): a schedule carrying `engineFlowId`
	 * has its occurrences fired by the OpenRegister flow that owns it, and a
	 * once schedule (or an interval no cron expresses) carrying `engineTimerId`
	 * by the one-shot timer that owns it, so selecting it here too would be a
	 * double clock. Due by a pending
	 * retry's `nextAttemptAt` REGARDLESS of delegation, so an open retry
	 * sequence is never silently dropped by handing the clock over, UNLESS a
	 * retry timer owns that attempt (`engineRetryTimerId`, task 2.4).
	 *
	 * What stays due here is the fallback clock (task 3.2): every shape has an
	 * engine home, so only a schedule the bridge could not hand over (no
	 * organisation, no acting identity, a failed publish, a rolled-back mirror)
	 * still reaches this branch, and keeping it is what stops such a schedule
	 * from silently never running.
	 *
	 * @param array<string,mixed> $data The schedule payload.
	 * @param DateTimeImmutable $now The current UTC moment.
	 *
	 * @return bool Whether the schedule should fire this tick.
	 *
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-eligible-schedules-delegate-their-clock-to-the-engine
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-once-schedule-waits-on-the-engines-one-shot-timer
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-an-inexpressible-interval-rides-a-re-armed-one-shot-timer
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-a-delegated-schedules-retry-waits-on-the-engines-one-shot-timer
	 * @spec openspec/specs/schedule-engine-delegation/spec.md#requirement-the-local-tick-is-the-fallback-clock-for-schedules-the-engine-cannot-take
	 */
	private function isDueAt(array $data, DateTimeImmutable $now): bool {
		$delegated = (trim((string)($data['engineFlowId'] ?? '')) !== '' || trim((string)($data['engineTimerId'] ?? '')) !== '');

		$nextRun = $this->parseDate(value: (string)($data['nextRun'] ?? ''));
		if ($delegated === false && ($nextRun === null || $nextRun <= $now)) {
			return true;
		}

		$retryState = $this->normaliseRetryState(raw: ($data['retryState'] ?? null));
		if ($retryState !== null && trim((string)($data['engineRetryTimerId'] ?? '')) === '') {
			$nextAttemptAt = $this->parseDate(value: $retryState['nextAttemptAt']);
			return ($nextAttemptAt === null || $nextAttemptAt <= $now);
		}

		return false;
	}//end isDueAt()

	/**
	 * Process one due schedule, applying the synchronous oversight gates first.
	 *
	 * Three hard blocks run BEFORE the agent is ever invoked (EU AI Act Art. 14):
	 *   1. KILL-SWITCH — if the schedule's organisation has an engaged TenantControl,
	 *      the run is skipped (never runs, even for an authorised approval-run).
	 *   2. BUDGET HARD CAP (cost-guardrails) — if the schedule's organisation/agent
	 *      budget has reached its cap for the current period, the run is skipped
	 *      (never runs, even for an authorised approval-run — a budget-exhausted
	 *      occurrence must not even accumulate a fresh pending Approval). A
	 *      soft-threshold crossing, independent of the block, may fire a one-time
	 *      warning notification — runs continue in that case.
	 *   3. APPROVAL GATE — if the schedule requires approval and this occurrence is not
	 *      authorised (bypass), a single pending Approval is ensured (idempotent) and
	 *      the reviewer notified; the agent does NOT run.
	 * Only when none of the gates apply does the normal commit-before-run dispatch fire.
	 *
	 * @param ObjectEntity $schedule The schedule object to fire.
	 * @param DispatchOptions $options When a schedule is dispatched and which gates apply.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The bypass is a genuine two-mode
	 *   authorisation input (normal run vs. an already-approved occurrence), not a
	 *   responsibility split — both modes share the identical dispatch path.
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#3-dispatcher-kill-switch-scheduleservice
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#2-dispatcher-approval-gate-scheduleservice
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-3-wire-the-budget-gate-into-the-dispatch-path-soft-threshold-delivery
	 */
	private function dispatch(ObjectEntity $schedule, DispatchOptions $options): void {
		$now = $options->now;
		$data = $schedule->getObject();
		$owner = (string)($schedule->getOwner() ?? '');

		// Reset per-schedule run-identity/usage/steps BEFORE either gate can short-circuit
		// to writeRunAudit(): without this, a gate-skipped schedule's audit entry could leak
		// a PREVIOUS schedule's lastRunAsUser/lastRunUsage/lastRunSteps from earlier in the
		// same tick. A skip never runs an agent, so all three reflect "nothing ran" (owner,
		// empty usage, empty step timeline). skill-learnings: lastRunSkillsUsed joins the
		// reset (pre-existing gap since skill-evals) — a gate-skipped entry must never leak
		// a previous run's exposed skill set, or capture could be enqueued for a run that
		// never happened.
		$this->clearPreviousRunState(owner: $owner);

		$status = $this->blockingGate(schedule: $schedule, options: $options);
		if ($status !== null) {
			$this->recordGateSkip(schedule: $schedule, skip: new GateSkip(data: $data, owner: $owner, now: $now, status: $status));
			return;
		}

		match ($options->mode) {
			DispatchOptions::MODE_QUEUE => $this->queueDue(schedule: $schedule, now: $now),
			DispatchOptions::MODE_CLAIMED => $this->runClaimed(schedule: $schedule, now: $now),
			default => $this->runInline(schedule: $schedule, now: $now, prompt: $options->prompt),
		};

	}//end dispatch()

	/**
	 * Clear the per-schedule run identity, usage, steps and skill set of the previous schedule in this tick.
	 *
	 * @param string $owner The schedule's owner, the run identity until a run says otherwise.
	 *
	 * @return void
	 */
	private function clearPreviousRunState(string $owner): void {
		$this->lastRunAsUser = $owner;
		$this->lastRunUsage = [];
		$this->lastRunSteps = [];
		$this->lastRunDisclosure = null;
		$this->lastRunProviderAttempts = [];
		$this->lastRunReferenceAnswers = [];
		$this->lastRunId = '';
		$this->lastRunSkillsUsed = [];
		$this->lastRunQuestion = null;
	}//end clearPreviousRunState()

	/**
	 * The gate that blocks this occurrence, or null when it may run.
	 *
	 * Order: agent switched off, kill-switch, department switch, budget hard cap, human approval.
	 * Delivers the budget soft-threshold warning and sets up the pending approval on the way,
	 * neither of which is fatal to the dispatch.
	 *
	 * @param ObjectEntity    $schedule The due schedule.
	 * @param DispatchOptions $options  The dispatch options.
	 *
	 * @return string|null The skip status, or null when every gate passes.
	 */
	private function blockingGate(ObjectEntity $schedule, DispatchOptions $options): ?string {
		$data         = $schedule->getObject();
		$organisation = (string)($schedule->getOrganisation() ?? '');
		$agentId      = (string)($data['agentId'] ?? '');

		if ($this->agentIsSwitchedOff(agentId: $agentId) === true) {
			return 'skipped_agent_off';
		}

		if ($organisation !== '' && in_array($organisation, $options->engagedOrganisations, true) === true) {
			return 'skipped_killswitch';
		}

		if ($this->departmentSwitch->offDepartmentOf(agentId: $agentId) !== null) {
			return DepartmentSwitch::SKIPPED_STATUS;
		}

		$this->deliverBudgetWarnings(schedule: $schedule, organisation: $organisation, agentId: $agentId);
		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $agentId) === true) {
			return 'skipped_budget';
		}

		if ($options->bypassApprovalGate === false && ($data['requiresApproval'] ?? false) === true) {
			$this->ensureApprovalOrLog(schedule: $schedule);
			return 'awaiting_approval';
		}

		return null;
	}//end blockingGate()

	/**
	 * Deliver the budget soft-threshold warning; a failure is logged, never fatal.
	 *
	 * @param ObjectEntity $schedule     The due schedule.
	 * @param string       $organisation The organisation.
	 * @param string       $agentId      The agent.
	 *
	 * @return void
	 */
	private function deliverBudgetWarnings(ObjectEntity $schedule, string $organisation, string $agentId): void {
		try {
			$this->budgetService->checkAndDeliverWarnings(organisation: $organisation, agentId: $agentId);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq budget soft-threshold check failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}
	}//end deliverBudgetWarnings()

	/**
	 * Make sure the gated occurrence has its one pending Approval; a setup failure is logged and the run stays blocked.
	 *
	 * @param ObjectEntity $schedule The gated schedule.
	 *
	 * @return void
	 */
	private function ensureApprovalOrLog(ObjectEntity $schedule): void {
		try {
			$this->approvalService->ensurePendingApproval(schedule: $schedule);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq approval gate setup failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}
	}//end ensureApprovalOrLog()

	/**
	 * Evaluate the kill-switch/budget-hard-cap/approval-required gates for a
	 * schedule WITHOUT mutating any schedule state or creating a pending
	 * `Approval` — the read-only counterpart of `dispatch()`'s three gates
	 * (run-replay-and-dry-run), reused by `dryRunNow()`/`replayRun()` so a
	 * preview is blocked identically to a real run without side-effecting the
	 * schedule's own cadence or approval queue. The SAME order, the SAME
	 * underlying checks (`isOrganisationEngaged()`, `BudgetService::isBlocked()`,
	 * `requiresApproval`) `dispatch()` uses — extracted, not duplicated.
	 *
	 * Deliberately omits `dispatch()`'s `BudgetService::checkAndDeliverWarnings()`
	 * soft-threshold notification call: that delivers an organisation-level
	 * notification independent of the schedule itself, and firing it on every
	 * dry-run click would be notification spam rather than a governance gate —
	 * the hard-cap block below is unaffected either way.
	 *
	 * @param ObjectEntity $schedule The schedule to evaluate.
	 *
	 * @return string|null One of `skipped_agent_off`|`skipped_killswitch`|`skipped_department_off`|`skipped_budget`|`awaiting_approval`
	 *                     when a gate blocks the run, or null when every gate passes.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-and-replay-respect-existing-governance-gates-without-mutating-schedule-state
	 */
	private function evaluateGates(ObjectEntity $schedule): ?string {
		$data = $schedule->getObject();
		$gate = $this->gateFor(organisation: (string)($schedule->getOrganisation() ?? ''), agentId: (string)($data['agentId'] ?? ''));
		if ($gate !== null) {
			return $gate;
		}

		if (($data['requiresApproval'] ?? false) === true) {
			return 'awaiting_approval';
		}

		return null;
	}//end evaluateGates()

	/**
	 * The gate that holds a run of this agent now, or null: the agent is switched
	 * off, the organisation's kill switch is engaged, or the budget's hard cap is
	 * reached. The same checks, in the same order, as a scheduled run; a standing
	 * goal's turn passes them before it runs (agents-standing-goal). Read-only.
	 *
	 * @param string $organisation The organisation.
	 * @param string $agentId      The agent.
	 *
	 * @return string|null `skipped_agent_off`, `skipped_killswitch`, `skipped_department_off`, `skipped_budget`, or null.
	 *
	 * @spec openspec/changes/agents-standing-goal/specs/agent-schedule/spec.md#requirement-goal-turns-continue-the-same-session-through-the-scheduled-run-gates-req-aggoal-002
	 */
	public function gateFor(string $organisation, string $agentId): string|null {
		if ($this->agentIsSwitchedOff(agentId: $agentId) === true) {
			return 'skipped_agent_off';
		}

		if ($this->isOrganisationEngaged(organisation: $organisation) === true) {
			return 'skipped_killswitch';
		}

		if ($this->departmentSwitch->offDepartmentOf(agentId: $agentId) !== null) {
			return DepartmentSwitch::SKIPPED_STATUS;
		}

		if ($this->budgetService->isBlocked(organisation: $organisation, agentId: $agentId) === true) {
			return 'skipped_budget';
		}

		return null;
	}//end gateFor()

	/**
	 * A goal's own session to continue, when it is the owner's and this is no dry run.
	 *
	 * @param string $sessionUuid The session ('' for none).
	 * @param string $owner       The acting owner.
	 * @param bool   $dryRun      A preview never continues a real session.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/agents-standing-goal/specs/agent-schedule/spec.md#requirement-goal-turns-continue-the-same-session-through-the-scheduled-run-gates-req-aggoal-002
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Mirrors runAgentViaEngine()'s dry-run mode.
	 */
	private function continuedSession(string $sessionUuid, string $owner, bool $dryRun): ?ObjectEntity {
		if ($sessionUuid === '' || $dryRun === true) {
			return null;
		}

		$session = $this->objectService->find(
			id: $sessionUuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA),
			_rbac: false,
			_multitenancy: false
		);
		if ($session === null || (string)($session->getObject()['userId'] ?? '') !== $owner) {
			return null;
		}

		return $session;
	}//end continuedSession()

	/**
	 * Preview a schedule's agent run as a dry-run (run-replay-and-dry-run):
	 * the SAME governance gates as a real run apply (`evaluateGates()`), but on
	 * pass the schedule's `nextRun`/`repeat`/`enabled` state is NEVER mutated
	 * and no `Approval` is created — a preview must be repeatable without
	 * affecting the schedule's real cadence.
	 *
	 * Returns `{status: 'blocked', gate: ...}` when a governance gate refused the
	 * preview, otherwise `{status: 'ok'|'error', error, steps, summary}`.
	 *
	 * @param ObjectEntity $schedule The schedule to preview.
	 *
	 * @return array{status:string,gate?:string,error?:?string,steps?:array<int,array<string,mixed>>,summary?:string}
	 *
	 * @throws EngineRequiredException When `hermiq.engine.enabled` is off.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-and-replay-require-the-in-app-agent-engine
	 */
	public function dryRunNow(ObjectEntity $schedule): array {
		if ($this->isEngineEnabled() === false) {
			throw new EngineRequiredException();
		}

		$gate = $this->evaluateGates(schedule: $schedule);
		if ($gate !== null) {
			return ['status' => 'blocked', 'gate' => $gate];
		}

		$data = $schedule->getObject();
		$prompt = (string)($data['prompt'] ?? '');
		$startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$this->lastRunUsage = [];
		$this->lastRunSteps = [];
		$this->lastRunDisclosure = null;
		$this->lastRunProviderAttempts = [];
		$this->lastRunReferenceAnswers = [];
		$this->lastRunAsUser = (string)($schedule->getOwner() ?? '');
		$this->lastRunId = '';

		$status = 'ok';
		$summary = '';
		try {
			$summary = $this->runAgentAsOwner(
				owner: (string)($schedule->getOwner() ?? ''),
				agentId: (string)($data['agentId'] ?? ''),
				prompt: $prompt,
				organisation: (string)($schedule->getOrganisation() ?? ''),
				dryRun: true
			);
		} catch (Throwable $e) {
			$status = 'error';
			$summary = 'error: ' . $e->getMessage();
		}

		// Snapshot for the audit entry's own `status` field WITHOUT persisting
		// it — dryRunNow() must never mutate the schedule itself (spec).
		$auditData = $data;
		$auditData['lastStatus'] = $status;

		$this->writeRunAudit(
			schedule: $schedule,
			record: new RunAuditRecord(
				data: $auditData,
				summary: $summary,
				startedAt: $startedAt,
				attempt: 1,
				dryRun: true
			)
		);

		$error = null;
		if ($status === 'error') {
			$error = $summary;
		}

		return [
			'status' => $status,
			'error' => $error,
			'steps' => $this->lastRunSteps,
			'summary' => $this->redactionService->redact($summary),
		];

	}//end dryRunNow()

	/**
	 * Replay a past run's exact recorded prompt as a fresh dry-run and diff
	 * the outcome against the original run's recorded trace
	 * (run-replay-and-dry-run). Always executes as a dry-run — a replay never
	 * actually invokes a side-effecting tool, identical to `dryRunNow()`.
	 *
	 * @param ObjectEntity $schedule The schedule owning the run to replay.
	 * @param string $runId The original run's AuditTrail UUID.
	 * @param array<string,mixed> $originalTrace The original run's already-fetched trace
	 *                                           (`RunHistoryService::getRunTrace()`'s
	 *                                           return shape) — the caller (the
	 *                                           controller) already reads this to apply
	 *                                           its own 404/anti-probing checks, so it is
	 *                                           passed in rather than re-read here.
	 *
	 * @return array{status:string,gate?:string,scheduleId?:string,replayOf?:string,original?:array<string,mixed>,replay?:array<string,mixed>,diff?:array<string,mixed>}
	 *                                                                                                                                                                   `{status: 'blocked', gate: ...}` when a governance gate refused the
	 *                                                                                                                                                                   replay, otherwise the full original/replay/diff payload.
	 *
	 * @throws EngineRequiredException When `hermiq.engine.enabled` is off.
	 * @throws RuntimeException When the original run's prompt was never persisted
	 *                          (a run recorded before this change shipped).
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
	 */
	public function replayRun(ObjectEntity $schedule, string $runId, array $originalTrace): array {
		if ($this->isEngineEnabled() === false) {
			throw new EngineRequiredException('Replay requires the in-app agent engine. Enable the engine.enabled feature flag first.');
		}

		$originalPrompt = ($originalTrace['prompt'] ?? null);
		if (is_string($originalPrompt) === false || $originalPrompt === '') {
			throw new RuntimeException('This run is not available for replay — it was recorded before replay support shipped.');
		}

		$gate = $this->evaluateGates(schedule: $schedule);
		if ($gate !== null) {
			return ['status' => 'blocked', 'gate' => $gate];
		}

		$data = $schedule->getObject();
		$startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$this->lastRunUsage = [];
		$this->lastRunSteps = [];
		$this->lastRunDisclosure = null;
		$this->lastRunProviderAttempts = [];
		$this->lastRunReferenceAnswers = [];
		$this->lastRunAsUser = (string)($schedule->getOwner() ?? '');
		$this->lastRunId = '';

		$status = 'ok';
		$summary = '';
		try {
			$summary = $this->runAgentAsOwner(
				owner: (string)($schedule->getOwner() ?? ''),
				agentId: (string)($data['agentId'] ?? ''),
				prompt: $originalPrompt,
				organisation: (string)($schedule->getOrganisation() ?? ''),
				dryRun: true
			);
		} catch (Throwable $e) {
			$status = 'error';
			$summary = 'error: ' . $e->getMessage();
		}

		$auditData = $data;
		$auditData['lastStatus'] = $status;

		$this->writeRunAudit(
			schedule: $schedule,
			record: new RunAuditRecord(
				data: $auditData,
				summary: $summary,
				startedAt: $startedAt,
				attempt: 1,
				dryRun: true,
				replayOf: $runId,
				promptOverride: $originalPrompt
			)
		);

		$replaySummary = $this->redactionService->redact($summary);
		$originalSummary = (string)($originalTrace['summary'] ?? '');

		return [
			'status' => $status,
			'scheduleId' => (string)$schedule->getUuid(),
			'replayOf' => $runId,
			'original' => [
				'status' => ($originalTrace['status'] ?? null),
				'steps' => ($originalTrace['steps'] ?? []),
				'summary' => ($originalTrace['summary'] ?? null),
			],
			'replay' => [
				'status' => $status,
				'steps' => $this->lastRunSteps,
				'summary' => $replaySummary,
			],
			'diff' => $this->diffTrace(
				originalSteps: ($originalTrace['steps'] ?? []),
				replaySteps: $this->lastRunSteps,
				originalSummary: $originalSummary,
				replaySummary: $replaySummary
			),
		];

	}//end replayRun()

	/**
	 * Diff a replay's step timeline against the original run's (run-replay-and-dry-run).
	 * The ORIGINAL run's real tool arguments/results were never persisted
	 * (`run-trace-observability` Risk 4), so only the tool-name sequence, the
	 * outcomes and the final output text can be compared. The steps are aligned by
	 * RunComparator, the same alignment the run comparison uses, so one extra call
	 * shows as one difference rather than shifting every later call.
	 *
	 * @param array<int,array<string,mixed>> $originalSteps The original run's step timeline.
	 * @param array<int,array<string,mixed>> $replaySteps The replay's step timeline.
	 * @param string $originalSummary The original run's redacted summary.
	 * @param string $replaySummary The replay's redacted summary.
	 *
	 * @return array{toolSequenceMatches:bool,toolCalls:list<array>,outputChanged:bool}
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-replay-re-executes-a-run-s-exact-recorded-prompt-as-a-dry-run-and-diffs-the-outcome
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-steps-are-aligned-so-an-extra-step-shows-as-one-difference-req-rcmp-002
	 */
	private function diffTrace(array $originalSteps, array $replaySteps, string $originalSummary, string $replaySummary): array {
		return (new RunComparator())->toReplayDiff(
			originalSteps: $originalSteps,
			replaySteps: $replaySteps,
			originalSummary: $originalSummary,
			replaySummary: $replaySummary
		);
	}//end diffTrace()

	/**
	 * Record a gate skip: advance nextRun, set the gate status, persist, and audit.
	 *
	 * A gated/halted occurrence does NOT consume the repeat counter and does NOT
	 * disable the schedule — it simply does not run. nextRun IS advanced (per the gate
	 * contract) so a recurring schedule is not perpetually due while gated/halted. One
	 * redacted audit entry records the skip so no gated occurrence escapes the trail
	 * (ADR-004). Non-fatal by contract.
	 *
	 * @param ObjectEntity $schedule The gated schedule.
	 * @param GateSkip $skip An occurrence a gate held back, and why.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#2-dispatcher-approval-gate-scheduleservice
	 * @spec openspec/changes/archive/2026-09-06-human-approval-gate-enforcement/tasks.md#3-dispatcher-kill-switch-scheduleservice
	 * @spec openspec/changes/archive/2026-07-12-cost-guardrails/tasks.md#task-3-wire-the-budget-gate-into-the-dispatch-path-soft-threshold-delivery
	 */
	private function recordGateSkip(ObjectEntity $schedule, GateSkip $skip): void {
		$data = $skip->data;
		$owner = $skip->owner;
		$now = $skip->now;
		$status = $skip->status;
		$startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		// Run-reliability: a pending retry attempt's own number is preserved — a
		// kill-switch/budget/approval skip does NOT touch retryState, so the retry
		// stays due and fires with the SAME attempt number once the gate clears.
		$attempt = $this->currentAttemptNumber(data: $data);

		$nextRun = $this->computeNextRun(kind: (string)($data['kind'] ?? ''), data: $data, owner: $owner, now: $now);
		$data['nextRun'] = $nextRun?->format('c');
		$data['lastStatus'] = $status;
		$data['lastError'] = null;
		$data = self::withoutPending(data: $data);

		$this->persist(schedule: $schedule, data: $data);
		$this->writeRunAudit(
			schedule: $schedule,
			record: new RunAuditRecord(
				data: $data,
				summary: '',
				startedAt: $startedAt,
				attempt: $attempt
			)
		);

	}//end recordGateSkip()

	/**
	 * The attempt number about to run (or being gate-skipped) for a schedule's
	 * current occurrence — 1 for a fresh occurrence, or `retryState.attempt + 1`
	 * when an open retry sequence is pending (run-reliability).
	 *
	 * @param array<string,mixed> $data The schedule payload.
	 *
	 * @return int The 1-based attempt number.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-run-history-surfaces-retry-attempts-and-dead-letter-circuit-breaker-outcomes-mvp
	 */
	private function currentAttemptNumber(array $data): int {
		$retryState = $this->normaliseRetryState(raw: ($data['retryState'] ?? null));
		if ($retryState === null) {
			return 1;
		}

		return ($retryState['attempt'] + 1);
	}//end currentAttemptNumber()

	/**
	 * Run one due schedule end-to-end (the normal, ungated path).
	 *
	 * Order matters for at-most-once safety: run-state (`nextRun`, `lastStatus`,
	 * `repeat.completed`) is committed BEFORE the agent turn, so a crash during the
	 * (long) agent run cannot re-fire the same occurrence.
	 *
	 * run-reliability: this same method also drives a RETRY attempt of an already
	 * committed occurrence (findDueSchedules() selects a schedule whose
	 * `retryState.nextAttemptAt` is due). A retry attempt is distinguished from a
	 * fresh occurrence by the presence of `retryState` on a `retryEnabled` schedule
	 * — see isRetryAttempt() — and does NOT repeat the nextRun/repeat commit-before-run
	 * advance (that already happened on the occurrence's first attempt); it only
	 * re-invokes the agent and finalises the retry/dead-letter/circuit-breaker state.
	 * The once/finite-repeat auto-disable is deferred on a retry-enabled schedule
	 * until the retry sequence resolves (success or dead-letter) — see $deferDisable.
	 *
	 * @param ObjectEntity $schedule The schedule object to fire.
	 * @param DateTimeImmutable $now The current UTC moment.
	 * @param string|null $prompt The prompt for this occurrence instead of the schedule's own.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-dead-letter-state-after-retries-are-exhausted-with-manual-re-run-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-consecutive-dead-letter-circuit-breaker-auto-pauses-a-schedule-mvp
	 */
	private function runDue(ObjectEntity $schedule, DateTimeImmutable $now, ?string $prompt = null): void {
		$data = $schedule->getObject();

		$occurrence = $this->startOccurrence(schedule: $schedule, data: $data, now: $now);
		// Oversight-ask-and-hold: an answered question runs this occurrence with the
		// answer's prompt; the schedule's own prompt stays as it is.
		$occurrence['prompt'] = $prompt;

		$this->persist(schedule: $schedule, data: $occurrence['data']);

		$this->runCommitted(schedule: $schedule, occurrence: $occurrence, now: $now);

	}//end runDue()

	/**
	 * Run an occurrence whose advance is already committed: the agent turn, the
	 * delivery, the outcome, the run audit, and the final save or delete.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param array<string, mixed> $occurrence The committed occurrence: data, attemptNumber,
	 *                                         deferDisable, limitReached and retryEnabled.
	 * @param DateTimeImmutable $now The dispatch moment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-fire-due-schedules-and-run-the-agent-mvp
	 */
	private function runCommitted(ObjectEntity $schedule, array $occurrence, DateTimeImmutable $now): void {
		$attemptNumber = $occurrence['attemptNumber'];
		$limitReached = $occurrence['limitReached'];

		// Wall-clock start of the agent turn, for the run-audit timing (run-audit-log).
		$startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		['data' => $data, 'summary' => $summary, 'succeeded' => $succeeded] = $this->runTurn(schedule: $schedule, occurrence: $occurrence, now: $now);

		// The outcome is recorded: no occurrence is in flight any more.
		$data = self::withoutPending(data: $data);

		// Write the explicit, redacted per-run AuditTrail entry (run-audit-log). Done
		// for BOTH success and error, and BEFORE any delete, so no run — including the
		// final occurrence of a finite repeat — escapes the immutable trail. Never
		// fatal to the tick (ADR-004): a redaction/audit failure is logged, not raised.
		$this->writeRunAudit(
			schedule: $schedule,
			record: new RunAuditRecord(
				data: $data,
				summary: $summary,
				startedAt: $startedAt,
				attempt: $attemptNumber
			)
		);

		// Personal-preferences: the owner asked to hear when a run is done. Only a
		// run that resolved (not one waiting for a retry), and never fatal.
		if (($data['lastStatus'] ?? '') !== 'retry_pending') {
			$this->notifyRunDone(schedule: $schedule, data: $data, succeeded: $succeeded);
		}

		// Run-reliability: the deferred finite-repeat delete only fires once the
		// occurrence has actually RESOLVED (ok / error / dead_letter /
		// paused_circuit_breaker) — never while a retry is still pending, or the
		// schedule would be destroyed mid-sequence and the pending retry lost.
		if ($limitReached === true && $data['lastStatus'] !== 'retry_pending') {
			$this->deleteSchedule(schedule: $schedule);
			return;
		}

		$this->persist(schedule: $schedule, data: $data);

	}//end runCommitted()

	/**
	 * Run the agent turn of a committed occurrence, deliver it and apply its outcome.
	 *
	 * Operates on the SAME data that already carries the committed advance; see the crash-safety note inside.
	 *
	 * @param ObjectEntity         $schedule   The schedule.
	 * @param array<string, mixed> $occurrence The committed occurrence (see runCommitted()).
	 * @param DateTimeImmutable    $now        The dispatch moment.
	 *
	 * @return array{data: array<string, mixed>, summary: string, succeeded: bool} The data after the outcome, the run summary and whether it succeeded.
	 */
	private function runTurn(ObjectEntity $schedule, array $occurrence, DateTimeImmutable $now): array {
		$data = $occurrence['data'];
		$attemptNumber = $occurrence['attemptNumber'];
		$deferDisable = $occurrence['deferDisable'];
		$retryEnabled = $occurrence['retryEnabled'];
		$summary = '';
		$succeeded = false;

		// Run the agent + deliver + finalise inside a try/catch that operates on the
		// SAME $data that already carries the committed advance (nextRun / disabled
		// one-shot / bumped repeat). CRASH-SAFETY INVARIANT (task 4.2): whether the
		// turn succeeds or fails, the failure branch must NOT re-read the stale
		// pre-commit entity nor recompute nextRun — reverting the advance would make
		// a failing schedule stay perpetually due and re-fire every tick, defeating
		// commit-before-run. On failure the advance stays; only lastStatus/lastError
		// (and the run-reliability retry/dead-letter/circuit-breaker fields) change.
		try {
			$output = $this->runAgentAsOwner(
				owner: (string)($schedule->getOwner() ?? ''),
				agentId: (string)($data['agentId'] ?? ''),
				prompt: (($occurrence['prompt'] ?? null) ?? (string)($data['prompt'] ?? '')),
				organisation: (string)($schedule->getOrganisation() ?? ''),
				anchor: $schedule,
				startValues: (array)($data['startValues'] ?? [])
			);

			// Run-trace-observability: a `delivery` step timed around the existing
			// DeliveryService call — appended AFTER any context/history/tool/llm
			// steps runAgentAsOwner() already captured, never fatal to the run
			// (DeliveryService already promises never to throw; a failed delivery
			// is recorded as outcome=error, not an aborted run).
			$deliveryStartedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
			$delivery = $this->deliver(
				channel: (string)($data['deliver'] ?? 'none'),
				output: $output,
				schedule: $schedule
			);
			$this->appendDeliveryStep(startedAt: $deliveryStartedAt, delivery: $delivery);

			$data = $this->applySuccessOutcome(data: $data, delivery: $delivery, deferDisable: $deferDisable);
			$summary = $output;
			$succeeded = true;
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq schedule %s failed: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);

			$data = $this->applyFailureOutcome(
				schedule: $schedule,
				attempt: new FailedAttempt(
					data: $data,
					retryEnabled: $retryEnabled,
					attemptNumber: $attemptNumber,
					deferDisable: $deferDisable,
					now: $now,
					error: $e
				)
			);
			$summary = 'error: ' . $e->getMessage();
		}//end try

		return ['data' => $data, 'summary' => $summary, 'succeeded' => $succeeded];
	}//end runTurn()

	/**
	 * Commit a due occurrence and queue it for a background worker.
	 *
	 * The advance is committed exactly as before a run in the tick's own
	 * process (nextRun, repeat, a disabled one-shot), with `lastStatus: queued`
	 * and the occurrence key in `pendingOccurrence`; then one ScheduleRunJob is
	 * added for that key. A job already in the list for the key is not added
	 * again.
	 *
	 * @param ObjectEntity      $schedule The due schedule, past its gates.
	 * @param DateTimeImmutable $now      The tick's moment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-fire-due-schedules-and-run-the-agent-mvp
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 */
	private function queueDue(ObjectEntity $schedule, DateTimeImmutable $now): void {
		$uuid = (string)$schedule->getUuid();
		$data = $schedule->getObject();
		$key = OccurrenceClaim::keyFor(scheduleUuid: $uuid, data: $data);

		$occurrence = $this->startOccurrence(schedule: $schedule, data: $data, now: $now);
		$data = $occurrence['data'];
		$data['lastStatus'] = 'queued';
		$data['pendingOccurrence'] = $key;
		$data['pendingSince'] = $now->format('c');
		$this->persist(schedule: $schedule, data: $data);

		$argument = ['scheduleId' => $uuid, 'occurrenceKey' => $key];
		if ($this->jobList->has(ScheduleRunJob::class, $argument) === false) {
			$this->jobList->add(ScheduleRunJob::class, $argument);
		}

	}//end queueDue()

	/**
	 * Run a due occurrence in this process, under the same claim a worker takes.
	 *
	 * An engine-fired or approved run (runNow) and a local retry of the same
	 * schedule cannot run at the same time: whoever holds the claim runs, the
	 * other does nothing. Without a claim wired it runs as it always did.
	 *
	 * @param ObjectEntity      $schedule The due schedule, past its gates.
	 * @param DateTimeImmutable $now      The dispatch moment.
	 * @param string|null       $prompt   The prompt for this occurrence instead of the schedule's own.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-each-occurrence-is-claimed-once-whatever-the-number-of-workers-req-prun-001
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 */
	private function runInline(ObjectEntity $schedule, DateTimeImmutable $now, ?string $prompt = null): void {
		if ($this->occurrenceClaim === null || $this->claimsOccurrences() === false) {
			$this->runDue(schedule: $schedule, now: $now, prompt: $prompt);
			return;
		}

		$uuid = (string)$schedule->getUuid();
		$key = OccurrenceClaim::keyFor(scheduleUuid: $uuid, data: $schedule->getObject());
		if ($this->occurrenceClaim->claim(scheduleUuid: $uuid, occurrenceKey: $key, ttlSeconds: RunConcurrencySettings::CLAIM_TTL_SECONDS) === false) {
			$this->logger->info(
				sprintf('Hermiq schedule %s is already running on a worker; this run does not start.', $uuid)
			);
			return;
		}

		try {
			$this->runDue(schedule: $schedule, now: $now, prompt: $prompt);
		} finally {
			$this->occurrenceClaim->release(scheduleUuid: $uuid);
		}

	}//end runInline()

	/**
	 * Run the occurrence the tick committed, on the worker that holds its claim.
	 *
	 * The advance is not committed a second time: the schedule is marked
	 * `running` and the committed occurrence runs as it would have in the tick.
	 *
	 * @param ObjectEntity      $schedule The schedule, re-read after the claim.
	 * @param DateTimeImmutable $now      The worker's moment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-fire-due-schedules-and-run-the-agent-mvp
	 */
	private function runClaimed(ObjectEntity $schedule, DateTimeImmutable $now): void {
		$data = $schedule->getObject();
		$data['lastStatus'] = 'running';
		$data['pendingSince'] = $now->format('c');
		$this->persist(schedule: $schedule, data: $data);

		$this->runCommitted(schedule: $schedule, occurrence: $this->committedOccurrence(data: $data), now: $now);

	}//end runClaimed()

	/**
	 * Run one queued occurrence of a schedule on this worker.
	 *
	 * In order: the schedule must still have this occurrence in flight; the
	 * run must fit under the administrator's limits, or the occurrence goes
	 * back in the queue; the worker must win the claim; and after the claim the
	 * schedule is read again, so a worker that won a claim another worker had
	 * just released finds the occurrence already done. The gates for the agent
	 * switch, the kill switch, the budget and approval are then checked again,
	 * because time passed since the tick queued it.
	 *
	 * @param string $scheduleUuid  The schedule.
	 * @param string $occurrenceKey The occurrence the tick queued.
	 *
	 * @return string `ran`, `stale`, `claimed_elsewhere`, `deferred` or `gone`.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-each-occurrence-is-claimed-once-whatever-the-number-of-workers-req-prun-001
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-an-administrator-limits-how-many-runs-go-at-once-req-prun-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity) carried in with operations-parallel-run-workers;
	 * splitting it is follow-up work, not part of this merge.
	 * @SuppressWarnings(PHPMD.NPathComplexity) carried in with operations-parallel-run-workers; splitting it
	 * is follow-up work, not part of this merge.
	 */
	public function runQueued(string $scheduleUuid, string $occurrenceKey): string {
		$schedule = $this->findSchedule(uuid: $scheduleUuid);
		if ($schedule === null) {
			return 'gone';
		}

		if ($occurrenceKey === '' || OccurrenceClaim::pendingOf(data: $schedule->getObject()) !== $occurrenceKey) {
			return 'stale';
		}

		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		if ($this->fitsUnderLimits(schedule: $schedule, now: $now) === false) {
			// Back in the queue, never dropped: another worker picks it up later.
			$this->jobList->add(ScheduleRunJob::class, ['scheduleId' => $scheduleUuid, 'occurrenceKey' => $occurrenceKey]);
			return 'deferred';
		}

		if ($this->claimOccurrence(scheduleUuid: $scheduleUuid, occurrenceKey: $occurrenceKey) === false) {
			return 'claimed_elsewhere';
		}

		try {
			return $this->runClaimedQueued(scheduleUuid: $scheduleUuid, occurrenceKey: $occurrenceKey, now: $now);
		} finally {
			$this->occurrenceClaim->release(scheduleUuid: $scheduleUuid);
		}

	}//end runQueued()

	/**
	 * Claim one queued occurrence for this worker.
	 *
	 * @param string $scheduleUuid The schedule.
	 * @param string $occurrenceKey The occurrence.
	 *
	 * @return bool False when claiming is not wired, not on, or another worker holds it.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-an-administrator-limits-how-many-runs-go-at-once-req-prun-003
	 */
	private function claimOccurrence(string $scheduleUuid, string $occurrenceKey): bool {
		if ($this->occurrenceClaim === null || $this->claimsOccurrences() === false) {
			return false;
		}

		return $this->occurrenceClaim->claim(
			scheduleUuid: $scheduleUuid,
			occurrenceKey: $occurrenceKey,
			ttlSeconds: RunConcurrencySettings::CLAIM_TTL_SECONDS
		);
	}//end claimOccurrence()

	/**
	 * Run a claimed queued occurrence, unless the schedule moved on since the claim.
	 *
	 * @param string $scheduleUuid The schedule.
	 * @param string $occurrenceKey The occurrence that was claimed.
	 * @param DateTimeImmutable $now The worker's moment.
	 *
	 * @return string `stale` when the schedule is gone or its pending occurrence changed, else `ran`.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-an-administrator-limits-how-many-runs-go-at-once-req-prun-003
	 */
	private function runClaimedQueued(string $scheduleUuid, string $occurrenceKey, DateTimeImmutable $now): string {
		$schedule = $this->findSchedule(uuid: $scheduleUuid);
		if ($schedule === null || OccurrenceClaim::pendingOf(data: $schedule->getObject()) !== $occurrenceKey) {
			return 'stale';
		}

		try {
			$this->dispatch(
				schedule: $schedule,
				options: new DispatchOptions(
					now: $now,
					engagedOrganisations: $this->tenantKillSwitch->engagedOrganisations(),
					mode: DispatchOptions::MODE_CLAIMED
				)
			);
		} catch (Throwable $e) {
			$this->recordFailure(schedule: $schedule, error: $e);
		}

		return 'ran';
	}//end runClaimedQueued()

	/**
	 * Whether one more scheduled run fits under the limits, counting the runs
	 * that are running now within their time-to-live, on the instance and in
	 * the schedule's organisation. Without limits wired, or when the running
	 * runs cannot be counted, the run fits: a limit is a throttle, not a gate.
	 *
	 * @param ObjectEntity      $schedule The schedule about to run.
	 * @param DateTimeImmutable $now      The worker's moment.
	 *
	 * @return bool True when the run may start.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-an-administrator-limits-how-many-runs-go-at-once-req-prun-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 */
	private function fitsUnderLimits(ObjectEntity $schedule, DateTimeImmutable $now): bool {
		if ($this->runConcurrency === null) {
			return true;
		}

		try {
			$running = $this->schedulesWithStatus(status: 'running');
		} catch (Throwable $e) {
			$this->logger->warning(
				'Hermiq could not count the running scheduled runs; the limit is not applied: ' . $e->getMessage(),
				['exception' => $e]
			);
			return true;
		}

		$organisation = (string)($schedule->getOrganisation() ?? '');
		$onInstance = 0;
		$inOrganisation = 0;
		foreach ($running as $other) {
			if ((string)$other->getUuid() === (string)$schedule->getUuid()
				|| OccurrenceClaim::isLiveRun(data: $other->getObject(), now: $now, ttlSeconds: RunConcurrencySettings::CLAIM_TTL_SECONDS) === false
			) {
				continue;
			}

			$onInstance++;
			if ($organisation !== '' && (string)($other->getOrganisation() ?? '') === $organisation) {
				$inOrganisation++;
			}
		}

		return $this->runConcurrency->admits(runningOnInstance: $onInstance, runningInOrganisation: $inOrganisation);

	}//end fitsUnderLimits()

	/**
	 * Record every occurrence whose worker was lost as a failed run.
	 *
	 * An occurrence still `queued` or `running` a time-to-live after it was
	 * queued or started, whose claim nobody holds, is failed with "The worker
	 * stopped before the run finished." and handed to the schedule's retry
	 * policy, which retries under a new attempt key. It is never run again
	 * under its own key. Never fatal to the tick.
	 *
	 * @param DateTimeImmutable $now The tick's moment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-a-lost-worker-is-recorded-as-a-failed-run-req-prun-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OccurrenceClaim is a set of pure functions over a schedule's
	 * stored data; it holds no state to inject.
	 */
	private function sweepLostOccurrences(DateTimeImmutable $now): void {
		if ($this->occurrenceClaim === null || $this->claimsOccurrences() === false) {
			return;
		}

		try {
			$inFlight = array_merge($this->schedulesWithStatus(status: 'queued'), $this->schedulesWithStatus(status: 'running'));
		} catch (Throwable $e) {
			$this->logger->warning('Hermiq could not sweep for lost scheduled runs: ' . $e->getMessage(), ['exception' => $e]);
			return;
		}

		foreach ($inFlight as $schedule) {
			if (OccurrenceClaim::isStale(data: $schedule->getObject(), now: $now, ttlSeconds: RunConcurrencySettings::CLAIM_TTL_SECONDS) === false) {
				continue;
			}

			$uuid = (string)$schedule->getUuid();
			// A worker that still holds the claim is still running: leave it.
			if ($this->occurrenceClaim->claim(scheduleUuid: $uuid, occurrenceKey: 'sweep', ttlSeconds: 60) === false) {
				continue;
			}

			try {
				$this->recordLostOccurrence(schedule: $schedule, now: $now);
			} catch (Throwable $e) {
				$this->logger->warning(sprintf('Hermiq could not record the lost run of schedule %s: %s', $uuid, $e->getMessage()), ['exception' => $e]);
			} finally {
				$this->occurrenceClaim->release(scheduleUuid: $uuid);
			}
		}//end foreach

	}//end sweepLostOccurrences()

	/**
	 * Fail a lost occurrence and apply the schedule's retry policy.
	 *
	 * @param ObjectEntity      $schedule The schedule with the lost occurrence.
	 * @param DateTimeImmutable $now      The tick's moment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-a-lost-worker-is-recorded-as-a-failed-run-req-prun-002
	 */
	private function recordLostOccurrence(ObjectEntity $schedule, DateTimeImmutable $now): void {
		$data = $schedule->getObject();
		$occurrence = $this->committedOccurrence(data: $data);
		$error = new RuntimeException(self::LOST_WORKER_MESSAGE);

		$data = $this->applyFailureOutcome(
			schedule: $schedule,
			attempt: new FailedAttempt(
				data: $data,
				retryEnabled: $occurrence['retryEnabled'],
				attemptNumber: $occurrence['attemptNumber'],
				deferDisable: $occurrence['deferDisable'],
				now: $now,
				error: $error
			)
		);
		$data = self::withoutPending(data: $data);

		// Nothing ran in this process: the audit entry must not carry another run's identity.
		$this->lastRunAsUser = (string)($schedule->getOwner() ?? '');
		$this->lastRunUsage = [];
		$this->lastRunSteps = [];
		$this->lastRunDisclosure = null;
		$this->lastRunProviderAttempts = [];
		$this->lastRunReferenceAnswers = [];
		$this->lastRunId = '';
		$this->lastRunSkillsUsed = [];
		$this->writeRunAudit(
			schedule: $schedule,
			record: new RunAuditRecord(
				data: $data,
				summary: 'error: ' . self::LOST_WORKER_MESSAGE,
				startedAt: $now,
				attempt: $occurrence['attemptNumber']
			)
		);

		if ($occurrence['limitReached'] === true && ($data['lastStatus'] ?? '') !== 'retry_pending') {
			$this->deleteSchedule(schedule: $schedule);
			return;
		}

		$this->persist(schedule: $schedule, data: $data);

	}//end recordLostOccurrence()

	/**
	 * Whether the tick queues occurrences for workers: a claim is wired and the
	 * installed OpenRegister can take it.
	 *
	 * @return bool True when occurrences are claimed and queued.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-fire-due-schedules-and-run-the-agent-mvp
	 */
	private function claimsOccurrences(): bool {
		return $this->occurrenceClaim !== null && $this->occurrenceClaim->isAvailable() === true;

	}//end claimsOccurrences()

	/**
	 * The schedules whose `lastStatus` is the given one, across organisations.
	 *
	 * @param string $status The status.
	 *
	 * @return ObjectEntity[] The schedules.
	 */
	private function schedulesWithStatus(string $status): array {
		$objects = $this->objectService
			->setRegister(self::REGISTER_SLUG)
			->setSchema(self::SCHEMA_SLUG)
			->findAll(
				config: ['filters' => ['lastStatus' => $status]],
				_rbac: false,
				_multitenancy: false
			);

		return array_values(
			array_filter(
				$objects,
				static fn (mixed $object): bool => $object instanceof ObjectEntity && (($object->getObject()['lastStatus'] ?? '') === $status)
			)
		);

	}//end schedulesWithStatus()

	/**
	 * One schedule by uuid, read past RBAC as the dispatcher does, or null.
	 *
	 * @param string $uuid The schedule.
	 *
	 * @return ObjectEntity|null The schedule.
	 */
	private function findSchedule(string $uuid): ?ObjectEntity {
		if (trim($uuid) === '') {
			return null;
		}

		$found = $this->objectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
			_rbac: false,
			_multitenancy: false
		);

		if (($found instanceof ObjectEntity) === false) {
			return null;
		}

		return $found;

	}//end findSchedule()

	/**
	 * The occurrence the tick committed, worked out again from the schedule it saved.
	 *
	 * Mirrors startRetryAttempt() and startFreshOccurrence() after their commit:
	 * a retry is attempt n+1 of the retry state the commit left untouched; the
	 * repeat count was already bumped, so the limit is reached when it is at or
	 * past `times`.
	 *
	 * @param array<string, mixed> $data The committed schedule.
	 *
	 * @return array{data: array<string, mixed>, attemptNumber: int, deferDisable: bool, limitReached: bool, retryEnabled: bool}
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-fire-due-schedules-and-run-the-agent-mvp
	 */
	private function committedOccurrence(array $data): array {
		$retryEnabled = (($data['retryEnabled'] ?? false) === true);
		$retryState = $this->normaliseRetryState(raw: ($data['retryState'] ?? null));
		$attempt = 1;
		if ($retryEnabled === true && $retryState !== null) {
			$attempt = ($retryState['attempt'] + 1);
		}

		$repeat = $this->normaliseRepeat(repeat: ($data['repeat'] ?? []));
		$limitReached = ($repeat['times'] > 0 && $repeat['completed'] >= $repeat['times']);
		$isOnce = ((string)($data['kind'] ?? '') === 'once');

		return [
			'data' => $data,
			'attemptNumber' => $attempt,
			'deferDisable' => ($retryEnabled === true && ($isOnce === true || $limitReached === true)),
			'limitReached' => $limitReached,
			'retryEnabled' => $retryEnabled,
		];

	}//end committedOccurrence()

	/**
	 * The schedule with no occurrence in flight.
	 *
	 * @param array<string, mixed> $data The schedule.
	 *
	 * @return array<string, mixed> The schedule.
	 */
	private static function withoutPending(array $data): array {
		$data['pendingOccurrence'] = null;
		$data['pendingSince'] = null;

		return $data;

	}//end withoutPending()

	/**
	 * Compute the commit-before-run advance for one occurrence — either a FRESH
	 * occurrence (the unchanged nextRun/repeat advance) or a RETRY ATTEMPT of an
	 * already-committed occurrence (run-reliability; no re-advance, only marks
	 * running and preserves the deferred-disable decision).
	 *
	 * A retry attempt is distinguished from a fresh occurrence by the presence of
	 * `retryState` on a `retryEnabled` schedule. The once/finite-repeat
	 * auto-disable is DEFERRED on a retry-enabled schedule until the retry
	 * sequence resolves (success or dead-letter) — see `deferDisable` — so a due
	 * retry is never dropped by findDueSchedules()'s `enabled=true` filter.
	 *
	 * @param ObjectEntity $schedule The schedule object to fire.
	 * @param array<string,mixed> $data The schedule payload (getObject() snapshot).
	 * @param DateTimeImmutable $now The current UTC moment.
	 *
	 * @return array{data:array<string,mixed>, attemptNumber:int, deferDisable:bool, limitReached:bool, retryEnabled:bool}
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-dead-letter-state-after-retries-are-exhausted-with-manual-re-run-mvp
	 */
	private function startOccurrence(ObjectEntity $schedule, array $data, DateTimeImmutable $now): array {
		$retryEnabled = (($data['retryEnabled'] ?? false) === true);
		$existingRetryState = $this->normaliseRetryState(raw: ($data['retryState'] ?? null));

		if ($retryEnabled === true && $existingRetryState !== null) {
			return $this->startRetryAttempt(data: $data, retryEnabled: $retryEnabled, retryState: $existingRetryState);
		}

		return $this->startFreshOccurrence(schedule: $schedule, data: $data, now: $now, retryEnabled: $retryEnabled);
	}//end beginOccurrence()

	/**
	 * The RETRY ATTEMPT branch of beginOccurrence(): do not re-advance nextRun/
	 * repeat — only mark running and remember whether the once/finite-repeat
	 * disable that was deferred on the occurrence's first attempt still applies
	 * once this attempt resolves.
	 *
	 * @param array<string,mixed> $data The schedule payload.
	 * @param bool $retryEnabled Always true (caller-checked).
	 * @param array{attempt:int,nextAttemptAt:string} $retryState The open retry state.
	 *
	 * @return array{data:array<string,mixed>, attemptNumber:int, deferDisable:bool, limitReached:bool, retryEnabled:bool}
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 */
	private function startRetryAttempt(array $data, bool $retryEnabled, array $retryState): array {
		$isOnce = ((string)($data['kind'] ?? '') === 'once');
		$repeat = $this->normaliseRepeat(repeat: ($data['repeat'] ?? []));
		$limitReached = ($repeat['times'] > 0 && $repeat['completed'] >= $repeat['times']);

		$data['lastStatus'] = 'running';
		$data['lastError'] = null;

		return [
			'data' => $data,
			'attemptNumber' => ($retryState['attempt'] + 1),
			'deferDisable' => ($isOnce === true || $limitReached === true),
			'limitReached' => $limitReached,
			'retryEnabled' => $retryEnabled,
		];

	}//end beginRetryAttempt()

	/**
	 * The FRESH OCCURRENCE branch of beginOccurrence() — the unchanged commit-
	 * before-run advance (nextRun/repeat), deferring the once/finite-repeat
	 * auto-disable when this schedule opted into retry (agent-schedule "Pause a
	 * schedule" invariant is unaffected — only THIS occurrence's disable waits; a
	 * user-disabled schedule never re-enters findDueSchedules()).
	 *
	 * @param ObjectEntity $schedule The schedule object to fire.
	 * @param array<string,mixed> $data The schedule payload.
	 * @param DateTimeImmutable $now The current UTC moment.
	 * @param bool $retryEnabled Whether this schedule opted into retry.
	 *
	 * @return array{data:array<string,mixed>, attemptNumber:int, deferDisable:bool, limitReached:bool, retryEnabled:bool}
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-dead-letter-state-after-retries-are-exhausted-with-manual-re-run-mvp
	 */
	private function startFreshOccurrence(ObjectEntity $schedule, array $data, DateTimeImmutable $now, bool $retryEnabled): array {
		$kind = (string)($data['kind'] ?? '');
		$isOnce = ($kind === 'once');
		$owner = (string)($schedule->getOwner() ?? '');

		$repeat = $this->normaliseRepeat(repeat: ($data['repeat'] ?? []));
		$repeat['completed'] += 1;
		$limitReached = ($repeat['times'] > 0 && $repeat['completed'] >= $repeat['times']);
		$deferDisable = ($retryEnabled === true && ($isOnce === true || $limitReached === true));

		$nextRun = $this->computeNextRun(kind: $kind, data: $data, owner: $owner, now: $now);
		$data['nextRun'] = $nextRun?->format('c');
		$data['lastStatus'] = 'running';
		$data['lastError'] = null;
		$data['repeat'] = $repeat;
		if (($isOnce === true || $limitReached === true) && $deferDisable === false) {
			$data['enabled'] = false;
		}

		return [
			'data' => $data,
			'attemptNumber' => 1,
			'deferDisable' => $deferDisable,
			'limitReached' => $limitReached,
			'retryEnabled' => $retryEnabled,
		];

	}//end beginFreshOccurrence()

	/**
	 * Finalise a successful agent turn onto the advanced $data.
	 *
	 * A delivery problem is NEVER fatal: the run stays 'ok' and any delivery
	 * warning is persisted to lastDeliveryError (cleared to null on a clean
	 * delivery). Run-reliability: a success — whether the first attempt or a
	 * later retry — clears any open retry sequence, resets the consecutive-
	 * dead-letter streak, and applies the once/finite-repeat disable if it was
	 * deferred while the retry sequence was open.
	 *
	 * @param array<string,mixed> $data The advanced schedule payload.
	 * @param DeliveryResult $delivery The delivery outcome.
	 * @param bool $deferDisable Whether the once/finite-repeat disable is pending.
	 *
	 * @return array<string,mixed> The finalised schedule payload.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-consecutive-dead-letter-circuit-breaker-auto-pauses-a-schedule-mvp
	 */
	private function applySuccessOutcome(array $data, DeliveryResult $delivery, bool $deferDisable): array {
		$data['lastStatus'] = 'ok';
		$data['lastError'] = null;
		$data['lastDeliveryError'] = $delivery->getWarning();
		$data['retryState'] = null;
		$data['consecutiveDeadLetters'] = 0;
		if ($deferDisable === true) {
			$data['enabled'] = false;
		}

		return $data;
	}//end applySuccessOutcome()

	/**
	 * Finalise a failed agent turn onto the advanced $data: unchanged `error` when
	 * retry is disabled, or the run-reliability retry/dead-letter/circuit-breaker
	 * branches when it is enabled.
	 *
	 * @param ObjectEntity $schedule The schedule that failed.
	 * @param FailedAttempt $attempt A failed agent turn and the retry settings it is judged against.
	 *
	 * @return array<string,mixed> The finalised schedule payload.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-dead-letter-state-after-retries-are-exhausted-with-manual-re-run-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-consecutive-dead-letter-circuit-breaker-auto-pauses-a-schedule-mvp
	 */
	private function applyFailureOutcome(ObjectEntity $schedule, FailedAttempt $attempt): array {
		$data = $attempt->data;
		$retryEnabled = $attempt->retryEnabled;
		$attemptNumber = $attempt->attemptNumber;
		$deferDisable = $attempt->deferDisable;
		$now = $attempt->now;
		$error = $attempt->error;
		if ($retryEnabled === false) {
			// Unchanged pre-run-reliability behavior.
			$data['lastStatus'] = 'error';
			$data['lastError'] = $error->getMessage();
			return $data;
		}

		$maxAttempts = $this->clampInt(value: ($data['retryMaxAttempts'] ?? 3), min: 1, max: 10);
		if ($attemptNumber < $maxAttempts) {
			return $this->scheduleRetry(data: $data, attemptNumber: $attemptNumber, now: $now, error: $error);
		}

		return $this->markDeadLetter(schedule: $schedule, data: $data, deferDisable: $deferDisable, error: $error);
	}//end applyFailureOutcome()

	/**
	 * Schedule the next retry attempt with exponential backoff
	 * (`backoffBase * 2^(attempt-1)`), keeping the occurrence `retry_pending`.
	 *
	 * @param array<string,mixed> $data The advanced schedule payload.
	 * @param int $attemptNumber The attempt number that just failed.
	 * @param DateTimeImmutable $now The current UTC moment.
	 * @param Throwable $error The captured agent-turn failure.
	 *
	 * @return array<string,mixed> The schedule payload with a pending retryState.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 */
	private function scheduleRetry(array $data, int $attemptNumber, DateTimeImmutable $now, Throwable $error): array {
		$backoffBase = max(1, (int)($data['retryBackoffBaseSeconds'] ?? 60));
		$delaySeconds = $backoffBase * (1 << max(0, $attemptNumber - 1));

		$data['lastStatus'] = 'retry_pending';
		$data['lastError'] = $error->getMessage();
		$data['retryState'] = [
			'attempt' => $attemptNumber,
			'nextAttemptAt' => $now->add(new DateInterval('PT' . $delaySeconds . 'S'))->format('c'),
		];

		return $data;
	}//end scheduleRetry()

	/**
	 * Mark the occurrence dead-letter once its retry budget is exhausted: clears
	 * retryState, applies the deferred once/finite-repeat disable, increments
	 * consecutiveDeadLetters, alerts the owner, and — once the circuit-breaker
	 * threshold is reached — auto-pauses the schedule with a distinct alert.
	 *
	 * @param ObjectEntity $schedule The schedule being dead-lettered.
	 * @param array<string,mixed> $data The advanced schedule payload.
	 * @param bool $deferDisable Whether the once/finite-repeat disable is pending.
	 * @param Throwable $error The captured agent-turn failure.
	 *
	 * @return array<string,mixed> The schedule payload marked dead_letter (or paused_circuit_breaker).
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-dead-letter-state-after-retries-are-exhausted-with-manual-re-run-mvp
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-consecutive-dead-letter-circuit-breaker-auto-pauses-a-schedule-mvp
	 */
	private function markDeadLetter(ObjectEntity $schedule, array $data, bool $deferDisable, Throwable $error): array {
		$data['lastStatus'] = 'dead_letter';
		$data['lastError'] = $error->getMessage();
		$data['retryState'] = null;
		if ($deferDisable === true) {
			$data['enabled'] = false;
		}

		$deadLetterStreak = ((int)($data['consecutiveDeadLetters'] ?? 0)) + 1;
		$data['consecutiveDeadLetters'] = $deadLetterStreak;

		$this->safeDeliverFailureAlert(schedule: $schedule, reason: $error->getMessage());

		$threshold = $this->clampInt(value: ($data['circuitBreakerThreshold'] ?? 3), min: 1, max: PHP_INT_MAX);
		if ($deadLetterStreak >= $threshold) {
			$data['enabled'] = false;
			$data['lastStatus'] = 'paused_circuit_breaker';
			$this->safeDeliverCircuitBreakerAlert(schedule: $schedule);
		}

		return $data;
	}//end markDeadLetter()

	/**
	 * Tell the schedule owner a run is done, when they switched that on
	 * (personal-preferences). Never throws.
	 *
	 * @param ObjectEntity        $schedule  The schedule that ran.
	 * @param array<string,mixed> $data      The schedule payload after the run.
	 * @param bool                $succeeded Whether the run succeeded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/personal-preferences/spec.md#requirement-the-voorkeuren-section-offers-the-drawn-preferences-req-pref-002
	 */
	private function notifyRunDone(ObjectEntity $schedule, array $data, bool $succeeded): void {
		if ($this->runDoneNotifier === null) {
			return;
		}

		$this->runDoneNotifier->notifyScheduledRun(
			userId: (string)($schedule->getOwner() ?? ''),
			agentName: $this->agentNameOf(agentId: (string)($data['agentId'] ?? ''), fallback: (string)($data['name'] ?? '')),
			scheduleUuid: (string)$schedule->getUuid(),
			succeeded: $succeeded,
			channel: (string)($data['deliver'] ?? 'none')
		);
	}//end notifyRunDone()

	/**
	 * An agent's name for a notification, or the fallback when it cannot be read.
	 *
	 * @param string $agentId  The agent uuid.
	 * @param string $fallback The name to use instead (the schedule's name).
	 *
	 * @return string
	 *
	 * @spec openspec/specs/personal-preferences/spec.md#requirement-the-voorkeuren-section-offers-the-drawn-preferences-req-pref-002
	 */
	private function agentNameOf(string $agentId, string $fallback): string {
		if ($agentId === '') {
			return $fallback;
		}

		try {
			$name = (string)($this->agentMapper->findByUuid($agentId)->getName() ?? '');
		} catch (Throwable) {
			$name = '';
		}

		if ($name === '') {
			return $fallback;
		}

		return $name;
	}//end agentNameOf()

	/**
	 * Write the explicit per-run AuditTrail entry via OpenRegister (run-audit-log).
	 *
	 * REDACTION-BEFORE-PERSIST (ADR-004): the output/error summary is masked by
	 * RedactionService BEFORE it is placed in the immutable, hash-chained audit
	 * context — the trail is append-only, so a secret written once cannot be
	 * removed. The entry inherits the impersonated owner as `user` and the
	 * Schedule's `organisation`, and joins OpenRegister's verify() hash chain.
	 *
	 * Non-fatal by contract: any failure here is logged and swallowed so auditing
	 * never fails the run (the dispatcher's own ObjectService saves already leave
	 * auto-audit traces regardless).
	 *
	 * @param ObjectEntity $schedule The schedule that ran.
	 * @param RunAuditRecord $record What one per-run audit entry records.
	 *
	 * @return void The write is fire-and-forget: no caller consumes an entry
	 *              UUID, and a failed write is never fatal — see below.
	 *
	 * @spec openspec/changes/archive/2026-09-06-run-audit-log/tasks.md#2-per-run-audit-write
	 * @spec openspec/changes/archive/2026-09-06-run-audit-log/tasks.md#2-per-run-audit-write
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-run-history-surfaces-retry-attempts-and-dead-letter-circuit-breaker-outcomes-mvp
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-every-run-and-tool-call-is-audited-mvp
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Dry-run preview (run-replay-and-dry-run)
	 *   is a cross-cutting mode threaded through the run/audit path as a flag by design.
	 */
	private function writeRunAudit(ObjectEntity $schedule, RunAuditRecord $record): void {
		$data = $record->data;
		$summary = $record->summary;
		$startedAt = $record->startedAt;
		$attempt = $record->attempt;
		$dryRun = $record->dryRun;
		$replayOf = $record->replayOf;
		$promptOverride = $record->promptOverride;
		try {
			$endedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
			$agentId = (string)($data['agentId'] ?? '');

			$context = [
				'status' => (string)($data['lastStatus'] ?? 'unknown'),
				'agentId' => $agentId,
				'startedAt' => $startedAt->format('c'),
				'endedAt' => $endedAt->format('c'),
				'durationMs' => (((int)$endedAt->format('U') - (int)$startedAt->format('U')) * 1000),
				// Per-run LLM token/latency usage from OpenRegister's ChatService (run-analytics).
				'usage' => $this->lastRunUsage,
				// The identity that actually ran the turn — the schedule owner, unless
				// Agent.actingUser overrode it (agent-capability-profile).
				'runAsUser' => $this->lastRunAsUser,
				// Sub-agent-delegation: this run's own fresh run identifier (empty on
				// the legacy ChatService path, which never pushes a DelegationContext
				// frame) — lets a future delegation-tree view correlate a top-level
				// run with any delegated sub-runs whose `parentRunId` references it.
				'runId' => $this->lastRunId,
				// REDACTION-BEFORE-PERSIST: mask secrets/PII before the append-only write.
				'summary' => $this->redactionService->redact($summary),
				// Run-reliability: the attempt number within this occurrence's retry
				// sequence (1 = first attempt), so run history can show each retry.
				'attempt' => $attempt,
				// Run-trace-observability: the run's ordered step timeline (empty for a
				// gate-skip — no agent turn ran) and whether it includes any tool-type
				// step (only ever true on the in-app Engine path; never fabricated).
				'steps' => $this->lastRunSteps,
				'toolStepsAvailable' => $this->stepsIncludeToolCall(steps: $this->lastRunSteps),
				// Models-no-training-guarantee: which provider saw this run, where it
				// runs and what it declared about training, as it stood at run time.
				'providerDisclosure' => $this->lastRunDisclosure,
				// Models-several-models-per-turn: every attempt of the turn at a provider, in order.
				'providerAttempts' => $this->lastRunProviderAttempts,
				// Models-several-models-per-turn: the reference models' answers of an
				// ensemble turn, kept on the run and never shown in the chat; redacted
				// before the append-only write like the summary.
				'referenceAnswers' => $this->redactedReferenceAnswers(),
				// Skill-evals: the skill uuids the run-loop seam actually exposed to
				// this run's context — persisted for EVERY run (not just evals) so
				// skill-learnings can later attribute run outcomes to skills.
				'skillsUsed' => $this->lastRunSkillsUsed,
				// Skill-self-improvement, agent-versioning and the agent's pinned build
				// (tools-agent-workspace-and-installed-tools): the versions as they stood
				// when the run STARTED (skillVersions, agentVersion, buildId).
				...$this->runAuditWriter->versionPins(agentId: $agentId, skillUuids: $this->lastRunSkillsUsed, startedAt: $startedAt),
				// Run-replay-and-dry-run: the exact prompt text used for THIS run,
				// persisted so a later replay is unaffected by any subsequent edit to
				// the schedule's own `prompt` field — recorded for every run (real,
				// dry-run, or replay), not only previews.
				'prompt' => ($promptOverride ?? (string)($data['prompt'] ?? '')),
				// Run-replay-and-dry-run: a dry-run/replay preview is ALWAYS clearly
				// marked so it can never be mistaken for a real run in run history or
				// counted in AnalyticsService's status/success-rate breakdown.
				'dryRun' => $dryRun,
				'replayOf' => $replayOf,
			];

			$this->persistRunAudit(schedule: $schedule, context: $context, agentId: $agentId);

			// Skill-learnings: AFTER the run record is written, enqueue the post-run
			// capture job for a REAL run that actually exposed skills. Never for a
			// dry-run/replay preview (no learnings from a preview), never for a
			// gate-skip or legacy-path run (both have an empty skillsUsed), and never
			// fatal — the enqueue helper is try/catch wrapped.
			if ($dryRun === false && $this->lastRunSkillsUsed !== [] && $this->lastRunId !== '') {
				$this->enqueueLearningsCapture(schedule: $schedule, agentId: $agentId);
			}
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not write run audit for schedule %s: %s',
					(string)$schedule->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
		}//end try

	}//end writeRunAudit()

	/**
	 * Stamp the retention this run was promised, then write the audit entry.
	 *
	 * Split out of writeRunAudit() to bring it under the method-length gate. It
	 * is also the whole of the "persist" half: everything above it assembles the
	 * context, and everything here writes it.
	 *
	 * What is kept, and for how long, is written ONTO the entry rather than
	 * referenced, so changing the instance default later cannot shorten or
	 * extend what this run was promised. A retention nobody set is a retention
	 * of forever, so the policy always resolves to a number.
	 *
	 * @param ObjectEntity $schedule The schedule this run belongs to.
	 * @param array<string, mixed> $context The assembled run context.
	 * @param string $agentId The agent that ran, for the feature lookup.
	 *
	 * @return void
	 *
	 * @spec exclude extracted verbatim from writeRunAudit(); covered by its tests
	 */
	private function persistRunAudit(ObjectEntity $schedule, array $context, string $agentId): void {
		$this->runAuditWriter->persist(
			schedule: $schedule,
			context: $context,
			featureSlug: fn (): ?string => $this->aiFeatureForAgent(agentId: $agentId)
		);
	}//end persistRunAudit()

	/**
	 * Enqueue the post-run learnings capture QueuedJob for the just-audited run
	 * (skill-learnings): `IJobList::add()` with the run's identity, schedule/agent
	 * scope, and the `skillsUsed` recorded by the injection seam — capture executes
	 * in a later background-job pass, never inline in the run.
	 *
	 * Non-fatal by hard contract: an enqueue failure is logged and swallowed — it can
	 * never fail, delay, or alter the run or its recorded outcome.
	 *
	 * @param ObjectEntity $schedule The schedule the run belongs to.
	 * @param string $agentId The run's agent uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-failure-isolated-from-the-run
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-the-engine-records-which-skills-were-exercised-in-a-run
	 */
	private function enqueueLearningsCapture(ObjectEntity $schedule, string $agentId): void {
		try {
			$this->jobList->add(
				SkillLearningsCaptureJob::class,
				[
					'runId' => $this->lastRunId,
					'scheduleUuid' => (string)$schedule->getUuid(),
					'agentId' => $agentId,
					'skillIds' => $this->lastRunSkillsUsed,
					'organisation' => (string)($schedule->getOrganisation() ?? ''),
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not enqueue learnings capture for run %s (schedule %s): %s',
					$this->lastRunId,
					(string)$schedule->getUuid(),
					$e->getMessage()
				),
				['exception' => $e]
			);
		}//end try

	}//end enqueueLearningsCapture()

	/**
	 * The last run's reference answers with secrets and personal data masked.
	 *
	 * @return array<int, array{provider: string, model: string, text: string}>
	 *
	 * @spec openspec/specs/model-ensemble/spec.md#requirement-reference-models-answer-without-tools-and-the-agents-own-model-merges-req-mens-002
	 */
	private function redactedReferenceAnswers(): array {
		return array_map(
			fn (array $answer): array => [
				'provider' => $answer['provider'],
				'model' => $answer['model'],
				'text' => $this->redactionService->redact($answer['text']),
			],
			$this->lastRunReferenceAnswers
		);
	}//end redactedReferenceAnswers()

	/**
	 * Whether a step timeline includes any `tool`-type step.
	 *
	 * Run-trace-observability: `toolStepsAvailable` lets a reader distinguish "no
	 * tools were called this run" (in-app Engine path, empty steps of type tool)
	 * from "tool-level detail unavailable on this run's execution path" (default
	 * OpenRegister `ChatService` path, which never produces a tool-type step at
	 * all) — see proposal.md Risk 2.
	 *
	 * @param array<int, array<string, mixed>> $steps The step timeline.
	 *
	 * @return bool True when at least one step has `type === 'tool'`.
	 *
	 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-3-scheduleservice-captures-steps-and-includes-them-in-the-run-audit-write
	 */
	private function stepsIncludeToolCall(array $steps): bool {
		return (new CoarseStepTimeline())->includesToolCall(steps: $steps);
	}//end stepsIncludeToolCall()

	/**
	 * The coarse context/history/llm steps of a turn on the ChatService path
	 * (see CoarseStepTimeline::fromTimings()).
	 *
	 * @param array<string, mixed> $timings The `timings` bucket, or malformed/absent.
	 * @param DateTimeImmutable $anchorEnd The moment the agent-turn call returned.
	 *
	 * @return array<int, array<string, mixed>> The coarse steps, oldest leg first, `seq` 0..n-1.
	 *
	 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-3-scheduleservice-captures-steps-and-includes-them-in-the-run-audit-write
	 */
	private function buildCoarseStepsFromTimings(array $timings, DateTimeImmutable $anchorEnd): array {
		return (new CoarseStepTimeline())->fromTimings(timings: $timings, anchorEnd: $anchorEnd);
	}//end buildCoarseStepsFromTimings()

	/**
	 * Compute the next run time for a schedule, anchored to the owner's timezone.
	 *
	 * Cron uses dragonmantank/cron-expression; interval adds `intervalMinutes`;
	 * once returns null (one-shots do not recur). The owner's configured timezone is
	 * used, falling back to the instance default timezone when the owner has none.
	 *
	 * @param string $kind Schedule kind: once|interval|cron.
	 * @param array<string,mixed> $data The schedule payload.
	 * @param string $owner The owner UID (for timezone resolution).
	 * @param DateTimeImmutable $now The current UTC moment.
	 *
	 * @return DateTimeImmutable|null The next run (UTC), or null for one-shots.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/specs/agent-schedule/spec.md#REQ-SPCOV-003
	 * @spec openspec/specs/agent-schedule/spec.md#REQ-SPCOV-004
	 */
	private function computeNextRun(string $kind, array $data, string $owner, DateTimeImmutable $now): ?DateTimeImmutable {
		$timezone = $this->resolveTimezone(owner: $owner);

		if ($kind === 'cron') {
			$cronExpr = (string)($data['cronExpr'] ?? '');
			if ($cronExpr === '') {
				return null;
			}

			$cron = new CronExpression($cronExpr);
			$next = $cron->getNextRunDate(
				currentTime: $now->setTimezone($timezone),
				nth: 0,
				allowCurrentDate: false,
				timeZone: $timezone->getName()
			);

			return DateTimeImmutable::createFromMutable($next)->setTimezone(new DateTimeZone('UTC'));
		}

		if ($kind === 'interval') {
			$minutes = (int)($data['intervalMinutes'] ?? 0);
			if ($minutes <= 0) {
				return null;
			}

			return $now->add(new DateInterval('PT' . $minutes . 'M'));
		}

		// Once: one-shot, does not recur.
		return null;
	}//end computeNextRun()

	/**
	 * Invoke the OpenRegister agent as the given owner and return its output.
	 *
	 * Impersonates the owner (IUserSession/IUserManager, mirroring OpenConnector's
	 * JobService), then dispatches through the SAME feature-flagged engine branch a
	 * scheduled tick uses (OpenRegister ChatService by default, or the in-app Engine
	 * facade when `hermiq`.`engine.enabled` is on — see isEngineEnabled()/
	 * runAgentViaEngine()). The prior session user is always restored so identity
	 * never bleeds across runs.
	 *
	 * PUBLIC (not just ScheduleService-internal): FlowAgentRunService calls this
	 * directly so a flow-triggered agent run (OpenRegister's AgentRunRequestedEvent,
	 * ADR-041) goes through the identical dispatch path a scheduled run does —
	 * SPECTR-NEXTCLOUD-PLAN.md §5.2 point 2 ("the same ScheduleService/Engine path
	 * scheduled runs use"). `$owner` is the schedule owner for a scheduled run, or
	 * the agent's own `owner` (acting user) for a flow-triggered run.
	 *
	 * @param string $owner The uid to impersonate for this run.
	 * @param string $agentId The bound agent UUID.
	 * @param string $prompt The prompt to run.
	 * @param string $organisation The run's organisation (schedule/agent/flow-subject
	 *                             organisation — '' resolves the org-less instance
	 *                             default), used ONLY to resolve the effective
	 *                             GuardrailPolicy (agent-guardrails): the input
	 *                             filter on the legacy ChatService branch (the one
	 *                             path Engine::processMessage() never sees), and the
	 *                             defense-in-depth output filter applied to BOTH
	 *                             branches' result before it reaches this method's
	 *                             single return point.
	 * @param bool $dryRun Whether this run is a dry-run preview
	 *                     (run-replay-and-dry-run):
	 *                     side-effecting tool calls are
	 *                     neutralised instead of actually
	 *                     invoked. Requires the in-app Engine
	 *                     path (`hermiq.engine.enabled=true`)
	 *                     — throws `EngineRequiredException`
	 *                     otherwise, since dry-run's entire
	 *                     mechanism depends on
	 *                     `FacadeToolInvoker`, which only
	 *                     exists on that path. False (every
	 *                     pre-existing caller) is byte-for-byte
	 *                     unchanged behavior.
	 * @param bool $forceOwner Sub-agent-delegation: when true, skip
	 *                         `resolveActingUser()` entirely and
	 *                         impersonate `$owner` verbatim, even
	 *                         when the target Agent has its own
	 *                         `actingUser` set — the ONLY way a
	 *                         delegated sub-run's attribution
	 *                         cannot be laundered from the parent's
	 *                         already-resolved identity to a
	 *                         different one. `DelegationService` is
	 *                         the ONLY caller that ever passes
	 *                         `true`; every pre-existing caller
	 *                         (scheduled tick, Run-now,
	 *                         `FlowAgentRunService`,
	 *                         `WebhookAgentRunService`) omits it
	 *                         and is byte-for-byte unaffected.
	 * @param ObjectEntity|null $anchor Sub-agent-delegation: the object this run's
	 *                                  (and any of ITS OWN delegated sub-runs')
	 *                                  `AuditTrail` entry rolls up to for
	 *                                  `BudgetService`'s existing usage
	 *                                  aggregation — the schedule for a
	 *                                  scheduled run, the triggering object for a
	 *                                  flow-triggered run, the Agent object for a
	 *                                  webhook-triggered run, or null (every
	 *                                  pre-existing caller before this change)
	 *                                  when delegation is not in play. Threaded
	 *                                  onto the `DelegationContext` frame
	 *                                  `runAgentViaEngine()` pushes, so a NESTED
	 *                                  delegate call inherits the SAME anchor
	 *                                  however deep the tree goes.
	 * @param array|null $skillSetOverride Per-run effective-skill-set override
	 *                                     (skill uuids) for the run-loop
	 *                                     skill-exposure seam (skill-evals): a
	 *                                     paired eval half varies exactly this
	 *                                     set, IN MEMORY ONLY — the agent's
	 *                                     stored `skillInstalls` and the skills'
	 *                                     `installedOn` are never written. Null
	 *                                     (every non-eval caller) exposes the
	 *                                     agent's stored installs.
	 * @param array<string, mixed> $startValues The schedule's start field values
	 *                                          (agents-instruction-variables), filtered
	 *                                          like the prompt and stored on the run's
	 *                                          session; a field without one uses its default.
	 * @param string|null $continueSessionUuid A standing goal's session: the run continues
	 *                                         it instead of opening a new one (agents-standing-goal).
	 *
	 * @return string The agent's response text (already output-filtered).
	 *
	 * @throws RuntimeException When the owner or agent cannot be resolved.
	 * @throws EngineRequiredException When `$dryRun` is true and the in-app engine
	 *                                 feature flag is off (run-replay-and-dry-run).
	 * @throws GuardrailBlockedException When the effective GuardrailPolicy's input
	 *                                   filter refuses the prompt (legacy branch only —
	 *                                   the Engine branch throws this internally,
	 *                                   inside `runAgentViaEngine()`/`Engine::processMessage()`).
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 * @spec openspec/changes/archive/2026-09-06-flow-agent-listener/tasks.md#2-flowagentrunservice-governed-dispatch
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-4-wire-input-output-filters-into-scheduleservice-runagentasowner
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-and-replay-require-the-in-app-agent-engine
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegated-runs-inherit-the-parent-s-acting-user-attribution
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)   `$dryRun`/`$forceOwner` are
	 *   genuine two-mode authorisation inputs (preview vs. real; parent-forced vs.
	 *   self-resolved identity), not a responsibility split — mirrors this class's
	 *   existing `$bypassApprovalGate`/`$dryRun` precedent elsewhere.
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Every parameter after $prompt is an
	 *   optional named mode with a default; agents-standing-goal's $continueSessionUuid
	 *   made it ten. Callers name only what they use.
	 */
	public function runAgentAsOwner(
		string $owner,
		string $agentId,
		string $prompt,
		string $organisation = '',
		bool $dryRun = false,
		bool $forceOwner = false,
		?ObjectEntity $anchor = null,
		?array $skillSetOverride = null,
		array $startValues = [],
		?string $continueSessionUuid = null,
	): string {
		$this->refuseADryRunWithoutTheEngine(dryRun: $dryRun);

		$this->resetRunState(owner: $owner);

		$this->refuseASwitchedOffAgent(agentId: $agentId);

		// Agent-guardrails: resolve the effective GuardrailPolicy ONCE for this run.
		$guardrailPolicy = $this->guardrailPolicyService->effectivePolicyFor(organisation: $organisation);

		// Agent-capability-profile / sub-agent-delegation: who the turn runs as.
		$impersonateAs = $this->impersonationTarget(owner: $owner, agentId: $agentId, forceOwner: $forceOwner);

		$this->lastRunAsUser = $impersonateAs;

		$user = $this->userManager->get($impersonateAs);
		if ($user === null) {
			throw new RuntimeException("Run-as user '{$impersonateAs}' does not exist");
		}

		$priorUser = $this->userSession->getUser();
		$this->userSession->setUser($user);

		try {
			// Agent-engine-port pivot (task 6.2): flag ON runs the in-app Engine, flag OFF
			// the legacy ChatService path; both inside this impersonation. The output
			// filter is re-applied here too (design.md Decision 7) — idempotent.
			if ($this->isEngineEnabled() === true) {
				$output = $this->runAgentViaEngine(
					request: new EngineRunRequest(
						owner: $impersonateAs,
						agentId: $agentId,
						prompt: $prompt,
						dryRun: $dryRun,
						anchor: $anchor,
						skillSetOverride: $skillSetOverride,
						startValues: $this->filterStartValues(policy: $guardrailPolicy, values: $startValues),
						continueSessionUuid: $continueSessionUuid
					)
				);
				return $this->applyOutputGuardrail(policy: $guardrailPolicy, output: $output);
			}

			return $this->runViaLegacyChat(owner: $owner, agentId: $agentId, prompt: $prompt, guardrailPolicy: $guardrailPolicy);
		} finally {
			// Restore the pre-impersonation identity (OpenConnector #1006 pattern).
			$this->userSession->setUser($priorUser);
		}//end try

	}//end runAgentAsOwner()

	/**
	 * The identity a run impersonates.
	 *
	 * Agent-capability-profile: on the engine-enabled path only, an Agent may name
	 * an actingUser to impersonate instead of the schedule owner. Resolved BEFORE
	 * impersonation so the whole turn (conversation + messages + tool writes) runs
	 * as that identity; falls back to $owner (silently, logged) when it is UNSET.
	 * A DECLARED one that does not resolve refuses the run instead — see
	 * resolveActingUser().
	 * Sub-agent-delegation: `$forceOwner` skips this resolution entirely — `$owner`
	 * (the parent's already-impersonated acting uid) is used verbatim, so a target
	 * agent's own `actingUser` can never launder attribution via delegation.
	 *
	 * @param string $owner      The run's owner.
	 * @param string $agentId    The agent uuid.
	 * @param bool   $forceOwner Whether the owner is used verbatim.
	 *
	 * @return string The uid to impersonate.
	 *
	 * @throws Throwable When a declared acting user does not resolve; the audit
	 *                   identity is blanked first.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegated-runs-inherit-the-parent-s-acting-user-attribution
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Mirrors runAgentAsOwner()'s `$forceOwner` mode.
	 */
	private function impersonationTarget(string $owner, string $agentId, bool $forceOwner): string {
		if ($forceOwner === true || $this->isEngineEnabled() === false) {
			return $owner;
		}

		// 🔴 A REFUSAL MUST NOT LEAVE THE OWNER IN THE AUDIT RECORD.
		//
		// `lastRunAsUser` was pre-seeded with $owner (and again by the
		// runNow/dispatch callers), and `writeRunAudit()` publishes it as
		// "the identity that actually ran the turn". Letting the throw escape
		// with that value intact writes the exact substitution this refusal
		// exists to prevent: the run is attributed to the schedule owner in
		// the append-only trail while never having run as anybody at all.
		// Refusing in the control flow and conceding in the record is not a
		// refusal.
		//
		// Blanked rather than set to the unresolvable uid: nobody ran this
		// turn, and naming the ghost would read as "the turn ran as them".
		try {
			return $this->resolveActingUser(agentId: $agentId, fallbackOwner: $owner);
		} catch (Throwable $e) {
			$this->lastRunAsUser = '';
			throw $e;
		}

	}//end impersonationTarget()

	/**
	 * Reset the per-run usage, steps, disclosure, identity, run id and exposed
	 * skill set, so a failed run never records the previous run's.
	 *
	 * @param string $owner The run's owner, the identity until resolved further.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function resetRunState(string $owner): void {
		$this->lastRunUsage = [];
		$this->lastRunSteps = [];
		$this->lastRunDisclosure = null;
		$this->lastRunProviderAttempts = [];
		$this->lastRunReferenceAnswers = [];
		$this->lastRunAsUser = $owner;
		$this->lastRunId = '';
		$this->lastRunSkillsUsed = [];

	}//end resetRunState()

	/**
	 * Run-replay-and-dry-run: dry-run's tool-call interception depends entirely on
	 * the in-app Engine/FacadeToolInvoker path — fail fast, clearly, and BEFORE any
	 * impersonation/LLM call, rather than silently running for real.
	 *
	 * @param bool $dryRun Whether the run is a dry run.
	 *
	 * @return void
	 *
	 * @throws EngineRequiredException When a dry run is asked without the engine.
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-and-replay-require-the-in-app-agent-engine
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Mirrors runAgentAsOwner()'s `$dryRun` mode.
	 */
	private function refuseADryRunWithoutTheEngine(bool $dryRun): void {
		if ($dryRun === true && $this->isEngineEnabled() === false) {
			throw new EngineRequiredException();
		}

	}//end refuseADryRunWithoutTheEngine()

	/**
	 * Agents-switch-off-and-stop: the shared entry of schedules, run now, webhooks,
	 * flows and delegation refuses a switched-off agent before impersonating anyone.
	 *
	 * @param string $agentId The agent uuid.
	 *
	 * @return void
	 *
	 * @throws AgentSwitchedOffException When the agent is switched off.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function refuseASwitchedOffAgent(string $agentId): void {
		if ($this->agentIsSwitchedOff(agentId: $agentId) === true) {
			throw new AgentSwitchedOffException();
		}

	}//end refuseASwitchedOffAgent()

	/**
	 * Insert the conversation a scheduled legacy-chat run writes into.
	 *
	 * @param string $owner   The run's owner.
	 * @param string $agentId The agent uuid.
	 *
	 * @return Conversation The stored conversation.
	 *
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-4-wire-input-output-filters-into-scheduleservice-runagentasowner
	 */
	private function insertScheduledRunConversation(string $owner, string $agentId): Conversation {
		$agent        = $this->agentMapper->findByUuid($agentId);
		$conversation = new Conversation();
		$conversation->setUserId($owner);
		$conversation->setOwner($owner);
		$conversation->setAgentId($agent->getId());
		$conversation->setTitle('Hermiq scheduled run');

		return $this->conversationMapper->insert($conversation);
	}//end insertScheduledRunConversation()

	/**
	 * Run the turn on the legacy (flag-off) OpenRegister ChatService path, inside
	 * the caller's impersonation.
	 *
	 * @param string               $owner           The run's owner.
	 * @param string               $agentId         The agent uuid.
	 * @param string               $prompt          The prompt.
	 * @param array<string, mixed> $guardrailPolicy The run's effective GuardrailPolicy.
	 *
	 * @return string The output, after the output guardrail.
	 *
	 * @throws GuardrailBlockedException When the input filter refuses the prompt.
	 *
	 * @spec openspec/changes/archive/2026-07-13-agent-guardrails/tasks.md#task-4-wire-input-output-filters-into-scheduleservice-runagentasowner
	 */
	private function runViaLegacyChat(string $owner, string $agentId, string $prompt, array $guardrailPolicy): string {
		// Agent-guardrails: the input filter's ONLY seam on this legacy
		// ChatService branch — Engine::processMessage() is never invoked here,
		// so nothing else would ever filter this prompt. A `block` match throws
		// BEFORE the legacy ChatService call, so no conversation/message is ever
		// created for this attempt; a `redact` match replaces $prompt so the
		// masked text is what the agent actually receives.
		$inputFilter = $this->guardrailPolicyService->filterInput(policy: $guardrailPolicy, text: $prompt);
		if ($this->guardrailActed(filter: $inputFilter, originalText: $prompt) === true) {
			$this->appendGuardrailStep(name: 'Input filter', filter: $inputFilter);
		}

		if ($inputFilter['blocked'] === true) {
			throw new GuardrailBlockedException(reason: (string)$inputFilter['reason']);
		}

		$prompt = (string)$inputFilter['text'];

		$conversation = $this->insertScheduledRunConversation(owner: $owner, agentId: $agentId);

		$result = $this->chatService->processMessage(
			request: new ChatMessageRequest(
				conversationId: (int)$conversation->getId(),
				userId: $owner,
				userMessage: $prompt
			)
		);

		// Capture the LLM token/latency usage OpenRegister now reports, so writeRunAudit
		// records it for run-analytics (run-cost recording). Empty when unavailable.
		$usage = ($result['usage'] ?? []);
		if (is_array($usage) === true) {
			$this->lastRunUsage = $usage;
		}

		// Run-trace-observability: Hermiq does not instrument OR's internal tool
		// loop on this path, so only coarse context/history/llm steps are ever
		// captured here — derived from the `timings` bucket the call already
		// returns (never a fabricated duration when a leg is absent/malformed).
		$timings = ($result['timings'] ?? []);
		if (is_array($timings) === true) {
			$this->lastRunSteps = $this->buildCoarseStepsFromTimings(
				timings: $timings,
				anchorEnd: new DateTimeImmutable('now', new DateTimeZone('UTC'))
			);
		}

		$output = (string)($result['message'] ?? '');
		return $this->applyOutputGuardrail(policy: $guardrailPolicy, output: $output);

	}//end runViaLegacyChat()

	/**
	 * The just-completed `runAgentAsOwner()` call's own fresh run identifier
	 * (sub-agent-delegation) — empty when the call ran on the legacy
	 * (flag-off) ChatService path, which never generates one. Read by
	 * `DelegationService` immediately after it calls `runAgentAsOwner()`, so
	 * it can carry this run's `runId` onto its OWN `AuditTrail` write's
	 * `parentRunId` for the delegation tree it may itself go on to spawn, and
	 * as the `runId` of the delegated sub-run's own audit entry.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-traceable-as-one-auditable-tree
	 */
	public function getLastRunId(): string {
		return $this->lastRunId;
	}//end getLastRunId()

	/**
	 * The just-completed `runAgentAsOwner()` call's own captured token/latency
	 * usage (agent-evals) — the SAME data `writeRunAudit()` already records
	 * internally as `context['usage']`, exposed so a caller outside
	 * ScheduleService (`EvalRunService`) can read what a case's turn actually
	 * cost without duplicating capture logic. Empty when usage was unavailable
	 * (e.g. the legacy ChatService path returned no `usage` bucket) or when no
	 * run has completed yet on this instance.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-07-14-agent-evals/tasks.md#task-2-scheduleservice-run-usage-run-steps-getters
	 */
	public function getLastRunUsage(): array {
		return $this->lastRunUsage;
	}//end getLastRunUsage()

	/**
	 * The just-completed `runAgentAsOwner()` call's own exposed skill set
	 * (skill-evals run-loop seam) — the uuids `ContextAssembler::
	 * assembleSkillsForRun()` actually injected into the run context, exposed
	 * so `EvalRunService` can record which skills each half of a paired run
	 * saw without duplicating capture logic. Empty on the legacy (flag-off)
	 * ChatService path, which exposes no skills, or when no run has completed
	 * yet on this instance.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/agent-evals/spec.md#requirement-the-engine-run-loop-exposes-the-effective-skill-set-to-a-run
	 */
	public function getLastRunSkillsUsed(): array {
		return $this->lastRunSkillsUsed;
	}//end getLastRunSkillsUsed()

	/**
	 * The just-completed `runAgentAsOwner()` call's own captured step timeline
	 * (agent-evals) — the SAME data `writeRunAudit()` already records internally
	 * as `context['steps']`, exposed so a caller outside ScheduleService
	 * (`EvalRunService`) can read a case's step-by-step trace without
	 * duplicating capture logic. Empty when no run has completed yet on this
	 * instance, or the completed run produced no steps (a gate-skip).
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/archive/2026-07-14-agent-evals/tasks.md#task-2-scheduleservice-run-usage-run-steps-getters
	 */
	public function getLastRunSteps(): array {
		return $this->lastRunSteps;
	}//end getLastRunSteps()

	/**
	 * Apply the effective GuardrailPolicy's output filter at this method's
	 * single return point — the ONE seam every caller (`runDue()` before
	 * `DeliveryService::deliver()`; `FlowAgentRunService`/`WebhookAgentRunService`
	 * before their own persistence writes) reads before delivery/persistence
	 * (design.md Decision 7). Never throws: a `block` match replaces `$output`
	 * with the withheld-response placeholder so the turn always completes.
	 *
	 * @param array<string,mixed> $policy The effective GuardrailPolicy.
	 * @param string $output The raw agent output.
	 *
	 * @return string The filtered (possibly placeholder) output.
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-output-is-filtered-before-persistence-and-before-delivery
	 */
	private function applyOutputGuardrail(array $policy, string $output): string {
		$filtered = $this->guardrailPolicyService->filterOutput(policy: $policy, text: $output);
		if ($this->guardrailActed(filter: $filtered, originalText: $output) === true) {
			$this->appendGuardrailStep(name: 'Output filter', filter: $filtered);
		}

		return (string)$filtered['text'];
	}//end applyOutputGuardrail()

	/**
	 * Whether a `filterInput()`/`filterOutput()` result represents an actual
	 * guardrail ACTION (a block, or a redaction that changed the text) versus a
	 * no-op pass-through — mirrors `Engine::guardrailActed()`. Only an action is
	 * worth a `run-history`-visible trace step (spec: "record every input
	 * block, output block/redaction... as a trace step"); a fully-open policy
	 * (the default, no `GuardrailPolicy` configured) must leave the step
	 * timeline byte-for-byte identical to before this change.
	 *
	 * @param array{text:string,blocked:bool,reason:?string} $filter The filter result.
	 * @param string $originalText The pre-filter text.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-every-guardrail-action-is-visible-in-run-history
	 */
	private function guardrailActed(array $filter, string $originalText): bool {
		if ($filter['blocked'] === true) {
			return true;
		}

		return ((string)$filter['text']) !== $originalText;
	}//end guardrailActed()

	/**
	 * Append a `guardrail` step onto `$this->lastRunSteps` (run-trace-observability),
	 * so a filter block/redaction on the ScheduleService-owned legacy/defense-in-depth
	 * seams is visible in run history exactly like the in-app Engine's own
	 * RunTraceCollector steps — no new logging or audit mechanism. Only called
	 * when `guardrailActed()` is true — see that method's docblock.
	 *
	 * @param string $name A human-readable step name
	 *                     ("Input filter"|"Output
	 *                     filter").
	 * @param array{text:string,blocked:bool,reason:?string} $filter The filter result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-guardrails/spec.md#requirement-every-guardrail-action-is-visible-in-run-history
	 */
	private function appendGuardrailStep(string $name, array $filter): void {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$outcome = 'redacted';
		if ($filter['blocked'] === true) {
			$outcome = 'blocked';
		}

		$this->lastRunSteps[] = [
			'seq' => count($this->lastRunSteps),
			'type' => 'guardrail',
			'name' => $name,
			'startedAt' => $now->format('c'),
			'endedAt' => $now->format('c'),
			'durationMs' => 0,
			'outcome' => $outcome,
		];

	}//end appendGuardrailStep()

	/**
	 * Whether the in-app agent engine feature flag (`hermiq`.`engine.enabled`)
	 * is on. Reads 'false' when unset; new installs get it on through the
	 * EnableEngineOnInstall repair step, existing installs keep their stored value.
	 *
	 * @return bool True when the in-app Engine must be used.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 */
	private function isEngineEnabled(): bool {
		return $this->appConfig->getValueString(AppIdentity::APP_ID, self::ENGINE_FLAG_KEY, 'false') === 'true';
	}//end isEngineEnabled()

	/**
	 * Resolve the identity to impersonate for an agent turn: the Agent's
	 * `actingUser` when set and valid, otherwise the schedule owner.
	 *
	 * Reads the hermiq-register `agent` object system-wide (`_rbac`/`_multitenancy`
	 * off — mirrors `findDueSchedules()`/`TenantKillSwitch::engagedOrganisations()`: no user is
	 * impersonated yet at this point in the call chain). A missing agent, a read
	 * failure, an unset `actingUser`, or an `actingUser` that does not resolve to an
	 * existing, ENABLED NC user all fail open to `$fallbackOwner` (logged at
	 * `warning` for the invalid-override cases) — a misconfigured profile field must
	 * never brick a schedule (agent-capability-profile).
	 *
	 * @param string $agentId The bound agent UUID (hermiq register `agent` object).
	 * @param string $fallbackOwner The schedule owner UID to fall back to.
	 *
	 * @return string The resolved run-as user id.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-capability-profile/tasks.md#3-scheduleservice-actinguser-impersonation
	 */
	private function resolveActingUser(string $agentId, string $fallbackOwner): string {
		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq could not resolve actingUser for agent %s: %s', $agentId, $e->getMessage()),
				['exception' => $e]
			);
			return $fallbackOwner;
		}

		if ($agent === null) {
			return $fallbackOwner;
		}

		$actingUser = (string)($agent->getObject()['actingUser'] ?? '');
		if (trim($actingUser) === '') {
			return $fallbackOwner;
		}

		$candidate = $this->userManager->get($actingUser);
		if ($candidate === null || $candidate->isEnabled() === false) {
			// 🔴 REFUSE. Do not fall back to the schedule owner here.
			//
			// The two absent cases are not the same thing. An agent that declares
			// NO actingUser has expressed no preference, so the schedule's own
			// identity applies and the fallback above is right. An agent that
			// DECLARES one which no longer resolves is a different situation: an
			// author stated an identity, and quietly substituting a different one
			// runs the turn as somebody the author did not choose — with that
			// person's rights, attributed to them in the audit trail.
			//
			// That is the shape ADR-099 exists to remove: a default-valued read
			// turning missing data into wrong behaviour rather than into an error.
			// Disabling the account is also how a departure is normally
			// processed, so the likeliest trigger for this branch is precisely
			// the case where running as the owner instead is least acceptable.
			throw new RuntimeException(
				sprintf(
					'Hermiq agent %s declares actingUser "%s", which is not an existing, active user. '
					. 'The run is refused rather than executed as the schedule owner — an author who named '
					. 'an identity did not consent to a different one being substituted.',
					$agentId,
					$actingUser
				)
			);
		}

		return $actingUser;
	}//end resolveActingUser()

	/**
	 * Run the agent turn through the in-app Engine against hermiq-register
	 * objects (feature-flag ON path of runAgentAsOwner()).
	 *
	 * Resolves the agent as a hermiq-register `agent` object via ObjectService
	 * (NOT AgentMapper — with the flag on no OR chat table is touched), creates
	 * a `conversation` object bound to it, and calls Engine::processMessage().
	 * The per-run `usage` capture into $this->lastRunUsage is identical to the
	 * flag-off path so run-analytics never loses cost data (spec scenario:
	 * usage shape must survive). Callers hold the impersonation (schedule owner,
	 * or the Agent's `actingUser` when set/valid — agent-capability-profile).
	 *
	 * @param EngineRunRequest $request One agent turn the scheduler hands to the Engine.
	 *
	 * @return string The agent's response text.
	 *
	 * @throws RuntimeException When the agent cannot be resolved in the hermiq register.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 * @spec openspec/changes/archive/2026-09-06-agent-capability-profile/tasks.md#3-scheduleservice-actinguser-impersonation
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-depth-and-fan-out-are-bounded
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)   Dry-run preview (run-replay-and-dry-run)
	 *   is a cross-cutting mode threaded onto Engine::processMessage() as a flag by design.
	 * @SuppressWarnings(PHPMD.ExcessiveMethodLength) One linear Engine turn — resolve agent,
	 *   create the conversation, push the delegation frame, run, capture usage/trace/
	 *   skillsUsed; splitting would scatter the try/finally frame-pop + dry-run cleanup.
	 */
	private function runAgentViaEngine(EngineRunRequest $request): string {
		$owner = $request->owner;
		$agentId = $request->agentId;
		$prompt = $request->prompt;
		$dryRun = $request->dryRun;
		$anchor = $request->anchor;
		$skillSetOverride = $request->skillSetOverride;
		$agent = $this->objectService->find(
			id: $agentId,
			options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA)
		);
		if ($agent === null) {
			throw new RuntimeException("Agent '{$agentId}' does not exist in the hermiq register");
		}

		$conversation = $this->runConversation(request: $request, agent: $agent);

		// Remember which conversation this run produced so a Talk-room delivery
		// can bind it and become repliable. A dry run's scratch conversation is
		// deleted at the end of the run, so it is deliberately never bound.
		// A dry run's scratch conversation is deleted at the end of the run, so
		// it is deliberately never bound to a room.
		$this->lastRunConversationUuid = $this->bindableConversationUuid(conversation: $conversation, dryRun: $dryRun);

		// Run-trace-observability: the in-app Engine path is the ONLY path Hermiq
		// instruments fine-grained tool-call steps on (agent-engine-port ownership
		// boundary) — thread a fresh collector through the SAME call chain
		// StreamYieldChannel already uses.
		$trace = new RunTraceCollector();

		// Sub-agent-delegation: push THIS run's own frame — for EVERY Engine-path
		// call, top-level or delegated — before Engine::processMessage() runs, so
		// a mid-turn hermiq.delegateAgent call sees this run's true depth/ancestry/
		// fan-out/anchor. Popped in the finally below regardless of outcome, so a
		// thrown exception never leaves a stale frame for a later, unrelated run.
		$runId = $this->generateRunId();
		$this->delegationContext->push(
			runId: $runId,
			agentId: $agentId,
			organisation: (string)($agent->getOrganisation() ?? ''),
			anchor: $anchor
		);
		$this->lastRunId = $runId;

		try {
			$result = $this->engine->processMessage(
				conversationId: (string)$conversation->getUuid(),
				userId: $owner,
				userMessage: $prompt,
				trace: $trace,
				dryRun: $dryRun,
				skillSetOverride: $skillSetOverride
			);

			return $this->captureRunResult(result: $result, trace: $trace);
		} finally {
			// Sub-agent-delegation: pop THIS run's frame — always, so
			// DelegationContext::current() reverts to the CALLING run's frame (or
			// null, for a top-level run) the instant this turn ends, never leaking
			// into an unrelated later run in the same process.
			$this->delegationContext->pop();

			// Run-replay-and-dry-run: a preview leaves no persisted transcript/memory
			// behind, whether the turn succeeded or failed — only the `dryRun: true`
			// run-history entry itself survives.
			if ($dryRun === true) {
				$this->deleteScratchConversation(conversationUuid: (string)$conversation->getUuid());
			}
		}//end try

	}//end runAgentViaEngine()

	/**
	 * The conversation an Engine run writes into: the continued session, or a fresh one.
	 *
	 * @param EngineRunRequest $request One agent turn the scheduler hands to the Engine.
	 * @param ObjectEntity     $agent   The resolved agent object.
	 *
	 * @return ObjectEntity The conversation object.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 */
	private function runConversation(EngineRunRequest $request, ObjectEntity $agent): ObjectEntity {
		$title = 'Hermiq scheduled run';
		if ($request->dryRun === true) {
			$title = 'Hermiq dry-run preview';
		}

		return $this->continuedSession(sessionUuid: (string)$request->continueSessionUuid, owner: $request->owner, dryRun: $request->dryRun)
			?? $this->objectService->saveObject(
				object: $this->runSession(title: $title, owner: $request->owner, agent: $agent, startValues: $request->startValues),
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA))
			);

	}//end runConversation()

	/**
	 * Record an Engine turn's usage, skills, trace and question on the run, and return its answer.
	 *
	 * @param array<string, mixed> $result The Engine::processMessage() envelope.
	 * @param RunTraceCollector    $trace  The collector this run threaded through the turn.
	 *
	 * @return string The agent's response text.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#6-feature-flag-the-engine-and-pivot-scheduleservice
	 */
	private function captureRunResult(array $result, RunTraceCollector $trace): string {
		// Capture the LLM token/latency usage identically to the flag-off path, so
		// writeRunAudit records it for run-analytics (run-cost recording). The
		// defensive shape checks mirror the flag-off path so a future engine
		// return-shape change can never silently break run-cost recording (hence
		// the phpstan ignores on the shape-narrowed reads).
		// @phpstan-ignore-next-line -- deliberate defensive fallback, see above.
		$usage = ($result['usage'] ?? []);
		if (is_array($usage) === true) {
			$this->lastRunUsage = $usage;
		}

		// Skill-evals: which skill uuids the seam actually exposed to this run's
		// context — recorded on the run's audit entry for ALL runs (skillsUsed).
		// @phpstan-ignore-next-line -- deliberate defensive fallback, see above.
		$skillsUsed = ($result['skillsUsed'] ?? []);
		if (is_array($skillsUsed) === true) {
			$this->lastRunSkillsUsed = array_values(
				array_filter($skillsUsed, static fn ($uuid): bool => is_string($uuid) === true && $uuid !== '')
			);
		}

		// Prefer the collector's own record (this call owns it end-to-end); fall
		// back to the envelope's `steps` key (identical content, per Engine's
		// contract) only if a future engine swap ever stops accepting `$trace`.
		$this->lastRunSteps = $trace->toArray();
		$this->lastRunDisclosure = $trace->providerRecord()->disclosure();
		// Oversight-ask-and-hold: the question this run asked, for the reviewer.
		$this->lastRunQuestion = $trace->question();
		$this->lastRunProviderAttempts = $trace->providerRecord()->attempts();
		$this->lastRunReferenceAnswers = $trace->providerRecord()->referenceAnswers();
		if ($this->lastRunSteps === []) {
			// @phpstan-ignore-next-line -- deliberate defensive fallback, see above.
			$envelopeSteps = ($result['steps'] ?? []);
			if (is_array($envelopeSteps) === true) {
				$this->lastRunSteps = $envelopeSteps;
			}
		}

		// @phpstan-ignore-next-line -- deliberate defensive fallback, see above.
		return (string)($result['message'] ?? '');

	}//end captureRunResult()

	/**
	 * Delete a dry-run's scratch `Conversation` and every `Message` bound to it
	 * (run-replay-and-dry-run). Non-fatal by contract — a cleanup failure is
	 * logged, never allowed to break the run's own return value; the ONLY
	 * durable artifact of a dry-run is meant to be its `dryRun: true`
	 * run-history entry, but a cleanup failure must not turn into a run failure.
	 *
	 * @param string $conversationUuid The scratch Conversation object's UUID.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	private function deleteScratchConversation(string $conversationUuid): void {
		try {
			$messages = $this->objectService
				->setRegister(self::REGISTER_SLUG)
				->setSchema(self::MESSAGE_SCHEMA)
				->findAll(
					config: ['filters' => ['sessionId' => $conversationUuid]],
					_rbac: false,
					_multitenancy: false
				);

			foreach ($messages as $message) {
				if (($message instanceof ObjectEntity) === false) {
					continue;
				}

				$this->objectService->deleteObject(
					new ObjectDeletion(
						uuid: (string)$message->getUuid(),
						target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::MESSAGE_SCHEMA)
					),
					_rbac: false,
					_multitenancy: false
				);
			}

			$this->objectService->deleteObject(
				new ObjectDeletion(
					uuid: $conversationUuid,
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::CONVERSATION_SCHEMA)
				),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf(
					'Hermiq could not clean up dry-run scratch conversation %s: %s',
					$conversationUuid,
					$e->getMessage()
				),
				['exception' => $e]
			);
		}//end try

	}//end deleteScratchConversation()

	/**
	 * Generate a random UUID v4 (sub-agent-delegation) for a fresh run's own
	 * `runId` — pure PHP, no Symfony/Ramsey uuid dependency exists in Hermiq's
	 * own composer.json, matching `MemoryService::generateEntryId()`/
	 * `WebhookTriggerController::generateCorrelationId()`.
	 *
	 * @return string The generated UUID v4.
	 *
	 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-traceable-as-one-auditable-tree
	 */
	private function generateRunId(): string {
		$data = random_bytes(16);
		$data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
		$data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
	}//end generateRunId()

	/**
	 * Delivery seam — delegates to the real DeliveryService (talk-delivery).
	 *
	 * Replaces the former logging-only no-op. DeliveryService performs the actual
	 * Talk/notification delivery and NEVER throws for a delivery problem: it returns a
	 * DeliveryResult carrying any warning to persist as lastDeliveryError, so a failed
	 * delivery can never fail the run.
	 *
	 * @param string $channel Delivery channel: talk|notification|none.
	 * @param string $output The agent output to deliver.
	 * @param ObjectEntity $schedule The schedule the output belongs to.
	 *
	 * @return DeliveryResult The delivery outcome (warning ⇒ lastDeliveryError).
	 *
	 * @spec openspec/changes/archive/2026-09-06-talk-delivery/tasks.md#3-wire-into-the-dispatcher
	 */
	private function deliver(string $channel, string $output, ObjectEntity $schedule): DeliveryResult {
		$conversationUuid = null;
		if ($this->lastRunConversationUuid !== '') {
			$conversationUuid = $this->lastRunConversationUuid;
		}

		// Oversight-ask-and-hold: a run that asked a question, or whose output is
		// held, delivers nothing; the reviewer answers or releases it.
		$held = $this->holdInsteadOfDelivering(channel: $channel, output: $output, schedule: $schedule, conversationUuid: $conversationUuid);
		if ($held !== null) {
			return $held;
		}

		return $this->deliveryService->deliver(
			channel: $channel,
			output: $output,
			schedule: $schedule,
			conversationUuid: $conversationUuid
		);

	}//end deliver()

	/**
	 * Turn a run's question or held output into a pending Approval instead of a delivery.
	 *
	 * Fails closed: when the Approval cannot be created, nothing is delivered and
	 * the warning is recorded as the delivery error.
	 *
	 * @param string $channel The delivery channel.
	 * @param string $output The run's output.
	 * @param ObjectEntity $schedule The schedule.
	 * @param string|null $conversationUuid The run's conversation.
	 *
	 * @return DeliveryResult|null The no-delivery outcome, or null to deliver as usual.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-a-question-in-an-unattended-run-goes-to-the-reviewer-and-the-run-continues-with-the-answer-req-askhold-002
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 *
	 * @SuppressWarnings(PHPMD.ElseExpression) the two branches build one value from two sources; an early
	 * return would duplicate what follows.
	 */
	private function holdInsteadOfDelivering(string $channel, string $output, ObjectEntity $schedule, ?string $conversationUuid): ?DeliveryResult {
		$question = $this->lastRunQuestion;
		if ($question === null && $this->holdsOutput(channel: $channel, output: $output, schedule: $schedule->getObject()) === false) {
			return null;
		}

		try {
			if ($question !== null) {
				$this->approvalService->ensurePendingQuestion(schedule: $schedule, question: $question, runId: $this->lastRunId);
			} else {
				$this->approvalService->ensurePendingDraft(schedule: $schedule, channel: $channel, output: $output, conversationUuid: $conversationUuid);
			}
		} catch (Throwable $e) {
			return $this->holdFailed(schedule: $schedule, error: $e);
		}

		return new DeliveryResult(delivered: false, channel: 'none', fellBack: false, warning: null);
	}//end holdInsteadOfDelivering()

	/**
	 * Whether a run's output is held for review: a real output on a real channel,
	 * with `holdOutput` on for the schedule or its agent.
	 *
	 * @param string $channel The delivery channel.
	 * @param string $output The run's output.
	 * @param array<string, mixed> $schedule The schedule's data.
	 *
	 * @return bool True when the output is held.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) OutputHold is a pure check over the schedule and agent; it holds
	 * no state to inject.
	 */
	private function holdsOutput(string $channel, string $output, array $schedule): bool {
		if ($channel === 'none' || trim($output) === '') {
			return false;
		}

		return OutputHold::holds(schedule: $schedule, agent: $this->agentData(agentId: (string)($schedule['agentId'] ?? ''))) === true;
	}//end holdsOutput()

	/**
	 * The fail-closed outcome when output could not be held: log it, deliver nothing.
	 *
	 * @param ObjectEntity $schedule The schedule.
	 * @param Throwable $error Why holding failed.
	 *
	 * @return DeliveryResult The no-delivery outcome with its warning.
	 *
	 * @spec openspec/specs/human-approval-gate/spec.md#requirement-written-output-can-be-held-until-a-reviewer-releases-it-req-askhold-003
	 */
	private function holdFailed(ObjectEntity $schedule, Throwable $error): DeliveryResult {
		$this->logger->warning(
			sprintf('Hermiq could not hold the output of schedule %s for review: %s', (string)$schedule->getUuid(), $error->getMessage()),
			['exception' => $error]
		);

		return new DeliveryResult(
			delivered: false,
			channel: 'none',
			fellBack: false,
			warning: 'The output could not be held for review, so nothing was sent.'
		);
	}//end holdFailed()

	/**
	 * An agent's data, or null when it cannot be read.
	 *
	 * @param string $agentId The agent UUID.
	 *
	 * @return array<string, mixed>|null The agent's data.
	 */
	private function agentData(string $agentId): ?array {
		if ($agentId === '') {
			return null;
		}

		try {
			$agent = $this->objectService->find(
				id: $agentId,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AGENT_SCHEMA),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		if (($agent instanceof ObjectEntity) === false) {
			return null;
		}

		return $agent->getObject();
	}//end agentData()

	/**
	 * The conversation uuid a Talk-room delivery may bind to, or empty.
	 *
	 * @param ObjectEntity $conversation The conversation this run produced.
	 * @param bool $dryRun Whether this run is a dry-run preview.
	 *
	 * @return string The uuid, or '' when the conversation must not be bound.
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#requirement-talk-delivery-binds-the-delivered-for-conversation-to-the-room
	 */
	private function bindableConversationUuid(ObjectEntity $conversation, bool $dryRun): string {
		if ($dryRun === true) {
			return '';
		}

		return (string)$conversation->getUuid();
	}//end bindableConversationUuid()

	/**
	 * Append a `delivery` step onto `$this->lastRunSteps` (run-trace-observability),
	 * timed around the `deliver()` call that just resolved.
	 *
	 * Outcome is `error` exactly when `DeliveryResult::getWarning()` is non-null —
	 * a deliberate no-op delivery (channel `none`/empty output) carries no warning
	 * and is recorded as `ok`, matching `applySuccessOutcome()`'s existing
	 * "no warning ⇒ no `lastDeliveryError`" contract.
	 *
	 * @param DateTimeImmutable $startedAt The moment the `deliver()` call began.
	 * @param DeliveryResult $delivery The delivery outcome.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-12-run-trace-observability/tasks.md#task-3-scheduleservice-captures-steps-and-includes-them-in-the-run-audit-write
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-the-delivery-trace-step-reflects-the-channel-actually-used-mvp
	 */
	private function appendDeliveryStep(DateTimeImmutable $startedAt, DeliveryResult $delivery): void {
		$endedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$outcome = 'ok';
		if ($delivery->getWarning() !== null) {
			$outcome = 'error';
		}

		$this->lastRunSteps[] = [
			'seq' => count($this->lastRunSteps),
			'type' => 'delivery',
			'name' => $this->deliveryStepName(channel: $delivery->getChannel()),
			'startedAt' => $startedAt->format('c'),
			'endedAt' => $endedAt->format('c'),
			// Whole-second precision, mirroring writeRunAudit()'s own durationMs.
			'durationMs' => (((int)$endedAt->format('U') - (int)$startedAt->format('U')) * 1000),
			'outcome' => $outcome,
		];

	}//end appendDeliveryStep()

	/**
	 * Map a `DeliveryResult::getChannel()` value to the `delivery` trace step's
	 * human-readable `name` (delivery-channels: generalises the former
	 * hard-coded `'Talk delivery'` literal — the step's `type` stays `delivery`
	 * in every case, unaffected by this change).
	 *
	 * @param string $channel The channel actually used (talk|notification|email|webhook|none|unknown).
	 *
	 * @return string The trace step's display name.
	 *
	 * @spec openspec/specs/run-audit-log/spec.md#requirement-the-delivery-trace-step-reflects-the-channel-actually-used-mvp
	 */
	private function deliveryStepName(string $channel): string {
		return match ($channel) {
			'talk' => 'Talk delivery',
			'notification' => 'Notification delivery',
			'email' => 'Email delivery',
			'webhook' => 'Webhook delivery',
			'none' => 'No delivery',
			default => 'No delivery',
		};

	}//end deliveryStepName()

	/**
	 * Owner failure-alert seam (run-reliability) — delegates to DeliveryService,
	 * defensively wrapped so a delivery-layer surprise can NEVER escape into the
	 * dispatch tick (DeliveryService already promises never to throw; this is
	 * defense-in-depth, mirroring the try/catch already around the budget
	 * soft-threshold check in dispatch()).
	 *
	 * @param ObjectEntity $schedule The dead-lettered schedule.
	 * @param string $reason The failure reason (the last agent-turn error).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#requirement-deliver-a-failure-alert-to-the-schedule-owner-mvp
	 */
	private function safeDeliverFailureAlert(ObjectEntity $schedule, string $reason): void {
		try {
			$this->deliveryService->deliverFailureAlert(schedule: $schedule, reason: $reason);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq dead-letter alert failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}

	}//end safeDeliverFailureAlert()

	/**
	 * Circuit-breaker auto-pause alert seam (run-reliability) — see
	 * safeDeliverFailureAlert() for the defensive-wrapping rationale.
	 *
	 * @param ObjectEntity $schedule The auto-paused schedule.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-delivery/spec.md#requirement-deliver-a-failure-alert-to-the-schedule-owner-mvp
	 */
	private function safeDeliverCircuitBreakerAlert(ObjectEntity $schedule): void {
		try {
			$this->deliveryService->deliverCircuitBreakerAlert(schedule: $schedule);
		} catch (Throwable $e) {
			$this->logger->warning(
				sprintf('Hermiq circuit-breaker alert failed for %s: %s', (string)$schedule->getUuid(), $e->getMessage()),
				['exception' => $e]
			);
		}

	}//end safeDeliverCircuitBreakerAlert()

	/**
	 * Last-resort failure recorder for exceptions that escape dispatch()'s own
	 * try/catch (e.g. a failure during the commit-before-run write itself).
	 *
	 * The agent-turn failure is handled inside dispatch() on the post-commit $data,
	 * so this path should essentially never fire. When it does, it MUST NOT revert
	 * the committed run-state: it re-fetches the FRESH object (which already carries
	 * any advanced nextRun / disabled one-shot / bumped repeat that a prior persist
	 * committed) and overwrites only `lastStatus`/`lastError` — it never operates on
	 * the stale pre-commit in-memory entity (BUG 4). If the object cannot be
	 * re-fetched, it logs and skips rather than clobbering with stale data.
	 * Best-effort: a persistence failure here is logged, not re-thrown.
	 *
	 * @param ObjectEntity $schedule The schedule that failed.
	 * @param Throwable $error The captured failure.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function recordFailure(ObjectEntity $schedule, Throwable $error): void {
		$this->logger->warning(
			sprintf('Hermiq schedule %s failed: %s', (string)$schedule->getUuid(), $error->getMessage()),
			['exception' => $error]
		);

		try {
			$uuid = (string)$schedule->getUuid();
			$fresh = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
				_rbac: false,
				_multitenancy: false
			);

			if ($fresh === null) {
				// Do not clobber committed run-state with a stale pre-commit copy.
				$this->logger->error(
					sprintf('Hermiq could not re-fetch schedule %s to record failure; skipping.', $uuid)
				);
				return;
			}

			$data = $fresh->getObject();
			$data['lastStatus'] = 'error';
			$data['lastError'] = $error->getMessage();
			$this->persist(schedule: $fresh, data: self::withoutPending(data: $data));
		} catch (Throwable $e) {
			$this->logger->error(
				'Hermiq could not record schedule failure: ' . $e->getMessage(),
				['exception' => $e]
			);
		}//end try

	}//end recordFailure()

	/**
	 * Persist a schedule payload through OpenRegister's single write-path.
	 *
	 * Every date-time field is re-normalised to ISO-8601 (`format('c')`) first, so
	 * a full-object save always passes the schema's `date-time` format — OR's
	 * getObject() hands date-times back as `Y-m-d H:i:s` (space, no `T`), which the
	 * schema rejects. Applied here so ALL callers (success + failure) are covered.
	 *
	 * @param ObjectEntity $schedule The schedule being updated.
	 * @param array<string,mixed> $data The new object payload.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function persist(ObjectEntity $schedule, array $data): void {
		$this->objectService->saveObject(
			object: $this->sanitizeForSave(data: $data),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG),
				uuid: (string)$schedule->getUuid()
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end persist()

	/**
	 * Repair OpenRegister read-modify-write round-trip artifacts before a save
	 * (see ScheduleRecordNormaliser::sanitizeForSave()).
	 *
	 * @param array<string,mixed> $data The payload about to be saved.
	 *
	 * @return array<string,mixed> The sanitised payload.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function sanitizeForSave(array $data): array {
		return (new ScheduleRecordNormaliser())->sanitizeForSave(data: $data);
	}//end sanitizeForSave()

	/**
	 * Normalise a raw `retryState` value into a `{attempt:int, nextAttemptAt:string}`
	 * shape, or `null` when it is absent/invalid (run-reliability).
	 *
	 * @param mixed $raw The raw retryState value from the schedule payload.
	 *
	 * @return array{attempt:int, nextAttemptAt:string}|null The normalised state, or null.
	 *
	 * @spec openspec/specs/agent-schedule/spec.md#requirement-per-schedule-opt-in-bounded-retry-with-exponential-backoff-mvp
	 */
	private function normaliseRetryState(mixed $raw): ?array {
		return (new ScheduleRecordNormaliser())->normaliseRetryState(raw: $raw);
	}//end normaliseRetryState()

	/**
	 * Clamp an integer-ish value into an inclusive [min, max] range (run-reliability).
	 *
	 * @param mixed $value The raw value (schema already bounds it; this is defense-in-depth).
	 * @param int $min The inclusive lower bound.
	 * @param int $max The inclusive upper bound.
	 *
	 * @return int The clamped integer.
	 *
	 * @spec exclude Pure arithmetic helper; no independent behavioural spec.
	 */
	private function clampInt(mixed $value, int $min, int $max): int {
		$int = (int)$value;
		if ($int < $min) {
			return $min;
		}

		if ($int > $max) {
			return $max;
		}

		return $int;
	}//end clampInt()

	/**
	 * Delete a schedule that has reached its repeat limit.
	 *
	 * @param ObjectEntity $schedule The schedule to delete.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function deleteSchedule(ObjectEntity $schedule): void {
		$this->objectService->deleteObject(
			new ObjectDeletion(
				uuid: (string)$schedule->getUuid(),
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SCHEMA_SLUG)
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end deleteSchedule()

	/**
	 * Resolve the timezone to anchor next-run computation to.
	 *
	 * Uses the owner's configured Nextcloud timezone; falls back to the instance
	 * default timezone, and finally UTC, when the owner has none (decision locked).
	 *
	 * @param string $owner The owner UID.
	 *
	 * @return DateTimeZone The resolved timezone.
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function resolveTimezone(string $owner): DateTimeZone {
		$tz = '';
		if ($owner !== '') {
			$tz = (string)$this->config->getUserValue($owner, 'core', 'timezone', '');
		}

		if ($tz === '') {
			$tz = (string)$this->config->getSystemValueString('default_timezone', 'UTC');
		}

		try {
			return new DateTimeZone($tz);
		} catch (Throwable $e) {
			return new DateTimeZone('UTC');
		}

	}//end resolveTimezone()

	/**
	 * Normalise the `repeat` payload to a `{times:int, completed:int}` shape.
	 *
	 * @param mixed $repeat The raw repeat value from the schedule.
	 *
	 * @return array{times:int, completed:int}
	 *
	 * @spec openspec/changes/archive/2026-09-06-agent-schedule-dispatcher/tasks.md#3-scheduleservice-dispatch-logic
	 */
	private function normaliseRepeat(mixed $repeat): array {
		if (is_array($repeat) === false) {
			$repeat = [];
		}

		return [
			'times' => (int)($repeat['times'] ?? 0),
			'completed' => (int)($repeat['completed'] ?? 0),
		];

	}//end normaliseRepeat()

	/**
	 * Parse a stored ISO-8601 timestamp into a UTC DateTimeImmutable.
	 *
	 * @param string $value The stored timestamp (may be empty).
	 *
	 * @return DateTimeImmutable|null The parsed UTC moment, or null when unparseable.
	 */
	private function parseDate(string $value): ?DateTimeImmutable {
		return (new ScheduleRecordNormaliser())->parseDate(value: $value);
	}//end parseDate()
	/**
	 * The session a run creates: its title, owner and agent, plus the schedule's
	 * values for the start fields this agent declares (agents-instruction-variables).
	 * The engine reads them, or each field's default, per turn.
	 *
	 * @param string               $title       The session title.
	 * @param string               $owner       The run's acting user.
	 * @param ObjectEntity         $agent       The agent.
	 * @param array<string, mixed> $startValues The schedule's filtered start values.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-ask-for-fields-before-a-conversation-starts-req-agvar-002
	 */
	private function runSession(string $title, string $owner, ObjectEntity $agent, array $startValues): array {
		$session = [
			'title' => $title,
			'userId' => $owner,
			'agentId' => (string)$agent->getUuid(),
		];
		$fields = new StartFields();
		$answers = $fields->clean(fields: $fields->fieldsOf(agentData: $agent->getObject()), values: $startValues);
		if ($answers !== []) {
			$session['startValues'] = $answers;
		}

		return $session;
	}//end runSession()

	/**
	 * A schedule's start field values through the same input filter as its
	 * prompt (agents-instruction-variables): they reach the model inside the
	 * agent's instructions, so a blocked value stops the run and a redacted
	 * one is used redacted.
	 *
	 * @param array<string, mixed> $policy The effective guardrail policy.
	 * @param array<string, mixed> $values The schedule's start values.
	 *
	 * @return array<string, string>
	 *
	 * @throws GuardrailBlockedException When the filter blocks a value.
	 *
	 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-can-ask-for-fields-before-a-conversation-starts-req-agvar-002
	 */
	private function filterStartValues(array $policy, array $values): array {
		$filtered = [];
		foreach ($values as $key => $value) {
			if (is_scalar($value) === false || is_bool($value) === true) {
				continue;
			}

			$filter = $this->guardrailPolicyService->filterInput(policy: $policy, text: (string)$value);
			if ($filter['blocked'] === true) {
				throw new GuardrailBlockedException(reason: (string)$filter['reason']);
			}

			$filtered[(string)$key] = (string)$filter['text'];
		}

		return $filtered;
	}//end filterStartValues()
}//end class
