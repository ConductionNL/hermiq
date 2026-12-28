<?php

/**
 * Unit tests for ScheduleService's remaining failure and fallback edges.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\AiFeature\RunRetentionPolicy;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\EngineRequiredException;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\Run\OccurrenceClaim;
use OCA\Hermiq\Service\Run\RunConcurrencySettings;
use OCA\Hermiq\Service\RunDoneNotifier;
use OCA\Hermiq\Service\Schedule\RunAuditWriter;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Tests\Support\OwnerRunArgs;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Mcp\Db\ConversationMapper;
use OCA\OpenRegister\Mcp\Service\ChatService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * ScheduleService: the tick's never-fatal side steps, the worker's claim and limit
 * fallbacks, the lost-worker sweep, the offboarding lookup and the run-audit lookups.
 */
#[CoversClass(\OCA\Hermiq\Service\ScheduleService::class)]
#[UsesClass(\OCA\Hermiq\Service\Run\OccurrenceClaim::class)]
#[UsesClass(\OCA\Hermiq\Service\Run\RunConcurrencySettings::class)]
#[UsesClass(\OCA\Hermiq\Service\TenantKillSwitch::class)]
#[UsesClass(\OCA\Hermiq\Service\DepartmentSwitch::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentAvailability::class)]
#[UsesClass(\OCA\Hermiq\Service\RedactionService::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\AssignmentRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\CredentialRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\VendorKeyRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\FormBodyRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\PhoneRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\CoarseStepTimeline::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\RunAuditRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\DispatchOptions::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\FailedAttempt::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\GateSkip::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\ScheduleRecordNormaliser::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationContext::class)]
#[UsesClass(\OCA\Hermiq\Service\EngineRequiredException::class)]
#[UsesClass(\OCA\Hermiq\Service\ComparedRun::class)]
#[UsesClass(\OCA\Hermiq\Service\RunComparator::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\OwnerRunRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\ReplayPayload::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\RunAuditWriter::class)]
class ScheduleServiceTailCoverageTest extends TestCase {

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock approval service.
	 *
	 * @var ApprovalService&MockObject
	 */
	private ApprovalService $approvalService;

	/**
	 * Mock agent mapper.
	 *
	 * @var AgentMapper&MockObject
	 */
	private AgentMapper $agentMapper;

	/**
	 * The schema the object service was last pointed at.
	 *
	 * @var string
	 */
	private string $schema = '';

	/**
	 * The schedules the register holds, by uuid.
	 *
	 * @var array<string, ObjectEntity>
	 */
	private array $schedules = [];

	/**
	 * The agents the register holds, by uuid: an entity, null or a Throwable to throw.
	 *
	 * @var array<string, mixed>
	 */
	private array $agents = [];

	/**
	 * Whether a findAll filtered on lastStatus throws.
	 *
	 * @var bool
	 */
	private bool $statusQueryFails = false;

	/**
	 * After this many schedule finds, a schedule find answers null (-1: never).
	 *
	 * @var int
	 */
	private int $vanishAfter = -1;

	/**
	 * Schedule finds so far.
	 *
	 * @var int
	 */
	private int $scheduleFinds = 0;

	/**
	 * Whether saveObject throws.
	 *
	 * @var bool
	 */
	private bool $saveFails = false;

	/**
	 * Whether the engine flag is on.
	 *
	 * @var bool
	 */
	private bool $engineOn = false;

	/**
	 * Every save, as [uuid, data].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $saves = [];

	/**
	 * Every delete, by uuid.
	 *
	 * @var string[]
	 */
	private array $deletes = [];

	/**
	 * Every lock taken and released.
	 *
	 * @var string[]
	 */
	private array $locks = [];

	/**
	 * Every log line, as "level:message".
	 *
	 * @var string[]
	 */
	private array $logs = [];

	/**
	 * Every run audit context written.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $audits = [];

	/**
	 * Wire fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnCallback(function (string $schema): ObjectService {
			$this->schema = $schema;
			return $this->objectService;
		});
		$this->objectService->method('findAll')->willReturnCallback(function (array $config = []): array {
			$filters = (array)($config['filters'] ?? []);
			if ($this->schema !== 'schedule') {
				return [];
			}

			if ($this->statusQueryFails === true && isset($filters['lastStatus']) === true) {
				throw new RuntimeException('status query down');
			}

			// The `enabled` filter is left to the service, so it sees a disabled row too.
			unset($filters['enabled']);
			return array_values(array_filter(
				$this->schedules,
				static function (ObjectEntity $schedule) use ($filters): bool {
					foreach ($filters as $field => $value) {
						if (($schedule->getObject()[$field] ?? null) !== $value) {
							return false;
						}
					}

					return true;
				}
			));
		});
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ObjectFindOptions $options = new ObjectFindOptions()): ?ObjectEntity {
				if (array_key_exists($id, $this->agents) === true) {
					if ($this->agents[$id] instanceof Throwable) {
						throw $this->agents[$id];
					}

					return $this->agents[$id];
				}

				if (isset($this->schedules[$id]) === true) {
					$this->scheduleFinds++;
					if ($this->vanishAfter >= 0 && $this->scheduleFinds > $this->vanishAfter) {
						return null;
					}

					return $this->schedules[$id];
				}

				return null;
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				if ($this->saveFails === true) {
					throw new RuntimeException('register write down');
				}

				$this->saves[] = [(string)$options->uuid, $object];
				if (isset($this->schedules[(string)$options->uuid]) === true) {
					$this->schedules[(string)$options->uuid]->setObject($object);
				}

				return new ObjectEntity();
			}
		);
		$this->objectService->method('deleteObject')->willReturnCallback(function ($deletion): bool {
			$this->deletes[] = (string)$deletion->uuid;
			return true;
		});
		$this->objectService->method('lockObject')->willReturnCallback(function (LockRequest $request): array {
			$this->locks[] = 'lock:' . $request->identifier;
			return ['uuid' => $request->identifier];
		});
		$this->objectService->method('unlockObject')->willReturnCallback(function (UnlockRequest $request): bool {
			$this->locks[] = 'unlock:' . $request->identifier;
			return true;
		});

		$this->approvalService = $this->createMock(ApprovalService::class);
		$this->agentMapper     = $this->createMock(AgentMapper::class);
	}//end setUp()

	/**
	 * Build the service under test.
	 *
	 * @param bool $withClaim    Whether occurrences are claimed (parallel run workers).
	 * @param bool $withNotifier Whether the run-done notifier and retention policy are wired.
	 *
	 * @return ScheduleService
	 */
	private function service(bool $withClaim = true, bool $withNotifier = false): ScheduleService {
		$config    = $this->createMock(IConfig::class);
		$logger    = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning', 'error'] as $level) {
			$logger->method($level)->willReturnCallback(function (string $message) use ($level): void {
				$this->logs[] = $level . ':' . $message;
			});
		}

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = ''): string {
				if ($key === 'run_concurrency') {
					return '{"maxParallel":4,"maxParallelPerOrganisation":2}';
				}

				if ($key === 'engine.enabled') {
					return $this->engineOn ? 'true' : 'false';
				}

				return $default;
			}
		);
		$budget = $this->createMock(BudgetService::class);
		$budget->method('isBlocked')->willReturn(false);
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			function ($event): AuditTrail {
				$this->audits[] = $event->context;
				return new AuditTrail();
			}
		);

		$notifier  = null;
		$retention = null;
		if ($withNotifier === true) {
			$notifier  = $this->createMock(RunDoneNotifier::class);
			$retention = $this->createMock(RunRetentionPolicy::class);
			$retention->method('stamp')->willReturnCallback(
				static fn (array $context, ?string $featureSlug = null): array => $context + ['feature' => $featureSlug]
			);
		}

		return new ScheduleService(
			objectService: $this->objectService,
			agentMapper: $this->agentMapper,
			conversationMapper: $this->createMock(ConversationMapper::class),
			chatService: $this->createMock(ChatService::class),
			userSession: $this->createMock(IUserSession::class),
			userManager: $this->createMock(IUserManager::class),
			config: $config,
			logger: $logger,
			deliveryService: $this->createMock(DeliveryService::class),
			runAuditWriter: new RunAuditWriter(
				auditTrailMapper: $audit,
				agentVersionService: $this->createMock(AgentVersionService::class),
				skillVersionService: $this->createMock(SkillVersionService::class),
				retentionPolicy: $retention,
			),
			redactionService: new RedactionService($config),
			approvalService: $this->approvalService,
			appConfig: $appConfig,
			engine: $this->createMock(Engine::class),
			budgetService: $budget,
			guardrailPolicyService: $this->createMock(GuardrailPolicyService::class),
			delegationContext: new DelegationContext(),
			jobList: $this->createMock(IJobList::class),
			runDoneNotifier: $notifier,
			occurrenceClaim: ($withClaim === true) ? new OccurrenceClaim(objectService: $this->objectService, logger: $logger) : null,
			runConcurrency: ($withClaim === true) ? new RunConcurrencySettings(appConfig: $appConfig) : null,
		);
	}//end service()

	/**
	 * Put a schedule in the register.
	 *
	 * @param string               $uuid  The schedule.
	 * @param array<string, mixed> $data  Its data.
	 * @param string               $owner Its owner.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(string $uuid, array $data, string $owner = 'alice'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setOwner($owner);
		$entity->setOrganisation('tilburg');
		$entity->setObject($data + ['enabled' => true, 'prompt' => 'brief', 'kind' => 'interval', 'intervalMinutes' => 60]);
		$this->schedules[$uuid] = $entity;
		return $entity;
	}//end schedule()

	/**
	 * Whether a log line starting with the given level and containing the text was written.
	 *
	 * @param string $level The level.
	 * @param string $text  The text.
	 *
	 * @return bool
	 */
	private function logged(string $level, string $text): bool {
		foreach ($this->logs as $line) {
			if (str_starts_with($line, $level . ':') === true && str_contains($line, $text) === true) {
				return true;
			}
		}

		return false;
	}//end logged()

	/**
	 * The tick skips a disabled row, survives a failed sweep query and a failed question expiry.
	 *
	 * @return void
	 */
	public function testTheTickSurvivesAFailedSweepAndAFailedQuestionExpiry(): void {
		$this->schedule('sched-off', ['enabled' => false, 'nextRun' => '2000-01-01T00:00:00+00:00']);
		$this->statusQueryFails = true;
		$this->approvalService->expects($this->once())->method('expireUnansweredQuestions')
			->willThrowException(new RuntimeException('approvals down'));

		$this->service()->run();

		$this->assertSame([], $this->saves, 'a disabled schedule is not dispatched');
		$this->assertTrue($this->logged('warning', 'could not sweep for lost scheduled runs: status query down'));
		$this->assertTrue($this->logged('warning', 'could not expire unanswered questions: approvals down'));
	}//end testTheTickSurvivesAFailedSweepAndAFailedQuestionExpiry()

	/**
	 * A worker given no schedule uuid finds it gone.
	 *
	 * @return void
	 */
	public function testRunQueuedWithoutAUuidIsGone(): void {
		$this->assertSame('gone', $this->service()->runQueued(scheduleUuid: '  ', occurrenceKey: 'k'));
		$this->assertSame([], $this->locks);
	}//end testRunQueuedWithoutAUuidIsGone()

	/**
	 * Without a claim wired a queued job applies no limit and leaves the occurrence to the claim holder.
	 *
	 * @return void
	 */
	public function testRunQueuedWithoutAClaimIsClaimedElsewhere(): void {
		$this->schedule('sched-1', ['pendingOccurrence' => 'sched-1:k', 'lastStatus' => 'queued']);
		$this->statusQueryFails = true;

		$this->assertSame('claimed_elsewhere', $this->service(withClaim: false)->runQueued(scheduleUuid: 'sched-1', occurrenceKey: 'sched-1:k'));
		$this->assertFalse($this->logged('warning', 'limit is not applied'), 'no limit is consulted');
		$this->assertSame([], $this->locks);
	}//end testRunQueuedWithoutAClaimIsClaimedElsewhere()

	/**
	 * When the running runs cannot be counted the limit is not applied; a schedule gone after the claim is stale.
	 *
	 * @return void
	 */
	public function testRunQueuedIgnoresAnUncountableLimitAndFindsAVanishedScheduleStale(): void {
		$this->schedule('sched-1', ['pendingOccurrence' => 'sched-1:k', 'lastStatus' => 'queued']);
		$this->statusQueryFails = true;
		$this->vanishAfter      = 1;

		$this->assertSame('stale', $this->service()->runQueued(scheduleUuid: 'sched-1', occurrenceKey: 'sched-1:k'));

		$this->assertTrue($this->logged('warning', 'could not count the running scheduled runs; the limit is not applied: status query down'));
		$this->assertSame(['lock:hermiq-schedule-run:sched-1', 'unlock:hermiq-schedule-run:sched-1'], $this->locks, 'the claim is released');
		$this->assertSame([], $this->saves);
	}//end testRunQueuedIgnoresAnUncountableLimitAndFindsAVanishedScheduleStale()

	/**
	 * A worker whose dispatch throws records the failure and still answers `ran`, releasing its claim.
	 *
	 * @return void
	 */
	public function testRunQueuedRecordsAFailedDispatch(): void {
		$this->schedule('sched-1', ['pendingOccurrence' => 'sched-1:k', 'lastStatus' => 'queued', 'agentId' => 'agent-1']);
		$this->saveFails = true;

		$this->assertSame('ran', $this->service()->runQueued(scheduleUuid: 'sched-1', occurrenceKey: 'sched-1:k'));

		$this->assertTrue($this->logged('warning', 'Hermiq schedule sched-1 failed: register write down'));
		$this->assertTrue($this->logged('error', 'could not record schedule failure'));
		$this->assertSame(['lock:hermiq-schedule-run:sched-1', 'unlock:hermiq-schedule-run:sched-1'], $this->locks);
	}//end testRunQueuedRecordsAFailedDispatch()

	/**
	 * A lost occurrence of a finished repeat without retry deletes the schedule.
	 *
	 * @return void
	 */
	public function testTheSweepDeletesAFinishedRepeatWhoseLastRunWasLost(): void {
		$this->schedule('sched-1', [
			'enabled' => false,
			'pendingOccurrence' => 'sched-1:k',
			'lastStatus' => 'running',
			'repeat' => ['times' => 1, 'completed' => 1],
		]);

		$this->service()->run();

		$this->assertSame(['sched-1'], $this->deletes);
		$this->assertSame([], $this->saves, 'a deleted schedule is not saved');
		$this->assertSame(['lock:hermiq-schedule-run:sched-1', 'unlock:hermiq-schedule-run:sched-1'], $this->locks);
		$this->assertCount(1, $this->audits);
		$this->assertSame(1, $this->audits[0]['attempt'] ?? null);
	}//end testTheSweepDeletesAFinishedRepeatWhoseLastRunWasLost()

	/**
	 * A lost retry counts as the next attempt; a failure to record it is logged and the claim released.
	 *
	 * @return void
	 */
	public function testTheSweepCountsALostRetryAsTheNextAttemptAndSurvivesAFailedWrite(): void {
		$this->schedule('sched-1', [
			'enabled' => false,
			'pendingOccurrence' => 'sched-1:k',
			'lastStatus' => 'running',
			'retryEnabled' => true,
			'retryState' => ['attempt' => 2, 'nextAttemptAt' => '2000-01-01T00:00:00+00:00'],
		]);

		$this->service()->run();

		$this->assertCount(1, $this->audits);
		$this->assertSame(3, $this->audits[0]['attempt'] ?? null, 'the lost retry was attempt 3');
		$this->assertSame([], $this->deletes);

		// The same loss again, now with a register that refuses the write.
		$this->locks = [];
		$this->schedule('sched-1', [
			'enabled' => false,
			'pendingOccurrence' => 'sched-1:k',
			'lastStatus' => 'running',
		]);
		$this->saveFails = true;

		$this->service()->run();

		$this->assertTrue($this->logged('warning', 'could not record the lost run of schedule sched-1: register write down'));
		$this->assertSame(['lock:hermiq-schedule-run:sched-1', 'unlock:hermiq-schedule-run:sched-1'], $this->locks);
	}//end testTheSweepCountsALostRetryAsTheNextAttemptAndSurvivesAFailedWrite()

	/**
	 * An on-demand run takes the claim, records a failure and re-throws it, releasing the claim.
	 *
	 * @return void
	 */
	public function testRunNowUnderAClaimRecordsAndRethrowsAFailure(): void {
		$schedule = $this->schedule('sched-1', ['nextRun' => '2000-01-01T00:00:00+00:00']);
		$this->saveFails = true;

		try {
			$this->service()->runNow(schedule: $schedule);
			$this->fail('the failure must be re-thrown');
		} catch (RuntimeException $e) {
			$this->assertSame('register write down', $e->getMessage());
		}

		$this->assertTrue($this->logged('warning', 'Hermiq schedule sched-1 failed: register write down'));
		$this->assertSame(['lock:hermiq-schedule-run:sched-1', 'unlock:hermiq-schedule-run:sched-1'], $this->locks);
	}//end testRunNowUnderAClaimRecordsAndRethrowsAFailure()

	/**
	 * A dry run is refused without the engine.
	 *
	 * @return void
	 */
	public function testADryRunWithoutTheEngineIsRefused(): void {
		$this->expectException(EngineRequiredException::class);
		$this->service()->runAgentAsOwner(request: OwnerRunArgs::request(owner: 'alice', agentId: 'agent-1', prompt: 'p', dryRun: true));
	}//end testADryRunWithoutTheEngineIsRefused()

	/**
	 * A replay whose agent run fails answers an error.
	 *
	 * @return void
	 */
	public function testAReplayWhoseRunFailsAnswersAnError(): void {
		$this->engineOn = true;
		$schedule = $this->schedule('sched-1', ['agentId' => 'gone']);

		$result = $this->service()->replayRun(schedule: $schedule, runId: 'r', originalTrace: ['prompt' => 'Hallo']);

		$this->assertSame('error', $result['status']);
		$this->assertCount(1, $this->audits);
		$this->assertSame('error', $this->audits[0]['status']);
		$this->assertTrue($this->audits[0]['dryRun'] ?? false);
	}//end testAReplayWhoseRunFailsAnswersAnError()

	/**
	 * Offboarding matches no schedule whose agent cannot be read or does not exist.
	 *
	 * @return void
	 */
	public function testOffboardingIgnoresAnUnreadableOrMissingAgent(): void {
		$this->schedule('sched-1', ['agentId' => 'agent-broken'], owner: 'bob');
		$this->schedule('sched-2', ['agentId' => 'agent-missing'], owner: 'bob');
		$this->schedule('sched-3', ['agentId' => 'agent-broken'], owner: 'bob');
		$this->agents['agent-broken']  = new RuntimeException('agent read down');
		$this->agents['agent-missing'] = null;

		$this->assertSame(0, $this->service()->pauseForUser(uid: 'alice'));
		$this->assertSame([], $this->saves);
	}//end testOffboardingIgnoresAnUnreadableOrMissingAgent()

	/**
	 * An agent run whose agent cannot be read falls back to the owner, logging why.
	 *
	 * @return void
	 */
	public function testAnUnreadableAgentFallsBackToTheOwnerAsActingUser(): void {
		$this->agents['agent-1'] = new RuntimeException('agent read down');
		$this->engineOn          = true;

		$thrown = null;
		try {
			$this->service()->runAgentAsOwner(request: OwnerRunArgs::request(owner: 'alice', agentId: 'agent-1', prompt: 'p'));
		} catch (Throwable $e) {
			// The run itself cannot go on without the agent; only the fallback is under test.
			$thrown = $e;
		}

		$this->assertNotSame('agent read down', $thrown?->getMessage(), 'the read failure is not raised as the acting-user refusal');

		$this->assertTrue($this->logged('warning', 'could not resolve actingUser for agent agent-1: agent read down'));
	}//end testAnUnreadableAgentFallsBackToTheOwnerAsActingUser()

	/**
	 * A worker run without an agent stamps no feature and notifies with the schedule's name.
	 *
	 * @return void
	 */
	public function testAWorkerRunWithoutAnAgentStampsNoFeature(): void {
		$this->schedule('sched-1', ['pendingOccurrence' => 'sched-1:k', 'lastStatus' => 'queued', 'name' => 'Ochtend']);

		$this->assertSame('ran', $this->service(withNotifier: true)->runQueued(scheduleUuid: 'sched-1', occurrenceKey: 'sched-1:k'));

		$this->assertNotSame([], $this->audits);
		$this->assertNull(end($this->audits)['feature']);
	}//end testAWorkerRunWithoutAnAgentStampsNoFeature()

	/**
	 * A worker run whose agent is missing, unreadable or names no feature stamps no feature.
	 *
	 * @return void
	 */
	public function testAWorkerRunStampsNoFeatureForAMissingUnreadableOrFeaturelessAgent(): void {
		$this->agentMapper->method('findByUuid')->willThrowException(new RuntimeException('no mcp agent'));
		$plain = new ObjectEntity();
		$plain->setObject(['name' => 'Plain', 'aiFeature' => '  ']);
		$this->agents['agent-plain']  = $plain;
		$this->agents['agent-gone']   = null;
		$this->agents['agent-broken'] = new RuntimeException('agent read down');

		foreach (['agent-gone', 'agent-broken', 'agent-plain'] as $agentId) {
			$this->audits = [];
			$this->schedule('sched-1', ['pendingOccurrence' => 'sched-1:k', 'lastStatus' => 'queued', 'agentId' => $agentId]);
			$this->service(withNotifier: true)->runQueued(scheduleUuid: 'sched-1', occurrenceKey: 'sched-1:k');

			$this->assertNotSame([], $this->audits, $agentId);
			$this->assertNull(end($this->audits)['feature'], $agentId);
		}
	}//end testAWorkerRunStampsNoFeatureForAMissingUnreadableOrFeaturelessAgent()
}//end class
