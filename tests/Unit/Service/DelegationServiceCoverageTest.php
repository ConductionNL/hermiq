<?php

/**
 * DelegationService edge paths: failing collaborators are logged and never
 * break a delegation, and a stored part resumes under its parent's anchor.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-traceable-as-one-auditable-tree
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\Delegation\DelegatedRunStore;
use OCA\Hermiq\Service\Delegation\ParallelDelegation;
use OCA\Hermiq\Service\DelegationService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\Hermiq\Service\Engine\DelegationContext;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Tests\Unit\Service\Delegation\DelegatedRunsDouble;
use OCA\OpenRegister\Contract\ObjectFindOptions as PublishedObjectFindOptions;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\DelegationService::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\DelegatedRunStore::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\DelegatedTurn::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\DelegationAuditEntry::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\ParallelDelegation::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\PassedDelegation::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationContext::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DelegationFrame::class)]
#[UsesClass(\OCA\Hermiq\Service\RedactionService::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\AssignmentRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\CredentialRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\FormBodyRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\PhoneRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Redaction\VendorKeyRedactor::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\DelegationChainGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Delegation\DelegationPolicyGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\OwnerRunRequest::class)]
final class DelegationServiceCoverageTest extends TestCase {

	/**
	 * The ids the object service was asked for.
	 *
	 * @var list<string>
	 */
	public array $finds = [];

	/**
	 * The logger of the service under test.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Warnings logged so far.
	 *
	 * @var list<string>
	 */
	private array $warnings = [];

	/**
	 * Set up the logger.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('warning')->willReturnCallback(
			function (string $message): void {
				$this->warnings[] = $message;
			}
		);
	}//end setUp()

	/**
	 * An object service answering from a map; an id mapped to an exception throws it.
	 *
	 * @param array<string, ObjectEntity|RuntimeException> $byId Id => object or failure.
	 *
	 * @return ObjectService
	 */
	private function objectService(array $byId): ObjectService {
		return new class($byId, $this) extends ObjectService {
			/**
			 * @param array<string, ObjectEntity|RuntimeException> $byId The objects.
			 * @param DelegationServiceCoverageTest                $test Records the finds.
			 */
			public function __construct(private array $byId, private DelegationServiceCoverageTest $test) {
			}

			/**
			 * Answers from the map.
			 *
			 * @param int|string                                          $id            The id.
			 * @param ObjectFindOptions|PublishedObjectFindOptions|null $options       Unused.
			 * @param bool                                                $_rbac         Unused.
			 * @param bool                                                $_multitenancy Unused.
			 *
			 * @return ObjectEntity|null
			 */
			public function find(
				int|string $id,
				ObjectFindOptions|PublishedObjectFindOptions|null $options = null,
				bool $_rbac = true,
				bool $_multitenancy = true
			): ?ObjectEntity {
				$this->test->finds[] = (string)$id;
				$found = ($this->byId[(string)$id] ?? null);
				if ($found instanceof RuntimeException) {
					throw $found;
				}

				return $found;
			}
		};
	}//end objectService()

	/**
	 * An agent fixture.
	 *
	 * @param string               $uuid    The uuid.
	 * @param array<string, mixed> $payload Overrides.
	 *
	 * @return ObjectEntity
	 */
	private static function agent(string $uuid, array $payload=[]): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setOrganisation('org-x');
		$entity->setObject(array_merge(['name' => $uuid, 'delegationAllowlist' => [], 'requiresApproval' => false, 'provider' => '', 'model' => ''], $payload));
		return $entity;
	}//end agent()

	/**
	 * The service under test.
	 *
	 * @param ObjectService             $objects  The object service.
	 * @param DelegationContext         $context  The call stack.
	 * @param ScheduleService|null      $schedule Runs the target.
	 * @param BudgetService|null        $budget   The budget gate.
	 * @param EffectiveModelPolicy|null $policy   The model policy.
	 * @param AuditTrailMapper|null     $audit    The audit writer.
	 * @param ParallelDelegation|null   $parallel Parallel support.
	 *
	 * @return DelegationService
	 */
	private function service(
		ObjectService $objects,
		DelegationContext $context,
		?ScheduleService $schedule=null,
		?BudgetService $budget=null,
		?EffectiveModelPolicy $policy=null,
		?AuditTrailMapper $audit=null,
		?ParallelDelegation $parallel=null,
	): DelegationService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnArgument(2);
		if ($audit === null) {
			$audit = $this->createMock(AuditTrailMapper::class);
			$audit->method('recordObjectEvent')->willReturnCallback(static fn (ObjectAuditEvent $event): AuditTrail => new AuditTrail());
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new DelegationService(
			$objects,
			$appConfig,
			$context,
			$policy ?? $this->createMock(EffectiveModelPolicy::class),
			$schedule ?? $this->createMock(ScheduleService::class),
			$budget ?? $this->createMock(BudgetService::class),
			$audit,
			new RedactionService($this->createMock(IConfig::class)),
			$session,
			$this->logger,
			parallel: $parallel,
		);
	}//end service()

	/**
	 * A schedule service whose run answers the given text.
	 *
	 * @param string $answer The answer.
	 *
	 * @return ScheduleService
	 */
	private function answering(string $answer): ScheduleService {
		$schedule = $this->createMock(ScheduleService::class);
		$schedule->method('runAgentAsOwner')->willReturn($answer);
		$schedule->method('getLastRunId')->willReturn('run-sub');
		return $schedule;
	}//end answering()

	/**
	 * A context with the caller's frame.
	 *
	 * @return DelegationContext
	 */
	private static function callerContext(): DelegationContext {
		$context = new DelegationContext();
		$context->push(runId: 'run-a', agentId: 'agent-a', organisation: 'org-x', anchor: null);
		return $context;
	}//end callerContext()

	/**
	 * Failing budget warnings and a failing audit write are logged and the delegation still answers;
	 * a target whose model the policy allows passes, and a non-list tool grant stays at instance reach.
	 *
	 * @return void
	 */
	public function testFailingSideEffectsAreLoggedAndTheDelegationAnswers(): void {
		$budget = $this->createMock(BudgetService::class);
		$budget->method('checkAndDeliverWarnings')->willThrowException(new RuntimeException('mail down'));
		$budget->method('isBlocked')->willReturn(false);
		$policy = $this->createMock(EffectiveModelPolicy::class);
		$policy->expects($this->once())->method('isAllowed')->with('org-x', 'openai', 'gpt-5')->willReturn(true);
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willThrowException(new RuntimeException('db gone'));

		$service = $this->service(
			objects: $this->objectService([
				'agent-a' => self::agent('agent-a', ['delegationAllowlist' => ['agent-b']]),
				'agent-b' => self::agent('agent-b', ['provider' => 'openai', 'model' => 'gpt-5', 'tools' => 'not-a-list']),
			]),
			context: self::callerContext(),
			schedule: $this->answering(answer: 'gedaan'),
			budget: $budget,
			policy: $policy,
			audit: $audit
		);

		$result = $service->delegate(callerAgentId: 'agent-a', targetAgentId: 'agent-b', task: 'doe het');

		$this->assertSame('gedaan', $result['result'] ?? null);
		$this->assertSame('instance', $result['effectiveReach'] ?? null);
		$this->assertCount(2, $this->warnings);
		$this->assertStringContainsString('budget soft-threshold check failed: mail down', $this->warnings[0]);
		$this->assertStringContainsString('could not write delegation audit for agent agent-b: db gone', $this->warnings[1]);
	}//end testFailingSideEffectsAreLoggedAndTheDelegationAnswers()

	/**
	 * A caller without an id is never looked up, and a lookup that throws is logged as unresolved.
	 *
	 * @return void
	 */
	public function testUnresolvableAgentsAreRefused(): void {
		$service = $this->service(objects: $this->objectService(['agent-a' => new RuntimeException('register offline')]), context: self::callerContext());

		$this->assertArrayHasKey('error', $service->delegate(callerAgentId: '', targetAgentId: 'agent-b', task: 'x'));
		$this->assertSame([], $this->finds, 'An empty id is never looked up.');

		$this->assertArrayHasKey('error', $service->delegate(callerAgentId: 'agent-a', targetAgentId: 'agent-b', task: 'x'));
		$this->assertSame(['agent-a'], $this->finds);
		$this->assertSame(['Hermiq delegation could not resolve object agent-a: register offline'], $this->warnings);
	}//end testUnresolvableAgentsAreRefused()

	/**
	 * A stored part with an anchor resolves that anchor before it runs.
	 *
	 * @return void
	 */
	public function testAStoredPartResolvesItsAnchor(): void {
		$runs = new DelegatedRunsDouble();
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnArgument(2);
		$parallel = new ParallelDelegation(
			store: new DelegatedRunStore(objectService: $runs->objectService(test: $this), locking: $this->createMock(ILockingProvider::class), clock: $runs->clock(test: $this)),
			jobList: $this->createMock(IJobList::class),
			clock: $runs->clock(test: $this),
			appConfig: $appConfig
		);
		$anchor = self::agent('anchor-1');
		$service = $this->service(
			objects: $this->objectService(['anchor-1' => $anchor]),
			context: new DelegationContext(),
			schedule: $this->answering(answer: 'klaar'),
			parallel: $parallel
		);
		$id = $parallel->store()->queue(record: ['parentRunId' => '', 'anchorId' => 'anchor-1', 'targetAgentId' => 'agent-b', 'task' => 'x', 'owner' => 'alice']);

		$this->assertTrue($service->runStoredPart(delegatedRunId: $id, claimant: 'worker'));

		$this->assertSame(['anchor-1'], $this->finds);
		$this->assertSame('done', $runs->records[$id]['state']);
	}//end testAStoredPartResolvesItsAnchor()
}//end class
