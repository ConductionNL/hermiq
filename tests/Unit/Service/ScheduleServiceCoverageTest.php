<?php

/**
 * Unit tests for ScheduleService's gate, dry-run and replay edges.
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

use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\EngineRequiredException;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\Schedule\RunAuditWriter;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Mcp\Db\ConversationMapper;
use OCA\OpenRegister\Mcp\Service\ChatService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * ScheduleService: the run getters before any run, gateFor's switched-off agent,
 * and dry-run / replay refusals and failures.
 */
#[CoversClass(\OCA\Hermiq\Service\ScheduleService::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\OwnerRunRequest::class)]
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
#[UsesClass(\OCA\Hermiq\Service\Schedule\EngineRunRequest::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationContext::class)]
#[UsesClass(\OCA\Hermiq\Service\EngineRequiredException::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\ReplayPayload::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\RunAuditWriter::class)]
class ScheduleServiceCoverageTest extends TestCase {

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock app config (the engine flag).
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig $appConfig;

	/**
	 * Mock budget gate.
	 *
	 * @var BudgetService&MockObject
	 */
	private BudgetService $budgetService;

	/**
	 * The agent the object service answers, or a Throwable it throws.
	 *
	 * @var mixed
	 */
	private mixed $agent = null;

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
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->method('findAll')->willReturn([]);
		$this->objectService->method('find')->willReturnCallback(
			function (string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				if ($this->agent instanceof \Throwable) {
					throw $this->agent;
				}

				return $this->agent;
			}
		);
		$this->appConfig     = $this->createMock(IAppConfig::class);
		$this->budgetService = $this->createMock(BudgetService::class);
	}//end setUp()

	/**
	 * Build the service under test.
	 *
	 * @param bool $engine Whether the engine flag is on.
	 *
	 * @return ScheduleService
	 */
	private function service(bool $engine): ScheduleService {
		$this->appConfig->method('getValueString')->willReturn($engine ? 'true' : 'false');
		$config = $this->createMock(IConfig::class);
		$audit  = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event): AuditTrail {
				$this->audits[] = $event->context;
				return new AuditTrail();
			}
		);

		return new ScheduleService(
			objectService: $this->objectService,
			agentMapper: $this->createMock(AgentMapper::class),
			conversationMapper: $this->createMock(ConversationMapper::class),
			chatService: $this->createMock(ChatService::class),
			userSession: $this->createMock(IUserSession::class),
			userManager: $this->userManager(),
			config: $config,
			logger: $this->createMock(LoggerInterface::class),
			deliveryService: $this->createMock(DeliveryService::class),
			runAuditWriter: new RunAuditWriter(
				auditTrailMapper: $audit,
				agentVersionService: $this->createMock(AgentVersionService::class),
				skillVersionService: $this->createMock(SkillVersionService::class),
			),
			redactionService: new RedactionService($config),
			approvalService: $this->createMock(ApprovalService::class),
			appConfig: $this->appConfig,
			engine: $this->createMock(Engine::class),
			budgetService: $this->budgetService,
			guardrailPolicyService: $this->createMock(GuardrailPolicyService::class),
			delegationContext: new DelegationContext(),
			jobList: $this->createMock(IJobList::class),
		);
	}//end service()

	/**
	 * A user manager that knows every user.
	 *
	 * @return IUserManager
	 */
	private function userManager(): IUserManager {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$manager = $this->createMock(IUserManager::class);
		$manager->method('get')->willReturn($user);
		return $manager;
	}//end userManager()

	/**
	 * A schedule entity.
	 *
	 * @param array<string, mixed> $payload The schedule body.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('sched-1');
		$entity->setOwner('alice');
		$entity->setObject($payload);
		return $entity;
	}//end schedule()

	/**
	 * Before any run the run getters answer their empty defaults.
	 *
	 * @return void
	 */
	public function testRunGettersAreEmptyBeforeAnyRun(): void {
		$service = $this->service(engine: false);

		$this->assertSame('', $service->lastRunConversationUuid());
		$this->assertSame('', $service->getLastRunId());
		$this->assertSame([], $service->getLastRunUsage());
		$this->assertSame([], $service->getLastRunSkillsUsed());
		$this->assertSame([], $service->getLastRunSteps());
	}//end testRunGettersAreEmptyBeforeAnyRun()

	/**
	 * A switched-off agent gates first; an unreadable agent is not called switched off.
	 *
	 * @return void
	 */
	public function testGateForReportsASwitchedOffAgent(): void {
		$agent = new ObjectEntity();
		$agent->setObject(['active' => false]);
		$this->agent = $agent;
		$service = $this->service(engine: false);

		$this->assertSame('skipped_agent_off', $service->gateFor(organisation: 'org', agentId: 'agent-1'));

		// Unreadable: not switched off, so the next gate (the department, which fails closed) answers.
		$this->agent = new RuntimeException('register down');
		$this->assertSame('skipped_department_off', $service->gateFor(organisation: 'org', agentId: 'agent-1'));
	}//end testGateForReportsASwitchedOffAgent()

	/**
	 * Replay refuses without the engine, and reports the gate that holds it.
	 *
	 * @return void
	 */
	public function testReplayRefusesWithoutTheEngineAndReportsTheGate(): void {
		try {
			$this->service(engine: false)->replayRun(schedule: $this->schedule(['agentId' => 'a']), runId: 'r', originalTrace: ['prompt' => 'p']);
			$this->fail('replay without the engine must be refused');
		} catch (EngineRequiredException $e) {
			$this->assertStringContainsString('Replay requires the in-app agent engine', $e->getMessage());
		}

		$this->setUp();
		$this->budgetService->method('isBlocked')->willReturn(true);
		$this->assertSame(
			['status' => 'blocked', 'gate' => 'skipped_budget'],
			$this->service(engine: true)->replayRun(schedule: $this->schedule(['agentId' => 'a']), runId: 'r', originalTrace: ['prompt' => 'p'])
		);
	}//end testReplayRefusesWithoutTheEngineAndReportsTheGate()

	/**
	 * A dry run whose agent does not exist answers an error, audited as a dry run.
	 *
	 * @return void
	 */
	public function testADryRunOfAMissingAgentAnswersAnError(): void {
		$result = $this->service(engine: true)->dryRunNow(schedule: $this->schedule(['agentId' => 'gone', 'prompt' => 'Hallo']));

		$this->assertSame('error', $result['status']);
		$this->assertSame("error: Agent 'gone' does not exist in the hermiq register", $result['error']);
		$this->assertSame($result['error'], $result['summary']);
		$this->assertCount(1, $this->audits);
		$this->assertSame('error', $this->audits[0]['status']);
	}//end testADryRunOfAMissingAgentAnswersAnError()
}//end class
