<?php

/**
 * BudgetService edge paths: failing saves and owner lookups are logged and never
 * change a decision, and the read helpers handle empty input.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/multi-tenant-ops/spec.md#requirement-per-scope-budget-guardrails-soft-threshold-and-hard-cap
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTime;
use OCA\Hermiq\Service\AnalyticsService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\DeliveryService;
use OCA\OpenRegister\Contract\ObjectFindOptions as PublishedObjectFindOptions;
use OCA\OpenRegister\Contract\ObjectSaveOptions as PublishedObjectSaveOptions;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\OrganisationMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\BudgetService::class)]
#[UsesClass(\OCA\Hermiq\Service\BudgetLimits::class)]
#[UsesClass(\OCA\Hermiq\Service\BudgetScopes::class)]
#[UsesClass(\OCA\Hermiq\Service\BudgetPayloadRules::class)]
final class BudgetServiceCoverageTest extends TestCase {

	/**
	 * Warnings logged so far.
	 *
	 * @var list<string>
	 */
	private array $warnings = [];

	/**
	 * An object service reading from a schema map whose every save fails.
	 *
	 * @param array<string, list<mixed>> $bySchema Schema => objects.
	 *
	 * @return ObjectService
	 */
	private static function objectService(array $bySchema): ObjectService {
		return new class($bySchema) extends ObjectService {
			private ?string $schema = null;

			/**
			 * @param array<string, list<mixed>> $bySchema Schema => objects.
			 */
			public function __construct(private array $bySchema) {
			}

			/**
			 * @param mixed $register The register.
			 *
			 * @return static
			 */
			public function setRegister(mixed $register): static {
				return $this;
			}

			/**
			 * @param mixed $schema The schema.
			 *
			 * @return static
			 */
			public function setSchema(mixed $schema): static {
				$this->schema = (string)$schema;
				return $this;
			}

			/**
			 * @param array $config        Unused.
			 * @param bool  $_rbac         Unused.
			 * @param bool  $_multitenancy Unused.
			 *
			 * @return array
			 */
			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return ($this->bySchema[$this->schema] ?? []);
			}

			/**
			 * @param int|string                                          $id            The id.
			 * @param ObjectFindOptions|PublishedObjectFindOptions|null $options       The options.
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
				foreach (($this->bySchema[(string)$options?->schema] ?? []) as $object) {
					if ($object instanceof ObjectEntity && (string)$object->getUuid() === (string)$id) {
						return $object;
					}
				}

				return null;
			}

			/**
			 * Always fails.
			 *
			 * @param array|ObjectEntity                                $object        The object.
			 * @param ObjectSaveOptions|PublishedObjectSaveOptions $options       The options.
			 * @param bool                                              $_rbac         Unused.
			 * @param bool                                              $_multitenancy Unused.
			 *
			 * @return ObjectEntity
			 */
			public function saveObject(
				array|ObjectEntity $object,
				ObjectSaveOptions|PublishedObjectSaveOptions $options = new ObjectSaveOptions(),
				bool $_rbac = true,
				bool $_multitenancy = true
			): ObjectEntity {
				throw new RuntimeException('register is read-only');
			}
		};
	}//end objectService()

	/**
	 * A budget fixture.
	 *
	 * @param string               $organisation The organisation.
	 * @param array<string, mixed> $payload      Overrides.
	 *
	 * @return ObjectEntity
	 */
	private static function budget(string $organisation, array $payload=[]): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('b1');
		$entity->setOrganisation($organisation);
		$entity->setObject(
			array_merge(
				['scope' => 'organisation', 'agentId' => '', 'period' => 'monthly', 'tokenLimit' => 100000, 'eurLimit' => null, 'softThresholdPercent' => 80, 'enabled' => true, 'warnedPeriodKey' => '', 'lastHardBlockAt' => null],
				$payload
			)
		);
		return $entity;
	}//end budget()

	/**
	 * The schema map of one budget with one schedule that used the given tokens.
	 *
	 * @param ObjectEntity $budget The budget.
	 * @param int          $tokens The tokens used this period.
	 *
	 * @return array<string, list<mixed>>
	 */
	private static function usage(ObjectEntity $budget, int $tokens): array {
		$schedule = new ObjectEntity();
		$schedule->setUuid('s1');
		$schedule->setOrganisation((string)$budget->getOrganisation());
		$schedule->setObject(['agentId' => 'agent-1']);
		$run = new AuditTrail();
		$run->setAction('run');
		$run->setObjectUuid('s1');
		$run->setCreated(new DateTime('now'));
		$run->setChanged(['usage' => ['promptTokens' => $tokens, 'completionTokens' => 0]]);

		return ['agentbudget' => [$budget], 'schedule' => [$schedule], '__runs__' => [$run]];
	}//end usage()

	/**
	 * The service under test.
	 *
	 * @param array<string, list<mixed>> $bySchema The stored objects.
	 * @param OrganisationMapper|null    $orgs     The organisation mapper.
	 * @param DeliveryService|null       $delivery The delivery service.
	 *
	 * @return BudgetService
	 */
	private function service(array $bySchema, ?OrganisationMapper $orgs=null, ?DeliveryService $delivery=null): BudgetService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('');
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('findAll')->willReturn($bySchema['__runs__'] ?? []);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message): void {
				$this->warnings[] = $message;
			}
		);

		return new BudgetService(
			objectService: self::objectService(bySchema: $bySchema),
			auditTrailMapper: $audit,
			appConfig: $appConfig,
			organisationMapper: $orgs ?? $this->createMock(OrganisationMapper::class),
			deliveryService: $delivery ?? $this->createMock(DeliveryService::class),
			analyticsService: $this->createMock(AnalyticsService::class),
			logger: $logger,
		);
	}//end service()

	/**
	 * A hard cap still blocks when its block time cannot be stored.
	 *
	 * @return void
	 */
	public function testAFailedHardBlockRecordStillBlocks(): void {
		$service = $this->service(bySchema: self::usage(budget: self::budget(organisation: 'org-a'), tokens: 120000));

		$this->assertTrue($service->isBlocked(organisation: 'org-a'));
		$this->assertSame(['Hermiq could not persist lastHardBlockAt for budget b1: register is read-only'], $this->warnings);
	}//end testAFailedHardBlockRecordStillBlocks()

	/**
	 * A due warning whose owner cannot be resolved and whose period cannot be stored is
	 * logged and delivered to nobody.
	 *
	 * @return void
	 */
	public function testADueWarningWithoutAnOwnerIsNotDelivered(): void {
		$orgs = $this->createMock(OrganisationMapper::class);
		$orgs->expects($this->once())->method('findByUuid')->with('org-a')->willThrowException(new RuntimeException('no such org'));
		$delivery = $this->createMock(DeliveryService::class);
		$delivery->expects($this->never())->method('deliverBudgetWarning');

		$service = $this->service(bySchema: self::usage(budget: self::budget(organisation: 'org-a'), tokens: 90000), orgs: $orgs, delivery: $delivery);
		$service->checkAndDeliverWarnings(organisation: 'org-a');

		$this->assertSame(['Hermiq could not persist warnedPeriodKey for budget b1: register is read-only'], $this->warnings);
	}//end testADueWarningWithoutAnOwnerIsNotDelivered()

	/**
	 * A budget without an organisation has no owner to warn, and no organisation is looked up.
	 *
	 * @return void
	 */
	public function testABudgetWithoutAnOrganisationHasNoRecipient(): void {
		$orgs = $this->createMock(OrganisationMapper::class);
		$orgs->expects($this->never())->method('findByUuid');
		$budget = self::budget(organisation: '', payload: ['scope' => 'agent', 'agentId' => 'agent-1']);

		$service = $this->service(bySchema: self::usage(budget: $budget, tokens: 90000), orgs: $orgs);

		$this->assertTrue($service->statusForScope(organisation: '', agentId: 'agent-1')['softThresholdReached'], 'The warning is due.');
		$this->assertNull($service->recordWarningIfDue(budget: $budget));
	}//end testABudgetWithoutAnOrganisationHasNoRecipient()

	/**
	 * The caller's list skips anything that is not an object.
	 *
	 * @return void
	 */
	public function testTheListSkipsNonObjects(): void {
		$list = $this->service(bySchema: ['agentbudget' => ['junk', self::budget(organisation: 'org-a')]])->listForCaller();

		$this->assertCount(1, $list);
	}//end testTheListSkipsNonObjects()

	/**
	 * The status of an agent scope without a budget names the agent scope; with one it is configured.
	 *
	 * @return void
	 */
	public function testStatusForScope(): void {
		$status = $this->service(bySchema: ['agentbudget' => []])->statusForScope(organisation: 'org-a', agentId: 'agent-1');
		$this->assertSame('agent', $status['scope']);
		$this->assertSame('agent-1', $status['agentId']);
		$this->assertFalse($status['configured']);

		$status = $this->service(bySchema: self::usage(budget: self::budget(organisation: 'org-a'), tokens: 10))->statusForScope(organisation: 'org-a');
		$this->assertTrue($status['configured']);
		$this->assertFalse($status['hardCapReached']);
	}//end testStatusForScope()

	/**
	 * A dry-run still made a real LLM call: its tokens count toward the organisation's budget spend.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	public function testADryRunsTokensStillCountTowardTheBudget(): void {
		$budget = self::budget(organisation: 'org-a', payload: ['tokenLimit' => 100]);
		$bySchema = self::usage(budget: $budget, tokens: 60);
		$bySchema['__runs__'][0]->setChanged(['dryRun' => true, 'usage' => ['promptTokens' => 40, 'completionTokens' => 20]]);

		$status = $this->service(bySchema: $bySchema)->status(budget: $budget);

		$this->assertSame(60, $status['tokens']['used']);
		$this->assertSame(60.0, $status['tokens']['percent']);
	}//end testADryRunsTokensStillCountTowardTheBudget()

	/**
	 * An eval run's audit entry is anchored on the EvalRun itself, and its usage joins the organisation's sum with a schedule's:
	 * one entry for a plain run, one holding both halves of a paired run, one holding the three halves of a per-skill run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#scenario-eval-spend-rolls-into-the-organisation-s-budget-total
	 * @spec openspec/specs/agent-evals/spec.md#scenario-both-halves-tokens-land-in-one-budget-sum
	 * @spec openspec/specs/agent-evals/spec.md#scenario-per-skill-halves-all-land-in-one-budget-sum
	 */
	public function testEvalRunSpendJoinsTheOrganisationsBudgetSum(): void {
		$cases = ['one run' => [400, 400], 'both halves of a paired run' => [1900, 1900], 'three halves of a per-skill run' => [2700, 2700]];
		foreach ($cases as $label => [$tokens, $expected]) {
			$budget = self::budget(organisation: 'org-a', payload: ['tokenLimit' => 100000]);
			$bySchema = self::usage(budget: $budget, tokens: 0);
			$evalRun = new ObjectEntity();
			$evalRun->setUuid('eval-1');
			$evalRun->setOrganisation('org-a');
			$evalRun->setObject(['agentId' => 'agent-1']);
			$bySchema['evalrun'] = [$evalRun];
			$audit = new AuditTrail();
			$audit->setAction('run');
			$audit->setObjectUuid('eval-1');
			$audit->setCreated(new DateTime('now'));
			$audit->setChanged(['runId' => 'eval-1', 'usage' => ['promptTokens' => $tokens - 100, 'completionTokens' => 100]]);
			$bySchema['__runs__'][] = $audit;

			$status = $this->service(bySchema: $bySchema)->status(budget: $budget);

			$this->assertSame($expected, $status['tokens']['used'], $label);
		}

		$other = self::budget(organisation: 'org-b', payload: ['tokenLimit' => 100000]);
		$this->assertSame(0, $this->service(bySchema: $bySchema)->status(budget: $other)['tokens']['used'], 'Another organisation sees none of it.');
	}//end testEvalRunSpendJoinsTheOrganisationsBudgetSum()

	/**
	 * The tokens of a skill-capture pass count toward the budget window beside the run's own: the pass records its usage as a `run` entry tagged `runType: skill-capture`, and the status adds it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-capture-is-budget-gated-and-budget-counted
	 */
	public function testACapturePassTokensCountTowardTheBudgetWindow(): void {
		$budget = self::budget(organisation: 'org-a', payload: ['tokenLimit' => 100]);
		$bySchema = self::usage(budget: $budget, tokens: 60);
		$capture = clone $bySchema['__runs__'][0];
		$capture->setChanged(['runType' => 'skill-capture', 'runId' => 'run-1', 'usage' => ['promptTokens' => 25, 'completionTokens' => 10]]);
		$bySchema['__runs__'][] = $capture;

		$status = $this->service(bySchema: $bySchema)->status(budget: $budget);

		$this->assertSame(95, $status['tokens']['used']);
		$this->assertSame(95.0, $status['tokens']['percent']);
		$this->assertFalse($status['hardCapReached']);

		$over = self::usage(budget: $budget, tokens: 60);
		$capture->setChanged(['runType' => 'skill-capture', 'runId' => 'run-1', 'usage' => ['promptTokens' => 30, 'completionTokens' => 10]]);
		$over['__runs__'][] = $capture;
		$this->assertTrue($this->service(bySchema: $over)->status(budget: $budget)['hardCapReached'], 'A capture pass that takes the window to its limit blocks the scope like a run does.');
	}//end testACapturePassTokensCountTowardTheBudgetWindow()

	/**
	 * An empty budget id is never looked up.
	 *
	 * @return void
	 */
	public function testAnEmptyIdFindsNothing(): void {
		$this->assertNull($this->service(bySchema: ['agentbudget' => [self::budget(organisation: 'org-a', payload: [])]])->findById(budgetId: ''));
	}//end testAnEmptyIdFindsNothing()
}//end class
