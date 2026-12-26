<?php

/**
 * Unit tests for OrganisationOpsService (multi-tenant-ops + agent-lifecycle-governance).
 *
 * Covers the quota math (schedule count, distinct agents-in-use, configured limits +
 * atLimit), the AI Act audit export scoping (records come only from the caller's own
 * loaded objects, now including incident records), the periodic access-review list +
 * reviewed attestation + flagged-agent reassignment, incident create/list, and the
 * per-organisation retention-period get/set (>= 6 months).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/multi-tenant-ops/tasks.md#task-4-1
 * @spec openspec/changes/agent-lifecycle-governance/tasks.md#task-4-tenantopsservice-access-review-reassignment
 * @spec openspec/changes/agent-lifecycle-governance/tasks.md#task-6-tenantopsservice-incidents-audit-export-extension
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Hermiq\Service\OrganisationOpsService;
use OCA\Hermiq\Service\ScheduleQuota;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Contract\ObjectFindOptions as PublishedObjectFindOptions;
use OCA\OpenRegister\Contract\ObjectSaveOptions as PublishedObjectSaveOptions;

/**
 * Tests for the multi-tenant-ops / agent-lifecycle-governance OrganisationOpsService.
 *
 * @spec openspec/changes/multi-tenant-ops/tasks.md#task-4-1
 */
class OrganisationOpsServiceTest extends TestCase {

	/**
	 * A schedule ObjectEntity bound to an agent.
	 *
	 * @param string $uuid The schedule uuid.
	 * @param string $agentId The bound agent uuid.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(string $uuid, string $agentId): ObjectEntity {
		$e = new ObjectEntity();
		$e->setUuid($uuid);
		$e->setObject(['agentId' => $agentId]);
		return $e;
	}//end schedule()

	/**
	 * An IAppConfig returning the given integer quota limits.
	 *
	 * @param int $scheduleQuota The schedule limit.
	 * @param int $agentQuota The agent limit.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(int $scheduleQuota, int $agentQuota): IAppConfig {
		$cfg = $this->createMock(IAppConfig::class);
		$cfg->method('getValueInt')->willReturnCallback(
			static function (string $app, string $key, int $default = 0) use ($scheduleQuota, $agentQuota): int {
				if ($key === 'scheduleQuota') {
					return $scheduleQuota;
				}
				if ($key === 'agentQuota') {
					return $agentQuota;
				}
				return $default;
			}
		);
		return $cfg;
	}//end appConfig()

	/**
	 * An IUserManager resolving the given active uids to an enabled IUser and
	 * everything else to null (unknown user).
	 *
	 * @param array<int, string> $activeUids Uids that resolve to an active user.
	 * @param array<int, string> $disabledUids Uids that resolve to a DISABLED user.
	 *
	 * @return IUserManager
	 */
	private function userManager(array $activeUids = [], array $disabledUids = []): IUserManager {
		$manager = $this->createMock(IUserManager::class);
		$manager->method('get')->willReturnCallback(
			function (string $uid) use ($activeUids, $disabledUids): ?IUser {
				if (in_array($uid, $disabledUids, true) === true) {
					$user = $this->createMock(IUser::class);
					$user->method('isEnabled')->willReturn(false);
					return $user;
				}

				if (in_array($uid, $activeUids, true) === true) {
					$user = $this->createMock(IUser::class);
					$user->method('isEnabled')->willReturn(true);
					return $user;
				}

				return null;
			}
		);
		return $manager;
	}//end userManager()

	/**
	 * Build a stateful ObjectService test double keyed by schema.
	 *
	 * @param array<string, array<int, ObjectEntity>> $bySchema Schema slug → objects.
	 *
	 * @return ObjectService
	 */
	private function objectService(array $bySchema): ObjectService {
		return new class($bySchema) extends ObjectService {
			private ?string $schema = null;

			/**
			 * @var array<int, array{object: array|ObjectEntity, register: mixed, schema: mixed, uuid: string|null}>
			 */
			public array $saved = [];

			/**
			 * @param array<string, array<int, ObjectEntity>> $bySchema Schema slug → objects.
			 */
			public function __construct(
				private array $bySchema,
			) {
			}

			public function setRegister(mixed $register): static {
				return $this;
			}

			public function setSchema(mixed $schema): static {
				$this->schema = (string)$schema;
				return $this;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return ($this->bySchema[$this->schema] ?? []);
			}

			public function find(
				int|string $id,
				ObjectFindOptions|PublishedObjectFindOptions|null $options = null,
				bool $_rbac = true,
				bool $_multitenancy = true
			): ?ObjectEntity {
				$_extend = $options?->extend ?? [];
				$files = $options?->files ?? false;
				$register = $options?->register;
				$schema = $options?->schema;
				$_render = $options?->render ?? true;
				$_audit = $options?->audit ?? true;
				foreach (($this->bySchema[(string)$schema] ?? []) as $object) {
					if ($object->getUuid() === $id) {
						return $object;
					}
				}
				return null;
			}

			public function saveObject(
				array|ObjectEntity $object,
				ObjectSaveOptions|PublishedObjectSaveOptions $options = new ObjectSaveOptions(),
				bool $_rbac = true,
				bool $_multitenancy = true
			): ObjectEntity {
				$extend = $options->extend ?? [];
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$silent = $options->policy->silent ?? false;
				$_validation = $options->policy->validation ?? true;
				$uploadedFiles = $options->uploadedFiles;
				$currentUser = $options->actor->currentUser;
				$failIfExists = $options->policy->failIfExists ?? false;
				$_unowned = $options->actor->unowned ?? false;
				$_dedupOverride = $options->policy->dedupOverride ?? false;
				$_owner = $options->actor->owner;
				$this->saved[] = ['object' => $object, 'register' => $register, 'schema' => $schema, 'uuid' => $uuid];

				$entity = new ObjectEntity();
				$entity->setUuid($uuid ?? 'new-uuid');
				$entity->setObject(is_array($object) ? $object : $object->getObject());
				return $entity;
			}
		};

	}//end objectService()

	/**
	 * quotaStatus counts schedules, de-duplicates agents, and flags the limits.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/multi-tenant-ops/tasks.md#task-1-1
	 */
	public function testQuotaStatus(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnSelf();
		$objectService->method('findAll')->willReturn(
			[
				$this->schedule('s1', 'agentA'),
				$this->schedule('s2', 'agentA'),
				$this->schedule('s3', 'agentB'),
			]
		);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(scheduleQuota: 3, agentQuota: 50),
			$this->userManager()
		);

		$q = $service->quotaStatus();

		$this->assertSame(3, $q['schedules']['count']);
		$this->assertSame(3, $q['schedules']['limit']);
		$this->assertTrue($q['schedules']['atLimit']);

		// agentA + agentB = 2 distinct agents in use.
		$this->assertSame(2, $q['agents']['count']);
		$this->assertSame(50, $q['agents']['limit']);
		$this->assertFalse($q['agents']['atLimit']);

	}//end testQuotaStatus()

	/**
	 * When OpenRegister enforces the Schedule schema's quota, its organisation-wide
	 * count and cap replace the visible count and the app setting.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function testQuotaStatusReadsTheCapOpenRegisterEnforces(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnSelf();
		$objectService->method('findAll')->willReturn([$this->schedule('s1', 'agentA')]);

		$quota = $this->createMock(ScheduleQuota::class);
		$quota->method('status')->willReturn(['count' => 100, 'limit' => 100]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(scheduleQuota: 3, agentQuota: 50),
			$this->userManager(),
			$quota
		);

		$q = $service->quotaStatus();

		$this->assertSame(100, $q['schedules']['count']);
		$this->assertSame(100, $q['schedules']['limit']);
		$this->assertTrue($q['schedules']['atLimit']);
		$this->assertSame(1, $q['agents']['count']);

	}//end testQuotaStatusReadsTheCapOpenRegisterEnforces()

	/**
	 * Without an enforced cap (an older OpenRegister) the app setting stays the limit.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-organisation-agent-and-schedule-quotas
	 */
	public function testQuotaStatusFallsBackToTheAppSetting(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnSelf();
		$objectService->method('findAll')->willReturn([$this->schedule('s1', 'agentA')]);

		$quota = $this->createMock(ScheduleQuota::class);
		$quota->method('status')->willReturn(null);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(scheduleQuota: 3, agentQuota: 50),
			$this->userManager(),
			$quota
		);

		$q = $service->quotaStatus();

		$this->assertSame(1, $q['schedules']['count']);
		$this->assertSame(3, $q['schedules']['limit']);
		$this->assertFalse($q['schedules']['atLimit']);

	}//end testQuotaStatusFallsBackToTheAppSetting()

	/**
	 * The audit export records come only from the caller's own loaded objects.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/multi-tenant-ops/tasks.md#task-1-2
	 */
	public function testAuditExportScopedToCallerObjects(): void {
		// The service loads schedules then approvals; return one object each.
		$schemaState = ['schema' => ''];
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnCallback(
			static function (string $schema) use (&$schemaState, $objectService) {
				$schemaState['schema'] = $schema;
				return $objectService;
			}
		);
		$objectService->method('findAll')->willReturnCallback(
			function () use (&$schemaState): array {
				if ($schemaState['schema'] === 'schedule') {
					$s = new ObjectEntity();
					$s->setUuid('sched-1');
					$s->setObject(['agentId' => 'agentA']);
					return [$s];
				}
				if ($schemaState['schema'] === 'incident') {
					return [];
				}
				$a = new ObjectEntity();
				$a->setUuid('appr-1');
				$a->setObject([]);
				return [$a];
			}
		);

		$entry = new AuditTrail();
		$entry->setAction('run');
		$entry->setUser('alice');
		$entry->setChanged(['status' => 'ok']);

		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturn([$entry]);

		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$export = $service->exportAuditTrail();

		$this->assertSame('eu-ai-act-audit', $export['export']);
		// One schedule + one approval, each with one audit entry → 2 records.
		$this->assertSame(2, $export['recordCount']);
		$types = array_column($export['records'], 'objectType');
		$this->assertContains('schedule', $types);
		$this->assertContains('approval', $types);

	}//end testAuditExportScopedToCallerObjects()

	/**
	 * The audit export includes each incident's own fields (description/impact/
	 * actionsTaken/linked refs), not just a generic AuditTrail log line.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-incident-records-are-included-in-the-art-12-audit-export
	 */
	public function testExportAuditTrailIncludesIncidentRecords(): void {
		$incident = new ObjectEntity();
		$incident->setUuid('incident-1');
		$incident->setObject(
			[
				'description' => 'Agent posted duplicate replies.',
				'impact' => 'Minor.',
				'actionsTaken' => 'Paused and fixed.',
				'linkedAgentId' => 'agent-1',
				'linkedRunIds' => ['run-1'],
				'createdAt' => '2026-07-01T00:00:00+00:00',
				'createdBy' => 'org.admin',
			]
		);

		$objectService = $this->objectService(
			[
				'schedule' => [],
				'approval' => [],
				'incident' => [$incident],
			]
		);

		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturn([]);

		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$export = $service->exportAuditTrail();

		$this->assertSame(1, $export['recordCount']);
		$record = $export['records'][0];
		$this->assertSame('incident', $record['objectType']);
		$this->assertSame('Agent posted duplicate replies.', $record['description']);
		$this->assertSame('Minor.', $record['impact']);
		$this->assertSame('Paused and fixed.', $record['actionsTaken']);
		$this->assertSame('agent-1', $record['linkedAgentId']);
		$this->assertSame(['run-1'], $record['linkedRunIds']);

	}//end testExportAuditTrailIncludesIncidentRecords()

	/**
	 * accessReviewList() shapes each agent with its owner/actingUser/capability
	 * summary/reassignment+review state and its most recent run timestamp.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-periodic-access-review-with-capability-summary
	 */
	public function testAccessReviewListShapesAgentsWithLastRun(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setOwner('j.doe');
		$agent->setObject(
			[
				'name' => 'Permit drafting assistant',
				'actingUser' => null,
				'tools' => ['openregister.searchObjects'],
				'reassignmentFlag' => false,
				'reviewedAt' => null,
				'reviewedBy' => null,
			]
		);

		$schedule = $this->schedule('sched-1', 'agent-1');

		$objectService = $this->objectService(
			[
				'agent' => [$agent],
				'schedule' => [$schedule],
			]
		);

		$older = new AuditTrail();
		$older->setCreated(new \DateTime('2026-07-01 08:00:00'));
		$newer = new AuditTrail();
		$newer->setCreated(new \DateTime('2026-07-10 08:00:00'));

		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturn([$older, $newer]);

		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$result = $service->accessReviewList();

		$this->assertCount(1, $result['agents']);
		$row = $result['agents'][0];
		$this->assertSame('agent-1', $row['uuid']);
		$this->assertSame('j.doe', $row['owner']);
		$this->assertNull($row['actingUser']);
		$this->assertSame(['openregister.searchObjects'], $row['tools']);
		$this->assertFalse($row['reassignmentFlag']);
		$this->assertNotNull($row['lastRunAt']);
		$this->assertStringContainsString('2026-07-10', $row['lastRunAt']);

	}//end testAccessReviewListShapesAgentsWithLastRun()

	/**
	 * The last run is the latest across all of the agent's schedules, not the first schedule's.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-periodic-access-review-with-capability-summary
	 */
	public function testAccessReviewLastRunIsTheLatestAcrossSchedules(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['name' => 'Permit drafting assistant']);

		$objectService = $this->objectService(
			[
				'agent' => [$agent],
				'schedule' => [$this->schedule('sched-1', 'agent-1'), $this->schedule('sched-2', 'agent-1')],
			]
		);

		$older = new AuditTrail();
		$older->setCreated(new \DateTime('2026-07-01 08:00:00'));
		$newer = new AuditTrail();
		$newer->setCreated(new \DateTime('2026-07-10 08:00:00'));

		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->method('findAll')->willReturnCallback(
			static fn (?int $limit = null, ?int $offset = null, ?array $filters = []): array => (($filters['object_uuid'] ?? '') === 'sched-1' ? [$older] : [$newer])
		);

		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$this->assertStringContainsString('2026-07-10', (string)$service->accessReviewList()['agents'][0]['lastRunAt']);

		$reversed = $this->createMock(AuditTrailMapper::class);
		$reversed->method('findAll')->willReturnCallback(
			static fn (?int $limit = null, ?int $offset = null, ?array $filters = []): array => (($filters['object_uuid'] ?? '') === 'sched-1' ? [$newer] : [$older])
		);
		$service = new OrganisationOpsService($objectService, $reversed, $this->appConfig(100, 50), $this->userManager());
		$this->assertStringContainsString('2026-07-10', (string)$service->accessReviewList()['agents'][0]['lastRunAt'], 'An older later schedule must not replace the latest run.');
	}//end testAccessReviewLastRunIsTheLatestAcrossSchedules()

	/**
	 * attestAgentReviewed() sets reviewedAt/reviewedBy on the agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-reviewed-attestation-is-recorded-and-auditable
	 */
	public function testAttestAgentReviewedSetsReviewedAtAndReviewedBy(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['name' => 'Agent one']);

		$objectService = $this->objectService(['agent' => [$agent]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$row = $service->attestAgentReviewed(uuid: 'agent-1', reviewerUid: 'org.admin');

		$this->assertSame('org.admin', $row['reviewedBy']);
		$this->assertNotNull($row['reviewedAt']);
		$this->assertCount(1, $objectService->saved);
		$this->assertSame('org.admin', $objectService->saved[0]['object']['reviewedBy']);

	}//end testAttestAgentReviewedSetsReviewedAtAndReviewedBy()

	/**
	 * attestAgentReviewed() throws when the agent does not exist.
	 *
	 * @return void
	 */
	public function testAttestAgentReviewedThrowsWhenAgentMissing(): void {
		$objectService = $this->objectService(['agent' => []]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$this->expectException(RuntimeException::class);
		$service->attestAgentReviewed(uuid: 'missing', reviewerUid: 'org.admin');

	}//end testAttestAgentReviewedThrowsWhenAgentMissing()

	/**
	 * reassignAgent() updates actingUser and clears the reassignment flag when
	 * the target user exists and is active.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-org-admin-reassignment-flow-for-flagged-agents
	 */
	public function testReassignAgentUpdatesActingUserAndClearsFlag(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['name' => 'Agent one', 'reassignmentFlag' => true]);

		$objectService = $this->objectService(['agent' => [$agent]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager(activeUids: ['new.owner'])
		);

		$row = $service->reassignAgent(uuid: 'agent-1', newActingUser: 'new.owner');

		$this->assertFalse($row['reassignmentFlag']);
		$this->assertSame('new.owner', $objectService->saved[0]['object']['actingUser']);
		$this->assertFalse($objectService->saved[0]['object']['reassignmentFlag']);

	}//end testReassignAgentUpdatesActingUserAndClearsFlag()

	/**
	 * reassignAgent() rejects a non-existent target user, leaving the agent flagged.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-org-admin-reassignment-flow-for-flagged-agents
	 */
	public function testReassignAgentRejectsNonexistentUser(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['reassignmentFlag' => true]);

		$objectService = $this->objectService(['agent' => [$agent]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$this->expectException(InvalidArgumentException::class);
		$service->reassignAgent(uuid: 'agent-1', newActingUser: 'ghost');

	}//end testReassignAgentRejectsNonexistentUser()

	/**
	 * reassignAgent() rejects a disabled target user.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-org-admin-reassignment-flow-for-flagged-agents
	 */
	public function testReassignAgentRejectsDisabledUser(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['reassignmentFlag' => true]);

		$objectService = $this->objectService(['agent' => [$agent]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager(disabledUids: ['disabled.user'])
		);

		$this->expectException(InvalidArgumentException::class);
		$service->reassignAgent(uuid: 'agent-1', newActingUser: 'disabled.user');

	}//end testReassignAgentRejectsDisabledUser()

	/**
	 * listIncidents() returns incidents newest first.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-incident-records-linked-to-runs-and-agents
	 */
	public function testListIncidentsNewestFirst(): void {
		$older = new ObjectEntity();
		$older->setUuid('older');
		$older->setObject(['description' => 'older', 'impact' => '', 'actionsTaken' => '', 'createdAt' => '2026-01-01T00:00:00+00:00']);

		$newer = new ObjectEntity();
		$newer->setUuid('newer');
		$newer->setObject(['description' => 'newer', 'impact' => '', 'actionsTaken' => '', 'createdAt' => '2026-07-01T00:00:00+00:00']);

		$objectService = $this->objectService(['incident' => [$older, $newer]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$list = $service->listIncidents();

		$this->assertSame('newer', $list['incidents'][0]['uuid']);
		$this->assertSame('older', $list['incidents'][1]['uuid']);

	}//end testListIncidentsNewestFirst()

	/**
	 * The incident list is read with RBAC and multitenancy ON, so OpenRegister
	 * returns only the caller's organisation's incidents; nothing tenant-blind
	 * reaches the response.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-lifecycle-governance/spec.md#a-cross-tenant-incident-list-request-is-made
	 */
	public function testTheIncidentListIsReadInsideTheCallersTenant(): void {
		$own = new ObjectEntity();
		$own->setUuid('org-a-incident');
		$own->setObject(['description' => 'ours', 'createdAt' => '2026-07-01T00:00:00+00:00']);
		$foreign = new ObjectEntity();
		$foreign->setUuid('org-b-incident');
		$foreign->setObject(['description' => 'theirs', 'createdAt' => '2026-08-01T00:00:00+00:00']);

		$objectService = new class([$own], [$own, $foreign]) extends ObjectService {
			/** @var array<int, array{rbac: bool, multitenancy: bool}> */
			public array $reads = [];

			/**
			 * @param array<int, ObjectEntity> $scoped What OpenRegister returns inside the tenant.
			 * @param array<int, ObjectEntity> $all    What a tenant-blind read would return.
			 */
			public function __construct(private array $scoped, private array $all) {
			}

			public function setRegister(mixed $register): static {
				return $this;
			}

			public function setSchema(mixed $schema): static {
				return $this;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				$this->reads[] = ['rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return ($_rbac === true && $_multitenancy === true) ? $this->scoped : $this->all;
			}
		};

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$list = $service->listIncidents();

		$this->assertSame(['org-a-incident'], array_column($list['incidents'], 'uuid'));
		$this->assertSame([['rbac' => true, 'multitenancy' => true]], $objectService->reads);

	}//end testTheIncidentListIsReadInsideTheCallersTenant()

	/**
	 * createIncident() persists all fields including linked agent/runs and createdBy.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/agent-lifecycle-governance/spec.md#requirement-incident-records-linked-to-runs-and-agents
	 */
	public function testCreateIncidentPersistsFields(): void {
		$objectService = $this->objectService(['incident' => []]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$incident = $service->createIncident(
			description: 'Duplicate replies.',
			impact: 'Minor.',
			actionsTaken: 'Paused and fixed.',
			linkedAgentId: 'agent-1',
			linkedRunIds: ['run-1', 'run-2'],
			createdBy: 'org.admin'
		);

		$this->assertSame('Duplicate replies.', $incident['description']);
		$this->assertSame('agent-1', $incident['linkedAgentId']);
		$this->assertSame(['run-1', 'run-2'], $incident['linkedRunIds']);
		$this->assertSame('org.admin', $incident['createdBy']);
		$this->assertCount(1, $objectService->saved);

	}//end testCreateIncidentPersistsFields()

	/**
	 * getRetentionMonths() defaults to 6 when no TenantControl exists yet.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/multi-tenant-ops/spec.md#requirement-per-organisation-retention-period-configuration
	 */
	public function testGetRetentionMonthsDefaultsToSix(): void {
		$objectService = $this->objectService(['tenantcontrol' => []]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$this->assertSame(6, $service->getRetentionMonths());

	}//end testGetRetentionMonthsDefaultsToSix()

	/**
	 * setRetentionMonths() rejects a value below 6, leaving the stored value unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/multi-tenant-ops/spec.md#requirement-per-organisation-retention-period-configuration
	 */
	public function testSetRetentionMonthsRejectsBelowSix(): void {
		$objectService = $this->objectService(['tenantcontrol' => []]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		try {
			$service->setRetentionMonths(3);
			$this->fail('A retention period below six months must be refused.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame([], $objectService->saved, 'The stored retention period must stay unchanged.');
			$this->assertSame(6, $service->getRetentionMonths());
		}

	}//end testSetRetentionMonthsRejectsBelowSix()

	/**
	 * setRetentionMonths() persists a valid value and getRetentionMonths() then reflects it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-lifecycle-governance/specs/multi-tenant-ops/spec.md#requirement-per-organisation-retention-period-configuration
	 */
	public function testSetRetentionMonthsPersistsValue(): void {
		$existing = new ObjectEntity();
		$existing->setUuid('control-1');
		$existing->setObject(['engaged' => false, 'retentionMonths' => 6]);

		$objectService = $this->objectService(['tenantcontrol' => [$existing]]);

		$service = new OrganisationOpsService(
			$objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->appConfig(100, 50),
			$this->userManager()
		);

		$result = $service->setRetentionMonths(12);

		$this->assertSame(12, $result);
		$this->assertSame(12, $objectService->saved[0]['object']['retentionMonths']);
		$this->assertSame('control-1', $objectService->saved[0]['uuid']);

	}//end testSetRetentionMonthsPersistsValue()

	/**
	 * reassignAgent() refuses an agent that does not exist.
	 *
	 * @return void
	 */
	public function testReassignAgentThrowsWhenAgentMissing(): void {
		$service = new OrganisationOpsService($this->objectService(['agent' => []]), $this->createMock(AuditTrailMapper::class), $this->appConfig(100, 50), $this->userManager(['bob']));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Agent not found');
		$service->reassignAgent(uuid: 'missing', newActingUser: 'bob');
	}//end testReassignAgentThrowsWhenAgentMissing()

	/**
	 * A stored retention below the floor reads as the floor; one above it is kept.
	 *
	 * @return void
	 */
	public function testGetRetentionMonthsClampsToTheFloor(): void {
		foreach ([[3, 6], [24, 24]] as [$stored, $expected]) {
			$control = new ObjectEntity();
			$control->setUuid('control-1');
			$control->setObject(['engaged' => false, 'retentionMonths' => $stored]);
			$service = new OrganisationOpsService($this->objectService(['tenantcontrol' => [$control]]), $this->createMock(AuditTrailMapper::class), $this->appConfig(100, 50), $this->userManager());

			$this->assertSame($expected, $service->getRetentionMonths());
		}
	}//end testGetRetentionMonthsClampsToTheFloor()

	/**
	 * The first retention setting creates a disengaged TenantControl.
	 *
	 * @return void
	 */
	public function testSetRetentionMonthsCreatesADisengagedControl(): void {
		$objectService = $this->objectService(['tenantcontrol' => []]);
		$service = new OrganisationOpsService($objectService, $this->createMock(AuditTrailMapper::class), $this->appConfig(100, 50), $this->userManager());

		$this->assertSame(9, $service->setRetentionMonths(9));
		$this->assertSame(['engaged' => false, 'retentionMonths' => 9], $objectService->saved[0]['object']);
		$this->assertNull($objectService->saved[0]['uuid']);
	}//end testSetRetentionMonthsCreatesADisengagedControl()

	/**
	 * The export skips an object without a uuid and dates each record by its log entry.
	 *
	 * @return void
	 */
	public function testExportSkipsUuidlessObjectsAndDatesRecords(): void {
		$log = new AuditTrail();
		$log->setAction('agent-run');
		$log->setCreated(new \DateTime('2026-07-10T08:00:00+00:00'));
		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->expects($this->once())->method('findAll')->with($this->anything(), $this->anything(), ['object_uuid' => 'sched-1'])->willReturn([$log]);
		$objectService = $this->objectService(['schedule' => [$this->schedule('', 'agent-1'), $this->schedule('sched-1', 'agent-1')], 'approval' => [], 'incident' => []]);
		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$export = $service->exportAuditTrail();

		$this->assertSame(1, $export['recordCount']);
		$this->assertSame('sched-1', $export['records'][0]['objectUuid']);
		$this->assertStringStartsWith('2026-07-10T08:00:00', (string)$export['records'][0]['created']);
	}//end testExportSkipsUuidlessObjectsAndDatesRecords()

	/**
	 * The review list ignores unbound and uuidless schedules and undated log entries.
	 *
	 * @return void
	 */
	public function testAccessReviewListIgnoresUnusableRuns(): void {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setObject(['name' => 'A']);
		$objectService = $this->objectService(
			[
				'agent' => [$agent],
				'schedule' => [$this->schedule('sched-unbound', ''), $this->schedule('', 'agent-1'), $this->schedule('sched-1', 'agent-1')],
			]
		);
		$mapper = $this->createMock(AuditTrailMapper::class);
		$mapper->expects($this->once())->method('findAll')->with($this->anything(), $this->anything(), ['object_uuid' => 'sched-1'])->willReturn([new AuditTrail()]);
		$service = new OrganisationOpsService($objectService, $mapper, $this->appConfig(100, 50), $this->userManager());

		$this->assertNull($service->accessReviewList()['agents'][0]['lastRunAt']);
	}//end testAccessReviewListIgnoresUnusableRuns()
}//end class
