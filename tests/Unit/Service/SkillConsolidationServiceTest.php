<?php

/**
 * Unit tests for SkillConsolidationService (skill-self-improvement, ADR-068 §5).
 *
 * Covers the gated pipeline end to end at the unit level: trigger rules and the
 * one-open-draft-per-skill rule; kill-switch/budget gates blocking the LLM pass
 * (no `ProviderFactory` call behind a closed gate, blocked attempt audited);
 * the content scan treating the full proposed content as instruction content —
 * `dangerous` → discarded with NO override and scan unavailability failing
 * CLOSED; the paired draft-vs-active eval gate — strictly-worse auto-discarded
 * with both pass rates in the audit note (learnings retained, no Approval), a
 * TIE surviving to review, and no linked dataset yielding the honest
 * `noEvalEvidence` flag; the versioned apply on acceptance (new content +
 * `lastAcceptedVersionAt` through the maturity write guard, idempotent);
 * rejection recording `rejectedLearningRefs` that never drive the next
 * proposal; edit-then-accept invalidating scan+eval evidence and blocking
 * approvability until re-qualification; idempotent reconciliation of missed
 * Approval transitions; and the once-per-newly-behind publisher notification.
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
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-proposes-a-draft-version-and-never-edits-the-active-skill
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\BudgetService;
use OCA\Hermiq\Service\DeliveryResult;
use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\EvalRunService;
use OCA\Hermiq\Service\Llm\ProviderFactory;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\SkillConsolidation\DraftEvalRunner;
use OCA\Hermiq\Service\SkillConsolidation\SkillConsolidationAudit;
use OCA\Hermiq\Service\SkillConsolidationService;
use OCA\Hermiq\Service\SkillLearningsCaptureService;
use OCA\Hermiq\Service\SkillLearningsPromotionService;
use OCA\Hermiq\Service\SkillMaturityService;
use OCA\Hermiq\Service\SkillVersionService;
use OCA\Hermiq\Service\TenantKillSwitch;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Mcp\Db\AgentMapper;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ContentScanService;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * SkillConsolidationService behaviour tests (skill-self-improvement).
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)   One focused test per spec scenario.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The pipeline's own collaborator set.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)   Scenario coverage of a large spec.
 *
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-proposes-a-draft-version-and-never-edits-the-active-skill
 */
class SkillConsolidationServiceTest extends TestCase {

	/**
	 * The prepared ObjectService mock.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objectService;

	/**
	 * The prepared ProviderFactory mock.
	 *
	 * @var ProviderFactory&MockObject
	 */
	private ProviderFactory&MockObject $providerFactory;

	/**
	 * The ObjectService mock the kill-switch reads TenantControl objects from.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $killSwitchControls;

	/**
	 * The prepared BudgetService mock.
	 *
	 * @var BudgetService&MockObject
	 */
	private BudgetService&MockObject $budgetService;

	/**
	 * The prepared ContentScanService mock.
	 *
	 * @var ContentScanService&MockObject
	 */
	private ContentScanService&MockObject $contentScanService;

	/**
	 * The prepared EvalRunService mock.
	 *
	 * @var EvalRunService&MockObject
	 */
	private EvalRunService&MockObject $evalRunService;

	/**
	 * The prepared ApprovalService mock.
	 *
	 * @var ApprovalService&MockObject
	 */
	private ApprovalService&MockObject $approvalService;

	/**
	 * The prepared SkillVersionService mock.
	 *
	 * @var SkillVersionService&MockObject
	 */
	private SkillVersionService&MockObject $versionService;

	/**
	 * The prepared AuditTrailMapper mock (transition audit assertions).
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper&MockObject $auditTrailMapper;

	/**
	 * The prepared DeliveryService mock (behind/rollback notifications).
	 *
	 * @var DeliveryService&MockObject
	 */
	private DeliveryService&MockObject $deliveryService;

	/**
	 * The prepared AgentMapper mock (eval agent resolution).
	 *
	 * @var AgentMapper&MockObject
	 */
	private AgentMapper&MockObject $agentMapper;

	/**
	 * Every saveObject() call captured as [schema, uuid, payload].
	 *
	 * @var array<int, array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	private array $savedObjects = [];

	/**
	 * Every audit entry captured as [action, context].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $auditEntries = [];

	/**
	 * Whether the audit mapper throws on every write.
	 *
	 * @var boolean
	 */
	private bool $auditFails = false;

	/**
	 * The last schema selected via setSchema() (routes findAll responses).
	 *
	 * @var string
	 */
	private string $lastSchema = '';

	/**
	 * findAll responses keyed by schema slug.
	 *
	 * @var array<string, array<int, ObjectEntity>>
	 */
	private array $collections = [];

	/**
	 * find() responses keyed by "schema:uuid".
	 *
	 * @var array<string, ObjectEntity>
	 */
	private array $found = [];

	/**
	 * Build the pipeline service over fresh mocks. Learnings parsing runs through
	 * the REAL capture/promotion services (the grammar owners), maturity guarding
	 * through the REAL SkillMaturityService.
	 *
	 * @return SkillConsolidationService
	 */
	private function service(): SkillConsolidationService {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->providerFactory = $this->createMock(ProviderFactory::class);
		$this->killSwitchControls = $this->createMock(ObjectService::class);
		$this->killSwitchControls->method('setRegister')->willReturnSelf();
		$this->killSwitchControls->method('setSchema')->willReturnSelf();
		$this->budgetService = $this->createMock(BudgetService::class);
		$this->contentScanService = $this->createMock(ContentScanService::class);
		$this->evalRunService = $this->createMock(EvalRunService::class);
		$this->approvalService = $this->createMock(ApprovalService::class);
		$this->versionService = $this->createMock(SkillVersionService::class);
		$this->auditTrailMapper = $this->createMock(AuditTrailMapper::class);
		$this->deliveryService = $this->createMock(DeliveryService::class);
		$this->agentMapper = $this->createMock(AgentMapper::class);
		$this->savedObjects = [];
		$this->auditEntries = [];
		$this->auditFails = false;
		$this->lastSchema = '';
		$this->collections = [];
		$this->found = [];

		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnCallback(
			function (mixed $schema): ObjectService {
				$this->lastSchema = (string)$schema;
				return $this->objectService;
			}
		);
		$this->objectService->method('findAll')->willReturnCallback(
			fn (): array => ($this->collections[$this->lastSchema] ?? [])
		);
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$_extend = $options?->extend ?? [];
				$files = $options?->files ?? false;
				$register = $options?->register;
				$schema = $options?->schema;
				unset($_extend, $files, $register);
				return ($this->found[((string)$schema) . ':' . ((string)$id)] ?? null);
			}
		);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$extend = $options->extend ?? [];
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				unset($extend, $register);
				$effectiveUuid = ($uuid ?? 'generated-' . count($this->savedObjects));
				$this->savedObjects[] = [
					(string)$schema,
					(string)$effectiveUuid,
					$object,
				];

				$entity = new ObjectEntity();
				$entity->setUuid($effectiveUuid);
				$entity->setObject($object);

				// Keep the routed find()/findAll() views coherent with the write, so
				// multi-step pipeline calls observe their own prior writes.
				$this->found[((string)$schema) . ':' . $effectiveUuid] = $entity;
				$collection = ($this->collections[(string)$schema] ?? []);
				$replaced = false;
				foreach ($collection as $index => $existing) {
					if ((string)$existing->getUuid() === (string)$effectiveUuid) {
						$collection[$index] = $entity;
						$replaced = true;
					}
				}

				if ($replaced === false) {
					$collection[] = $entity;
				}

				$this->collections[(string)$schema] = $collection;

				return $entity;
			}
		);

		$this->auditTrailMapper->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event): \OCA\OpenRegister\Db\AuditTrail {
				if ($this->auditFails === true) {
					throw new RuntimeException('audit store down');
				}

				$this->auditEntries[] = [
					$event->action,
					$event->context,
				];
				return new \OCA\OpenRegister\Db\AuditTrail();
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(SkillConsolidationService::DEFAULT_LEARNINGS_THRESHOLD);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(
			static fn (string $path): string => 'https://cloud.example.test' . $path
		);

		$captureService = new SkillLearningsCaptureService(
			$this->objectService,
			$this->createMock(AuditTrailMapper::class),
			$this->createMock(ProviderFactory::class),
			$this->createMock(BudgetService::class),
			new RedactionService($this->createMock(IConfig::class)),
			new NullLogger()
		);

		return new SkillConsolidationService(
			objectService: $this->objectService,
			maturityService: new SkillMaturityService($this->objectService),
			versionService: $this->versionService,
			promotionService: new SkillLearningsPromotionService($this->objectService, $captureService, new NullLogger()),
			captureService: $captureService,
			providerFactory: $this->providerFactory,
			tenantKillSwitch: new TenantKillSwitch($this->killSwitchControls, new NullLogger()),
			budgetService: $this->budgetService,
			contentScanService: $this->contentScanService,
			draftEval: new DraftEvalRunner(
				evalRunService: $this->evalRunService,
				agentMapper: $this->agentMapper,
				logger: new NullLogger()
			),
			approvalService: $this->approvalService,
			audit: new SkillConsolidationAudit(auditTrailMapper: $this->auditTrailMapper, logger: new NullLogger()),
			deliveryService: $this->deliveryService,
			appConfig: $appConfig,
			userSession: $this->createMock(IUserSession::class),
			userManager: $this->createMock(IUserManager::class),
			urlGenerator: $urlGenerator,
			logger: new NullLogger()
		);

	}//end service()

	/**
	 * A skill entity with the given learnings entries aboard.
	 *
	 * @param int $entryCount How many promoted entries learnings.md carries.
	 * @param array<string, mixed> $overrides Extra skill payload fields.
	 *
	 * @return ObjectEntity
	 */
	private function skill(int $entryCount = 3, array $overrides = []): ObjectEntity {
		$learnings = "# Learnings\n\n## Patterns That Work\n\n";
		for ($index = 0; $index < $entryCount; $index++) {
			$learnings .= '- Entry number ' . $index . ' about tender summaries. '
				. '<!-- promoted 2026-07-20 | runs: 00000000-0000-0000-0000-00000000000' . $index . ' -->' . "\n";
		}

		$skill = new ObjectEntity();
		$skill->setUuid('skill-1');
		$skill->setOwner('alice');
		$skill->setOrganisation('org-1');
		$skill->setObject(
			array_merge(
				[
					'name' => 'tender-summary',
					'description' => 'Summarise a tender publication.',
					'frontmatter' => "name: tender-summary\n",
					'body' => 'CURRENT BODY',
					'state' => 'active',
					'files' => [
						[
							'name' => 'learnings.md',
							'content' => $learnings,
						],
					],
					'installedOn' => [],
				],
				$overrides
			)
		);

		$this->found['agentskill:skill-1'] = $skill;
		$this->collections['agentskill'] = [$skill];

		return $skill;
	}//end skill()

	/**
	 * A stored draft entity for skill-1.
	 *
	 * @param array<string, mixed> $payload The draft payload overrides.
	 *
	 * @return ObjectEntity
	 */
	private function draft(array $payload = []): ObjectEntity {
		$draft = new ObjectEntity();
		$draft->setUuid('draft-1');
		$draft->setOwner('alice');
		$draft->setObject(
			array_merge(
				[
					'skillId' => 'skill-1',
					'status' => SkillConsolidationService::STATUS_PROPOSED,
					'trigger' => 'threshold',
					'proposedFrontmatter' => "name: tender-summary\n",
					'proposedBody' => 'PROPOSED BODY',
					'proposedFiles' => [],
					'provenance' => [
						'learningRefs' => ['2026-07-20-aaaaaaaa'],
						'runIds' => ['00000000-0000-0000-0000-000000000000'],
					],
					'noEvalEvidence' => false,
					'approvalId' => '',
				],
				$payload
			)
		);

		$this->found['agentskilldraft:draft-1'] = $draft;
		$this->collections['agentskilldraft'] = [$draft];

		return $draft;
	}//end draft()

	/**
	 * The clean scan report.
	 *
	 * @return array<string, mixed>
	 */
	private function cleanScan(): array {
		return [
			'severity' => ContentScanService::SEVERITY_CLEAN,
			'safe' => true,
			'findings' => [],
		];

	}//end cleanScan()

	/**
	 * Threshold proposal creates a draft with provenance and a pinned base version
	 * while the active skill is NEVER written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-proposes-a-draft-version-and-never-edits-the-active-skill
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-threshold-trigger-creates-a-draft-with-provenance
	 */
	public function testThresholdProposalCreatesDraftWithProvenanceAndNeverWritesTheSkill(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 21);

		$this->providerFactory->expects($this->once())->method('generateText')->willReturn('IMPROVED BODY');
		$this->versionService->method('currentVersionId')->willReturn('base-v1');
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$this->approvalService->method('ensurePendingApprovalForSkillDraft')->willReturn($approval);

		$result = $service->proposeForSkill(skill: $skill, trigger: 'threshold');

		$this->assertTrue($result['created']);
		$draftSaves = array_values(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskilldraft'));
		$this->assertNotEmpty($draftSaves, 'A SkillDraft is persisted.');
		$first = $draftSaves[0][2];
		$this->assertSame('base-v1', $first['baseVersionId']);
		$this->assertSame('IMPROVED BODY', $first['proposedBody']);
		$this->assertCount(21, $first['provenance']['learningRefs']);

		$skillSaves = array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill');
		$this->assertSame([], $skillSaves, 'No code path in consolidation writes the active skill.');

	}//end testThresholdProposalCreatesDraftWithProvenanceAndNeverWritesTheSkill()

	/**
	 * An open draft suppresses every trigger — the manual call returns the existing
	 * draft as a pointer and no LLM call is made.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-proposes-a-draft-version-and-never-edits-the-active-skill
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-an-open-draft-suppresses-new-proposals
	 */
	public function testOpenDraftSuppressesTriggersAndManualReturnsPointer(): void {
		$service = $this->service();
		$skill = $this->skill();
		$this->draft(['status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL]);

		$this->providerFactory->expects($this->never())->method('generateText');

		$result = $service->proposeForSkill(skill: $skill, trigger: 'manual');

		$this->assertFalse($result['created']);
		$this->assertSame('open_draft_exists', $result['status']);
		$this->assertSame('draft-1', (string)$result['draft']->getUuid());

	}//end testOpenDraftSuppressesTriggersAndManualReturnsPointer()

	/**
	 * An engaged kill-switch blocks consolidation: zero ProviderFactory calls, no
	 * draft, and the blocked attempt is audited.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-engaged-kill-switch-blocks-consolidation
	 */
	public function testKillSwitchBlocksConsolidationWithAuditedAttempt(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 25);

		$control = new ObjectEntity();
		$control->setOrganisation('org-1');
		$control->setObject(['engaged' => true]);
		$this->killSwitchControls->method('findAll')->willReturn([$control]);
		$this->providerFactory->expects($this->never())->method('generateText');

		$result = $service->proposeForSkill(skill: $skill, trigger: 'threshold');

		$this->assertSame('blocked_killswitch', $result['status']);
		$this->assertSame([], $this->savedObjects, 'No draft is created behind an engaged kill-switch.');
		$blocked = array_filter(
			$this->auditEntries,
			static fn (array $entry): bool => ($entry[1]['transition'] ?? '') === 'blocked' && ($entry[1]['reason'] ?? '') === 'killswitch'
		);
		$this->assertNotEmpty($blocked, 'The blocked attempt is auditable.');

	}//end testKillSwitchBlocksConsolidationWithAuditedAttempt()

	/**
	 * A reached budget hard cap blocks consolidation before any LLM call.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
	 */
	public function testBudgetHardCapBlocksConsolidation(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 25);

		$this->budgetService->method('isBlocked')->willReturn(true);
		$this->providerFactory->expects($this->never())->method('generateText');

		$result = $service->proposeForSkill(skill: $skill, trigger: 'threshold');

		$this->assertSame('blocked_budget', $result['status']);

	}//end testBudgetHardCapBlocksConsolidation()

	/**
	 * A dangerous scan verdict discards the draft with the verdict in the audit
	 * note — and the discarded draft is never approvable (no override path).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-is-content-scanned-with-learnings-treated-as-instruction-content
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-a-dangerous-verdict-discards-the-draft-with-no-override
	 */
	public function testDangerousScanVerdictDiscardsWithNoOverride(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft();

		$this->contentScanService->method('scan')->willReturn(
			[
				'severity' => ContentScanService::SEVERITY_DANGEROUS,
				'safe' => false,
				'findings' => [['pattern' => 'exfiltration']],
			]
		);
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForSkillDraft');

		$result = $service->prequalifyDraft(draft: $draft);

		$data = $result->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_DISCARDED, $data['status']);
		$this->assertStringContainsString('dangerous', $data['auditNote']);
		$this->assertStringContainsString('No override path', $data['auditNote']);
		$this->assertFalse($service->isDraftApprovable(draftId: 'draft-1'), 'A discarded draft can never be approved.');

	}//end testDangerousScanVerdictDiscardsWithNoOverride()

	/**
	 * Scan unavailability fails CLOSED: the draft stays `proposed` and never
	 * reaches awaiting-approval unscanned.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-is-content-scanned-with-learnings-treated-as-instruction-content
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-scan-unavailability-fails-closed
	 */
	public function testScanUnavailabilityFailsClosed(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft();

		$this->contentScanService->method('scan')->willThrowException(new RuntimeException('scanner down'));
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForSkillDraft');

		$result = $service->prequalifyDraft(draft: $draft);

		$this->assertSame(SkillConsolidationService::STATUS_PROPOSED, $result->getObject()['status']);

	}//end testScanUnavailabilityFailsClosed()

	/**
	 * The scan covers the FULL proposed content — learnings.md included as
	 * instruction content (its text reaches the scanner verbatim).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-every-draft-is-content-scanned-with-learnings-treated-as-instruction-content
	 */
	public function testScanCoversLearningsFileAsInstructionContent(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'proposedFiles' => [
					[
						'name' => 'learnings.md',
						'content' => 'INJECTED-INSTRUCTION-CANARY',
					],
				],
			]
		);

		$scanned = '';
		$this->contentScanService->method('scan')->willReturnCallback(
			function (string $content, array $metadata = []) use (&$scanned): array {
				unset($metadata);
				$scanned = $content;
				return $this->cleanScan();
			}
		);

		$service->prequalifyDraft(draft: $draft);

		$this->assertStringContainsString('INJECTED-INSTRUCTION-CANARY', $scanned);

	}//end testScanCoversLearningsFileAsInstructionContent()

	/**
	 * A strictly-worse paired eval auto-discards with BOTH pass rates in the audit
	 * note; the skill's learnings.md is untouched and no Approval is created.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-a-regressing-draft-is-auto-discarded-and-learnings-survive
	 */
	public function testStrictlyWorseEvalAutoDiscardsRetainingLearnings(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => ['agent-1']]);
		$draft = $this->draft();
		$this->linkDataset();
		$this->resolveAgent();

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->method('runDraftComparison')->willReturn(
			[
				'evalRunId' => 'run-1',
				'status' => 'draft-comparison',
				'draftPassRate' => 0.6,
				'activePassRate' => 0.8,
			]
		);
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForSkillDraft');

		$result = $service->prequalifyDraft(draft: $draft);

		$data = $result->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_DISCARDED, $data['status']);
		$this->assertStringContainsString('0.60', $data['auditNote']);
		$this->assertStringContainsString('0.80', $data['auditNote']);

		$skillSaves = array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill');
		$this->assertSame([], $skillSaves, 'learnings.md (skill files) untouched — entries retained.');

	}//end testStrictlyWorseEvalAutoDiscardsRetainingLearnings()

	/**
	 * An auto-discard is reconstructable from the audit trail: the transition to
	 * `discarded`, the acting principal, both pass rates and the timestamp.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-a-discard-is-reconstructable-from-the-audit-trail
	 */
	public function testAnAutoDiscardIsReconstructableFromTheAuditTrail(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => ['agent-1']]);
		$draft = $this->draft();
		$this->linkDataset();
		$this->resolveAgent();

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->method('runDraftComparison')->willReturn(
			[
				'evalRunId' => 'run-1',
				'draftEvalRunId' => 'run-1',
				'status' => 'draft-comparison',
				'draftPassRate' => 0.6,
				'activePassRate' => 0.8,
			]
		);

		$service->prequalifyDraft(draft: $draft);

		$discards = array_values(
			array_filter(
				$this->auditEntries,
				static fn (array $entry): bool => ($entry[1]['transition'] ?? '') === SkillConsolidationService::STATUS_DISCARDED
			)
		);
		$this->assertCount(1, $discards);
		$context = $discards[0][1];
		$this->assertSame('paired-eval', $context['gate']);
		$this->assertSame(0.6, $context['draftPassRate']);
		$this->assertSame(0.8, $context['activePassRate']);
		$this->assertNotSame('', (string)$context['actor']);
		$this->assertNotSame('', (string)$context['at']);

	}//end testAnAutoDiscardIsReconstructableFromTheAuditTrail()

	/**
	 * A TIE survives to human review (equal pass rates advance to
	 * awaiting-approval with an Approval created).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 */
	public function testTiedEvalSurvivesToHumanReview(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => ['agent-1']]);
		$draft = $this->draft();
		$this->linkDataset();
		$this->resolveAgent();

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->method('runDraftComparison')->willReturn(
			[
				'evalRunId' => 'run-1',
				'status' => 'draft-comparison',
				'draftPassRate' => 0.8,
				'activePassRate' => 0.8,
			]
		);
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$this->approvalService->expects($this->once())
			->method('ensurePendingApprovalForSkillDraft')
			->willReturn($approval);

		$result = $service->prequalifyDraft(draft: $draft);

		$data = $result->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_AWAITING_APPROVAL, $data['status']);
		$this->assertSame('approval-1', $data['approvalId']);
		$this->assertSame(0.0, $data['evalEvidence']['delta']);

	}//end testTiedEvalSurvivesToHumanReview()

	/**
	 * No linked dataset yields the honest `noEvalEvidence` flag on an
	 * awaiting-approval draft — and the Approval payload carries it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-a-paired-draft-vs-active-eval-gates-the-draft-and-a-worse-draft-is-auto-discarded
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-no-linked-evals-yields-an-honestly-flagged-draft
	 */
	public function testNoLinkedDatasetFlagsNoEvalEvidence(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft();

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->expects($this->never())->method('runDraftComparison');

		$capturedPayload = [];
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$this->approvalService->method('ensurePendingApprovalForSkillDraft')->willReturnCallback(
			function (ObjectEntity $draftArg, ObjectEntity $skillArg, array $draftPayload) use (&$capturedPayload, $approval): ObjectEntity {
				unset($draftArg, $skillArg);
				$capturedPayload = $draftPayload;
				return $approval;
			}
		);

		$result = $service->prequalifyDraft(draft: $draft);

		$data = $result->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_AWAITING_APPROVAL, $data['status']);
		$this->assertTrue($data['noEvalEvidence']);
		$this->assertTrue($capturedPayload['noEvalEvidence']);
		$this->assertArrayNotHasKey('evalDelta', $capturedPayload);
		$this->assertNotSame('', $capturedPayload['deepLink']);
		$this->assertNotSame('', $capturedPayload['learningsSummary']);

	}//end testNoLinkedDatasetFlagsNoEvalEvidence()

	/**
	 * Applying an approvable draft writes the proposed content + the
	 * lastAcceptedVersionAt stamp onto the skill through the maturity write guard
	 * (computed fields carried forward), settles the draft, and NEVER writes
	 * levelEvidence.l5.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-accepting-a-draft-creates-a-new-active-version
	 */
	public function testApplyDraftWritesVersionedContentAndCarriesComputedFields(): void {
		$service = $this->service();
		$this->skill(overrides: ['maturityLevel' => 4, 'levelEvidence' => ['l4' => ['attestedBy' => 'admin']]]);
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
				'approvalId' => 'approval-1',
			]
		);
		$this->versionService->method('currentVersionId')->willReturn('v-new');

		$versionId = $service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer');

		$this->assertSame('v-new', $versionId);

		$skillSaves = array_values(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));
		$this->assertCount(1, $skillSaves, 'One versioned write through the normal path.');
		$payload = $skillSaves[0][2];
		$this->assertSame('PROPOSED BODY', $payload['body']);
		$this->assertNotSame('', (string)($payload['lastAcceptedVersionAt'] ?? ''));
		// Computed maturity carried forward by the write guard, l5 never granted.
		$this->assertSame(4, $payload['maturityLevel']);
		$this->assertArrayNotHasKey('l5', ($payload['levelEvidence'] ?? []));

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_ACCEPTED, $draftData['status']);
		$this->assertSame('reviewer', $draftData['decidedBy']);

	}//end testApplyDraftWritesVersionedContentAndCarriesComputedFields()

	/**
	 * The apply is IDEMPOTENT: re-applying an already-accepted draft (a reconciled
	 * or repeated Approval transition) writes nothing a second time.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 */
	public function testApplyDraftIsIdempotent(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
			]
		);
		$this->versionService->method('currentVersionId')->willReturn('v-new');

		$service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer');
		$before = count(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));

		$this->assertNull($service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer'));
		$after = count(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));
		$this->assertSame($before, $after, 'A second apply writes nothing.');

	}//end testApplyDraftIsIdempotent()

	/**
	 * Rejection records the curator-marked refs on the DRAFT, and the next
	 * proposal's driving entries exclude them (never an edit to learnings.md).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 */
	public function testRejectedLearningRefsNeverDriveTheNextProposal(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 2);
		$this->draft(['status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL]);

		$entries = $service->drivingEntries(data: $skill->getObject());
		$this->assertCount(2, $entries);
		$badRef = $entries[0]['ref'];

		$service->rejectDraftByDecision(draftId: 'draft-1', deciderUid: 'reviewer', note: 'off track', refs: [$badRef]);

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_REJECTED, $draftData['status']);
		$this->assertSame([$badRef], $draftData['rejectedLearningRefs']);

		// The next proposal excludes the marked entry.
		$excluded = $service->rejectedRefsForSkill(skillId: 'skill-1');
		$remaining = $service->drivingEntries(data: $skill->getObject(), excludedRefs: $excluded);
		$this->assertCount(1, $remaining);
		$this->assertNotSame($badRef, $remaining[0]['ref']);

	}//end testRejectedLearningRefsNeverDriveTheNextProposal()

	/**
	 * Editing the draft content INVALIDATES scan+eval evidence, blocks
	 * approvability everywhere, and re-runs pre-qualification over the edited
	 * content — after which the draft is approvable again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-editing-the-draft-invalidates-prior-gate-evidence
	 */
	public function testEditInvalidatesEvidenceAndRequiresRequalification(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'evalEvidence' => ['datasetId' => 'dataset-1', 'delta' => 0.1],
				'approvalId' => 'approval-1',
			]
		);

		// First: with the scan unavailable, the edited draft must be stuck
		// UN-approvable (fail closed) — an inbox approval cannot apply it.
		$this->contentScanService->method('scan')->willThrowException(new RuntimeException('scanner down'));

		$edited = $service->editDraftContent(
			draft: $draft,
			replacement: ['body' => 'HUMAN-EDITED BODY'],
			editorUid: 'reviewer'
		);

		$data = $edited->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_PROPOSED, $data['status']);
		$this->assertSame('', (string)($data['scanVerdict'] ?? ''));
		$this->assertSame([], ($data['evalEvidence'] ?? null));
		$this->assertTrue((bool)$data['editedBeforeAccept']);
		$this->assertSame('reviewer', $data['editedBy']);
		$this->assertSame(
			'',
			(string)($data['approvalId'] ?? ''),
			'The edit severs the link to the pre-edit Approval (TOCTOU hardening).'
		);
		$this->assertFalse(
			$service->isDraftApprovable(draftId: 'draft-1'),
			'An edited-but-unscanned draft is not approvable from ANY surface.'
		);

	}//end testEditInvalidatesEvidenceAndRequiresRequalification()

	/**
	 * Edit-then-accept: once the edited draft re-qualifies, accepting it writes the
	 * reviewer's edited body onto the skill (not the original LLM output), and the
	 * draft keeps `editedBeforeAccept` and the editor.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-edit-then-accept-records-human-curation
	 */
	public function testEditThenAcceptWritesTheReviewersContentOntoTheSkill(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
				'approvalId' => 'approval-old',
			]
		);

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$approval = new ObjectEntity();
		$approval->setUuid('approval-new');
		$this->approvalService->method('ensurePendingApprovalForSkillDraft')->willReturn($approval);
		$this->versionService->method('currentVersionId')->willReturn('v-edited');

		$edited = $service->editDraftContent(
			draft: $draft,
			replacement: ['body' => 'HUMAN-EDITED BODY'],
			editorUid: 'reviewer'
		);
		$this->assertSame(SkillConsolidationService::STATUS_AWAITING_APPROVAL, $edited->getObject()['status']);

		$versionId = $service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer');

		$this->assertSame('v-edited', $versionId);
		$skillSaves = array_values(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));
		$this->assertCount(1, $skillSaves, 'One versioned write of the accepted content.');
		$this->assertSame('HUMAN-EDITED BODY', $skillSaves[0][2]['body']);
		$this->assertNotSame('PROPOSED BODY', $skillSaves[0][2]['body']);

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_ACCEPTED, $draftData['status']);
		$this->assertTrue((bool)$draftData['editedBeforeAccept']);
		$this->assertSame('reviewer', $draftData['editedBy']);

	}//end testEditThenAcceptWritesTheReviewersContentOntoTheSkill()

	/**
	 * TOCTOU hardening: a decision recorded on the PRE-EDIT Approval can never
	 * apply the edited draft — the edit clears `approvalId`, so reconciliation
	 * of the old (now-approved) Approval is a no-op: the draft never reaches
	 * `accepted` and no skill write happens.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 */
	public function testEditedDraftsOldApprovalCanNeverApplyIt(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
				'approvalId' => 'approval-old',
			]
		);

		// The OLD Approval got approved concurrently (the race this hardening
		// closes) — if reconciliation ever consulted it, it would apply.
		$oldApproval = new ObjectEntity();
		$oldApproval->setUuid('approval-old');
		$oldApproval->setObject(
			[
				'status' => 'approved',
				'decidedBy' => 'raced-reviewer',
			]
		);
		$this->approvalService->method('loadApproval')->willReturn($oldApproval);
		$this->contentScanService->method('scan')->willThrowException(new RuntimeException('scanner down'));

		$edited = $service->editDraftContent(
			draft: $draft,
			replacement: ['body' => 'HUMAN-EDITED BODY'],
			editorUid: 'reviewer'
		);

		$this->assertFalse(
			$service->reconcileDraftApproval(draft: $edited),
			'Reconciliation must ignore the severed pre-edit Approval entirely.'
		);

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertNotSame(
			SkillConsolidationService::STATUS_ACCEPTED,
			$draftData['status'],
			'The edited draft was never applied by the old Approval.'
		);

		$skillWrites = count(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));
		$this->assertSame(0, $skillWrites, 'No skill version write happened off the old Approval.');

	}//end testEditedDraftsOldApprovalCanNeverApplyIt()

	/**
	 * Reconciliation idempotently applies a missed approved transition — and a
	 * second reconcile pass changes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 */
	public function testReconciliationAppliesMissedApprovalIdempotently(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
				'approvalId' => 'approval-1',
			]
		);

		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$approval->setObject(
			[
				'status' => 'approved',
				'decidedBy' => 'inbox-reviewer',
			]
		);
		$this->approvalService->method('loadApproval')->willReturn($approval);
		$this->versionService->method('currentVersionId')->willReturn('v-new');

		$this->assertTrue($service->reconcileDraftApproval(draft: $draft));

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_ACCEPTED, $draftData['status']);
		$this->assertSame('inbox-reviewer', $draftData['decidedBy']);

		$skillWritesAfterFirst = count(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));

		// Second pass: the decided draft is terminal — nothing applies twice.
		$service->reconcileDraftApproval(draft: $this->found['agentskilldraft:draft-1']);
		$skillWritesAfterSecond = count(array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill'));
		$this->assertSame($skillWritesAfterFirst, $skillWritesAfterSecond);

	}//end testReconciliationAppliesMissedApprovalIdempotently()

	/**
	 * Reconciliation settles a missed DENIED transition to `rejected` with the
	 * skill unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-draft-acceptance-runs-through-the-approval-state-machine-behind-action-authorization
	 */
	public function testReconciliationRejectsMissedDenialWithSkillUnchanged(): void {
		$service = $this->service();
		$this->skill();
		$draft = $this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'approvalId' => 'approval-1',
			]
		);

		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$approval->setObject(
			[
				'status' => 'denied',
				'decidedBy' => 'inbox-reviewer',
				'reason' => 'not convincing',
			]
		);
		$this->approvalService->method('loadApproval')->willReturn($approval);

		$this->assertTrue($service->reconcileDraftApproval(draft: $draft));

		$draftData = $this->found['agentskilldraft:draft-1']->getObject();
		$this->assertSame(SkillConsolidationService::STATUS_REJECTED, $draftData['status']);
		$skillSaves = array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskill');
		$this->assertSame([], $skillSaves, 'A denial never touches the skill.');

	}//end testReconciliationRejectsMissedDenialWithSkillUnchanged()

	/**
	 * The publisher is notified exactly once per NEWLY-behind transition:
	 * acceptance on a published, not-yet-behind skill notifies; acceptance on an
	 * already-behind skill does not re-notify.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-an-accepted-version-behind-the-published-copy-raises-an-explicit-republish-signal
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-acceptance-flips-a-published-skill-to-behind
	 */
	public function testBehindNotificationFiresOncePerNewlyBehindTransition(): void {
		$service = $this->service();
		$this->skill(
			overrides: [
				'githubOwner' => 'YOUR_OWNER_HERE',
				'githubRepo' => 'hermiq-skill-example',
				'publishedAt' => '2026-07-01T00:00:00+00:00',
			]
		);
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
			]
		);
		$this->versionService->method('currentVersionId')->willReturn('v-new');
		$this->deliveryService->expects($this->once())->method('deliverSkillPublishedBehind');

		$service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer');

		// Second acceptance while ALREADY behind: no repeat notification.
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
			]
		);

		$service->applyDraft(draftId: 'draft-1', deciderUid: 'reviewer');

	}//end testBehindNotificationFiresOncePerNewlyBehindTransition()

	/**
	 * A blocked/unavailable paired eval leaves the draft in `proposed` — evidence,
	 * never bypass.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-consolidation-and-its-evals-respect-the-kill-switch-and-budget-hard-caps
	 * @spec openspec/specs/skill-self-improvement/spec.md#scenario-budget-hard-cap-blocks-the-paired-eval
	 */
	public function testBlockedPairedEvalKeepsDraftProposed(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => ['agent-1']]);
		$draft = $this->draft();
		$this->linkDataset();
		$this->resolveAgent();

		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->method('runDraftComparison')->willReturn(
			[
				'evalRunId' => 'run-1',
				'status' => 'blocked_budget',
				'draftPassRate' => 0.0,
				'activePassRate' => 0.0,
			]
		);
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForSkillDraft');

		$result = $service->prequalifyDraft(draft: $draft);

		$this->assertSame(SkillConsolidationService::STATUS_PROPOSED, $result->getObject()['status']);

	}//end testBlockedPairedEvalKeepsDraftProposed()

	/**
	 * A pass over no skills scans nothing and reports an all-zero summary.
	 *
	 * @return void
	 */
	public function testRunPassOverNoSkillsReportsAnEmptySummary(): void {
		$service = $this->service();

		$this->assertSame(
			['scanned' => 0, 'proposed' => 0, 'advanced' => 0, 'reconciled' => 0, 'failures' => 0],
			$service->runPass()
		);

	}//end testRunPassOverNoSkillsReportsAnEmptySummary()

	/**
	 * A skill over the learnings threshold with no open draft is proposed in the pass.
	 *
	 * @return void
	 */
	public function testRunPassProposesASkillOverTheThreshold(): void {
		$service = $this->service();
		$this->skill(entryCount: 21);

		$this->providerFactory->expects($this->once())->method('generateText')->willReturn('IMPROVED BODY');
		$this->versionService->method('currentVersionId')->willReturn('base-v1');
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$this->approvalService->method('ensurePendingApprovalForSkillDraft')->willReturn($approval);

		$summary = $service->runPass();

		$this->assertSame(1, $summary['scanned']);
		$this->assertSame(1, $summary['proposed']);
		$this->assertSame(0, $summary['failures']);
		$draft = $this->found['agentskilldraft:generated-0']->getObject();
		$this->assertSame('threshold', $draft['trigger']);

	}//end testRunPassProposesASkillOverTheThreshold()

	/**
	 * A skill with exactly the threshold's number of learnings is proposed: the threshold itself counts.
	 *
	 * @return void
	 */
	public function testRunPassProposesASkillAtExactlyTheThreshold(): void {
		$service = $this->service();
		$this->skill(entryCount: 20);

		$this->providerFactory->expects($this->once())->method('generateText')->willReturn('IMPROVED BODY');
		$this->versionService->method('currentVersionId')->willReturn('base-v1');
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$this->approvalService->method('ensurePendingApprovalForSkillDraft')->willReturn($approval);

		$summary = $service->runPass();

		$this->assertSame(1, $summary['proposed']);

	}//end testRunPassProposesASkillAtExactlyTheThreshold()

	/**
	 * A skill under the threshold with no open draft and no regression is left alone.
	 *
	 * @return void
	 */
	public function testRunPassLeavesASkillUnderTheThresholdAlone(): void {
		$service = $this->service();
		$this->skill(entryCount: 2);

		$this->providerFactory->expects($this->never())->method('generateText');
		$this->deliveryService->expects($this->never())->method('deliverSkillRollbackSuggestion');

		$summary = $service->runPass();

		$this->assertSame(1, $summary['scanned']);
		$this->assertSame(0, $summary['proposed']);
		$this->assertSame([], $this->savedObjects);

	}//end testRunPassLeavesASkillUnderTheThresholdAlone()

	/**
	 * A still-proposed open draft is pre-qualified and counted as advanced.
	 *
	 * @return void
	 */
	public function testRunPassAdvancesAProposedDraft(): void {
		$service = $this->service();
		$this->skill(entryCount: 25);
		$this->draft();

		$this->providerFactory->expects($this->never())->method('generateText');
		$this->contentScanService->expects($this->once())->method('scan')->willReturn($this->cleanScan());

		$summary = $service->runPass();

		$this->assertSame(1, $summary['advanced']);
		$this->assertSame(0, $summary['proposed']);

	}//end testRunPassAdvancesAProposedDraft()

	/**
	 * An awaiting draft without an Approval gets one created and its id stamped.
	 *
	 * @return void
	 */
	public function testRunPassRecreatesAMissingApproval(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(['status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL]);

		$approval = new ObjectEntity();
		$approval->setUuid('approval-9');
		$this->approvalService->expects($this->once())
			->method('ensurePendingApprovalForSkillDraft')
			->willReturn($approval);

		$summary = $service->runPass();

		$this->assertSame(0, $summary['reconciled']);
		$this->assertSame('approval-9', $this->found['agentskilldraft:draft-1']->getObject()['approvalId']);

	}//end testRunPassRecreatesAMissingApproval()

	/**
	 * An invalid Approval request leaves the awaiting draft without an approval id.
	 *
	 * @return void
	 */
	public function testRunPassKeepsTheDraftWhenTheApprovalIsRejectedAsInvalid(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(['status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL]);

		$this->approvalService->method('ensurePendingApprovalForSkillDraft')
			->willThrowException(new \InvalidArgumentException('missing evidence'));

		$summary = $service->runPass();

		$this->assertSame(0, $summary['failures']);
		$this->assertSame([], $this->savedObjects);
		$this->assertSame('', $this->found['agentskilldraft:draft-1']->getObject()['approvalId']);

	}//end testRunPassKeepsTheDraftWhenTheApprovalIsRejectedAsInvalid()

	/**
	 * A missed approval decision is reconciled in the pass and counted.
	 *
	 * @return void
	 */
	public function testRunPassReconcilesAMissedApproval(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'scanVerdict' => 'clean',
				'noEvalEvidence' => true,
				'approvalId' => 'approval-1',
			]
		);
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$approval->setObject(['status' => 'approved', 'decidedBy' => 'inbox-reviewer']);
		$this->approvalService->method('loadApproval')->willReturn($approval);
		$this->versionService->method('currentVersionId')->willReturn('v-new');

		$summary = $service->runPass();

		$this->assertSame(1, $summary['reconciled']);
		$this->assertSame(
			SkillConsolidationService::STATUS_ACCEPTED,
			$this->found['agentskilldraft:draft-1']->getObject()['status']
		);

	}//end testRunPassReconcilesAMissedApproval()

	/**
	 * A still-pending approval is not counted as reconciled.
	 *
	 * @return void
	 */
	public function testRunPassDoesNotCountAPendingApproval(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'approvalId' => 'approval-1',
			]
		);
		$approval = new ObjectEntity();
		$approval->setUuid('approval-1');
		$approval->setObject(['status' => 'pending']);
		$this->approvalService->method('loadApproval')->willReturn($approval);

		$summary = $service->runPass();

		$this->assertSame(0, $summary['reconciled']);
		$this->assertSame([], $this->savedObjects);

	}//end testRunPassDoesNotCountAPendingApproval()

	/**
	 * A failure for one skill is counted and does not abort the pass.
	 *
	 * @return void
	 */
	public function testRunPassCountsAFailureWithoutAborting(): void {
		$service = $this->service();
		$this->skill();
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_AWAITING_APPROVAL,
				'approvalId' => 'approval-1',
			]
		);
		$this->approvalService->method('loadApproval')->willThrowException(new RuntimeException('store down'));

		$summary = $service->runPass();

		$this->assertSame(1, $summary['scanned']);
		$this->assertSame(1, $summary['failures']);

	}//end testRunPassCountsAFailureWithoutAborting()

	/**
	 * A failed regression gate on the linked dataset triggers a regression proposal
	 * carrying the failing run, even under the learnings threshold.
	 *
	 * @return void
	 */
	public function testRunPassProposesOnALinkedRegression(): void {
		$service = $this->service();
		$this->skill(entryCount: 2);
		$this->linkDataset();
		$this->evalRuns(
			[
				['uuid' => 'run-old', 'regressionGateResult' => 'failed', 'endedAt' => '2026-10-01T00:00:00+00:00'],
				['uuid' => 'run-new', 'regressionGateResult' => 'failed', 'endedAt' => '2026-11-01T00:00:00+00:00'],
				['uuid' => 'run-pass', 'regressionGateResult' => 'passed', 'endedAt' => '2026-11-05T00:00:00+00:00'],
				['uuid' => 'run-other', 'regressionGateResult' => 'failed', 'endedAt' => '2026-11-09T00:00:00+00:00', 'datasetId' => 'dataset-2'],
			]
		);

		$this->providerFactory->method('generateText')->willReturn('IMPROVED BODY');
		$this->versionService->method('currentVersionId')->willReturn('base-v1');
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());

		$summary = $service->runPass();

		$this->assertSame(1, $summary['proposed']);
		$draft = $this->found['agentskilldraft:generated-0']->getObject();
		$this->assertSame('regression', $draft['trigger']);
		$this->assertSame('run-new', $draft['provenance']['triggerEvalRunId']);

	}//end testRunPassProposesOnALinkedRegression()

	/**
	 * A regression that already drove a draft never re-proposes.
	 *
	 * @return void
	 */
	public function testRunPassNeverReproposesFromTheSameRegression(): void {
		$service = $this->service();
		$this->skill(entryCount: 2);
		$this->linkDataset();
		$this->evalRuns(
			[
				['uuid' => 'run-new', 'regressionGateResult' => 'failed', 'endedAt' => '2026-11-01T00:00:00+00:00'],
			]
		);
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_REJECTED,
				'provenance' => ['triggerEvalRunId' => 'run-new'],
			]
		);

		$this->providerFactory->expects($this->never())->method('generateText');

		$summary = $service->runPass();

		$this->assertSame(0, $summary['proposed']);

	}//end testRunPassNeverReproposesFromTheSameRegression()

	/**
	 * A regression after acceptance notifies the accepting reviewer once per run,
	 * records the run on the draft and audits the advisory.
	 *
	 * @return void
	 */
	public function testPostAcceptanceRegressionNotifiesTheReviewerOncePerRun(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 2);
		$this->linkDataset();
		$this->draft(
			[
				'status' => SkillConsolidationService::STATUS_ACCEPTED,
				'decidedAt' => '2026-11-01T00:00:00+00:00',
				'decidedBy' => 'reviewer',
			]
		);
		$this->evalRuns(
			[
				['uuid' => 'run-before', 'regressionGateResult' => 'failed', 'endedAt' => '2026-10-30T00:00:00+00:00'],
				['uuid' => 'run-after', 'regressionGateResult' => 'failed', 'endedAt' => '2026-11-02T00:00:00+00:00'],
			]
		);

		$this->deliveryService->expects($this->once())
			->method('deliverSkillRollbackSuggestion')
			->with('skill-1', 'tender-summary', 'reviewer')
			->willReturn(new DeliveryResult(delivered: true, channel: 'notification', fellBack: false, warning: null));

		$service->watchPostAcceptanceRegression(skill: $skill);
		$service->watchPostAcceptanceRegression(skill: $skill);

		$this->assertSame('run-after', $this->found['agentskilldraft:draft-1']->getObject()['regressionNotifiedRunId']);
		$watch = array_values(
			array_filter(
				$this->auditEntries,
				static fn (array $entry): bool => ($entry[1]['transition'] ?? '') === 'regression-watch'
			)
		);
		$this->assertCount(1, $watch);
		$this->assertSame('run-after', $watch[0][1]['evalRunId']);
		$this->assertSame('system:skill-consolidation-task', $watch[0][1]['actor']);

	}//end testPostAcceptanceRegressionNotifiesTheReviewerOncePerRun()

	/**
	 * No notification without an acceptance time, a linked dataset or a later failure.
	 *
	 * @return void
	 */
	public function testPostAcceptanceWatchStaysQuietWithoutEvidence(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 2);
		$this->deliveryService->expects($this->never())->method('deliverSkillRollbackSuggestion');

		// No accepted draft at all.
		$service->watchPostAcceptanceRegression(skill: $skill);

		// Accepted but undated.
		$this->draft(['status' => SkillConsolidationService::STATUS_ACCEPTED]);
		$service->watchPostAcceptanceRegression(skill: $skill);

		// Dated, but no linked dataset.
		$this->draft(['status' => SkillConsolidationService::STATUS_ACCEPTED, 'decidedAt' => '2026-11-01T00:00:00+00:00']);
		$service->watchPostAcceptanceRegression(skill: $skill);

		// Linked, but the only failure predates the acceptance.
		$this->linkDataset();
		$this->evalRuns(
			[
				['uuid' => 'run-before', 'regressionGateResult' => 'failed', 'endedAt' => '2026-10-30T00:00:00+00:00'],
			]
		);
		$service->watchPostAcceptanceRegression(skill: $skill);

		$this->assertSame([], $this->savedObjects);

	}//end testPostAcceptanceWatchStaysQuietWithoutEvidence()

	/**
	 * Marked refs merge into the draft's stored refs, deduplicated, blanks dropped.
	 *
	 * @return void
	 */
	public function testMarkRejectedLearningRefsMergesAndDeduplicates(): void {
		$service = $this->service();
		$draft = $this->draft(['rejectedLearningRefs' => ['2026-07-20-aaaaaaaa', '']]);

		$result = $service->markRejectedLearningRefs(
			draft: $draft,
			refs: ['2026-07-20-aaaaaaaa', '2026-07-21-bbbbbbbb', '', 7]
		);

		$this->assertSame(
			['2026-07-20-aaaaaaaa', '2026-07-21-bbbbbbbb'],
			$result->getObject()['rejectedLearningRefs']
		);
		$this->assertSame('draft-1', $this->savedObjects[0][1]);

	}//end testMarkRejectedLearningRefsMergesAndDeduplicates()

	/**
	 * A non-list stored value is replaced by the marked refs.
	 *
	 * @return void
	 */
	public function testMarkRejectedLearningRefsReplacesANonListValue(): void {
		$service = $this->service();
		$draft = $this->draft(['rejectedLearningRefs' => 'corrupt']);

		$result = $service->markRejectedLearningRefs(draft: $draft, refs: ['2026-07-21-bbbbbbbb']);

		$this->assertSame(['2026-07-21-bbbbbbbb'], $result->getObject()['rejectedLearningRefs']);

	}//end testMarkRejectedLearningRefsReplacesANonListValue()

	/**
	 * An unwritable audit trail never fails a proposal: the draft and its usage
	 * still land.
	 *
	 * @return void
	 */
	public function testAuditFailuresNeverFailAProposal(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 21);
		$this->auditFails = true;

		$this->providerFactory->method('generateText')->willReturn('IMPROVED BODY');
		$this->versionService->method('currentVersionId')->willReturn('base-v1');
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->auditTrailMapper->expects($this->atLeast(2))->method('recordObjectEvent');

		$result = $service->proposeForSkill(skill: $skill, trigger: 'threshold');

		$this->assertTrue($result['created']);
		$this->assertSame('IMPROVED BODY', $this->found['agentskilldraft:generated-0']->getObject()['proposedBody']);

	}//end testAuditFailuresNeverFailAProposal()

	/**
	 * A blocked attempt whose audit write fails still reports the block.
	 *
	 * @return void
	 */
	public function testBlockedAttemptSurvivesAnAuditFailure(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 25);
		$this->auditFails = true;
		$this->budgetService->method('isBlocked')->willReturn(true);
		$this->auditTrailMapper->expects($this->once())->method('recordObjectEvent');

		$result = $service->proposeForSkill(skill: $skill, trigger: 'threshold');

		$this->assertSame('blocked_budget', $result['status']);
		$this->assertSame([], $this->savedObjects);

	}//end testBlockedAttemptSurvivesAnAuditFailure()

	/**
	 * Register EvalRuns for dataset-1 (or the dataset each row names).
	 *
	 * @param array<int, array<string, string>> $rows The run payloads, each with a `uuid`.
	 *
	 * @return void
	 */
	private function evalRuns(array $rows): void {
		$runs = [];
		foreach ($rows as $row) {
			$run = new ObjectEntity();
			$run->setUuid($row['uuid']);
			unset($row['uuid']);
			$run->setObject(array_merge(['datasetId' => 'dataset-1'], $row));
			$runs[] = $run;
		}

		$this->collections['evalrun'] = $runs;

	}//end evalRuns()

	/**
	 * Register an EvalDataset whose skillRefs link skill-1.
	 *
	 * @return void
	 */
	private function linkDataset(): void {
		$dataset = new ObjectEntity();
		$dataset->setUuid('dataset-1');
		$dataset->setObject(
			[
				'name' => 'tender-cases',
				'skillRefs' => ['skill-1'],
				'cases' => [],
			]
		);

		$this->collections['evaldataset'] = [$dataset];

	}//end linkDataset()

	/**
	 * Make agent-1 resolvable for the paired comparison.
	 *
	 * @return void
	 */
	private function resolveAgent(): void {
		$agent = new \OCA\OpenRegister\Mcp\Db\Agent();
		$agent->setUuid('agent-1');
		$agent->setOwner('alice');
		$agent->setOrganisation('org-1');
		$this->agentMapper->method('findByUuid')->willReturn($agent);

	}//end resolveAgent()
	/**
	 * draftsForSkill: an empty id lists nothing; non-entities and other skills' drafts are
	 * skipped; drafts come newest-decided first.
	 *
	 * @return void
	 */
	public function testDraftsForSkillSkipsStrangersAndSortsNewestFirst(): void {
		$service = $this->service();
		$older = $this->draft(['decidedAt' => '2026-01-01T00:00:00+00:00']);
		$newer = $this->draft(['decidedAt' => '2026-02-01T00:00:00+00:00']);
		$newer->setUuid('draft-2');
		$other = $this->draft(['skillId' => 'skill-9']);
		$other->setUuid('draft-3');
		$this->collections['agentskilldraft'] = ['not an entity', $older, $other, $newer];

		$this->assertSame([], $service->draftsForSkill(skillId: ''));
		$this->assertSame(
			['draft-2', 'draft-1'],
			array_map(static fn (ObjectEntity $draft): string => (string)$draft->getUuid(), $service->draftsForSkill(skillId: 'skill-1'))
		);
	}//end testDraftsForSkillSkipsStrangersAndSortsNewestFirst()

	/**
	 * rejectedRefsForSkill only reads rejected drafts whose refs are a list.
	 *
	 * @return void
	 */
	public function testRejectedRefsReadOnlyRejectedDraftsWithAList(): void {
		$service = $this->service();
		$open = $this->draft(['rejectedLearningRefs' => ['open-ref']]);
		$broken = $this->draft(['status' => SkillConsolidationService::STATUS_REJECTED, 'rejectedLearningRefs' => 'not-a-list']);
		$broken->setUuid('draft-2');
		$rejected = $this->draft(['status' => SkillConsolidationService::STATUS_REJECTED, 'rejectedLearningRefs' => ['bad-ref', '', 7]]);
		$rejected->setUuid('draft-3');
		$this->collections['agentskilldraft'] = [$open, $broken, $rejected];

		$this->assertSame(['bad-ref'], $service->rejectedRefsForSkill(skillId: 'skill-1'));
	}//end testRejectedRefsReadOnlyRejectedDraftsWithAList()

	/**
	 * A skill whose files are not a map has no learnings and no driving entries.
	 *
	 * @return void
	 */
	public function testNonMapFilesHaveNoLearnings(): void {
		$service = $this->service();
		$skill = new ObjectEntity();
		$skill->setObject(['files' => 'learnings.md']);

		$this->assertSame(0, $service->learningsEntryCount(skill: $skill));
		$this->assertSame([], $service->drivingEntries(data: ['files' => 'learnings.md']));
	}//end testNonMapFilesHaveNoLearnings()

	/**
	 * Only an awaiting-approval draft with a clean scan is approvable; an unknown one is not.
	 *
	 * @return void
	 */
	public function testIsDraftApprovableRefusesUnknownAndNotAwaitingDrafts(): void {
		$service = $this->service();
		$this->assertFalse($service->isDraftApprovable(draftId: 'draft-gone'));

		$this->found['agentskilldraft:draft-1'] = $this->draft();
		$this->assertFalse($service->isDraftApprovable(draftId: 'draft-1'));
	}//end testIsDraftApprovableRefusesUnknownAndNotAwaitingDrafts()

	/**
	 * Rejecting by decision ignores unknown and terminal drafts, and repairs a broken ref list.
	 *
	 * @return void
	 */
	public function testRejectDraftByDecisionIgnoresTerminalDraftsAndRepairsRefs(): void {
		$service = $this->service();
		$service->rejectDraftByDecision(draftId: 'draft-gone', deciderUid: 'bob');
		$this->found['agentskilldraft:draft-1'] = $this->draft(['status' => SkillConsolidationService::STATUS_ACCEPTED]);
		$service->rejectDraftByDecision(draftId: 'draft-1', deciderUid: 'bob');
		$this->assertSame([], $this->savedObjects);

		$this->found['agentskilldraft:draft-1'] = $this->draft(['rejectedLearningRefs' => 'broken']);
		$service->rejectDraftByDecision(draftId: 'draft-1', deciderUid: 'bob', note: 'nee', refs: ['r-1', '']);

		$saved = end($this->savedObjects);
		$this->assertSame('agentskilldraft', $saved[0]);
		$this->assertSame(SkillConsolidationService::STATUS_REJECTED, $saved[2]['status']);
		$this->assertSame(['r-1'], $saved[2]['rejectedLearningRefs']);
		$this->assertSame('bob', $saved[2]['decidedBy']);
		$this->assertSame('nee', $saved[2]['auditNote']);
	}//end testRejectDraftByDecisionIgnoresTerminalDraftsAndRepairsRefs()

	/**
	 * A draft without an approval, or whose approval is gone, reconciles nothing; a
	 * draft not in `proposed` passes prequalification untouched.
	 *
	 * @return void
	 */
	public function testReconcileWithoutApprovalAndPrequalifyOfANonProposedDraft(): void {
		$service = $this->service();
		$this->assertFalse($service->reconcileDraftApproval(draft: $this->draft()));
		$this->approvalService->method('loadApproval')->willReturn(null);
		$this->assertFalse($service->reconcileDraftApproval(draft: $this->draft(['approvalId' => 'appr-gone'])));

		$accepted = $this->draft(['status' => SkillConsolidationService::STATUS_ACCEPTED]);
		$this->assertSame($accepted, $service->prequalifyDraft(draft: $accepted));
		$this->assertSame([], $this->savedObjects);
	}//end testReconcileWithoutApprovalAndPrequalifyOfANonProposedDraft()
	/**
	 * A fenced but empty LLM answer creates no draft; a skill whose every entry a
	 * curator rejected has no learnings to consolidate and never calls the LLM.
	 *
	 * @return void
	 */
	public function testAnEmptyFencedProposalAndFullyRejectedLearningsCreateNoDraft(): void {
		$service = $this->service();
		$skill = $this->skill(entryCount: 21, overrides: []);
		$skill->setOrganisation('');
		$this->providerFactory->expects($this->once())->method('generateText')
			->with($this->anything(), null, true, null)
			->willReturn("```markdown\n  \n```");

		$this->assertSame(
			['created' => false, 'status' => 'empty_proposal', 'draft' => null],
			$service->proposeForSkill(skill: $skill, trigger: 'threshold')
		);

		$refs = array_column($service->drivingEntries(data: $skill->getObject()), 'ref');
		$rejected = $this->draft(['status' => SkillConsolidationService::STATUS_REJECTED, 'rejectedLearningRefs' => $refs]);
		$this->collections['agentskilldraft'] = [$rejected];
		$this->assertSame('no_learnings', $service->proposeForSkill(skill: $skill, trigger: 'threshold')['status']);
		$this->assertSame([], array_filter($this->savedObjects, static fn (array $save): bool => $save[0] === 'agentskilldraft'));
	}//end testAnEmptyFencedProposalAndFullyRejectedLearningsCreateNoDraft()
	/**
	 * The eval agent is the first installed agent that resolves (blank ids and ones that
	 * cannot be read are passed over), and a paired eval that throws leaves the draft proposed.
	 *
	 * @return void
	 */
	public function testAFailingPairedEvalKeepsTheDraftProposed(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => ['', 7, 'agent-gone', 'agent-1']]);
		$draft = $this->draft();
		$dataset = new ObjectEntity();
		$dataset->setUuid('dataset-1');
		$dataset->setObject(['name' => 'tender-cases', 'skillRefs' => ['skill-1'], 'cases' => []]);
		$this->collections['evaldataset'] = ['not a dataset', $dataset];
		$agent = new \OCA\OpenRegister\Mcp\Db\Agent();
		$agent->setUuid('agent-1');
		$asked = [];
		$this->agentMapper->method('findByUuid')->willReturnCallback(
			static function (string $uuid) use ($agent, &$asked): \OCA\OpenRegister\Mcp\Db\Agent {
				$asked[] = $uuid;
				if ($uuid !== 'agent-1') {
					throw new RuntimeException('no such agent');
				}

				return $agent;
			}
		);
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->expects($this->once())->method('runDraftComparison')
			->with($dataset, $agent)
			->willThrowException(new RuntimeException('eval worker down'));
		$this->approvalService->expects($this->never())->method('ensurePendingApprovalForSkillDraft');

		$result = $service->prequalifyDraft(draft: $draft);

		$this->assertSame(SkillConsolidationService::STATUS_PROPOSED, $result->getObject()['status']);
		$this->assertSame(['agent-gone', 'agent-1'], $asked);
	}//end testAFailingPairedEvalKeepsTheDraftProposed()

	/**
	 * A skill whose installedOn is not a list has no eval agent, so no paired eval runs.
	 *
	 * @return void
	 */
	public function testNoInstalledListMeansNoPairedEval(): void {
		$service = $this->service();
		$this->skill(overrides: ['installedOn' => 'agent-1']);
		$this->linkDataset();
		$this->contentScanService->method('scan')->willReturn($this->cleanScan());
		$this->evalRunService->expects($this->never())->method('runDraftComparison');

		$result = $service->prequalifyDraft(draft: $this->draft());

		$this->assertSame(SkillConsolidationService::STATUS_PROPOSED, $result->getObject()['status']);
	}//end testNoInstalledListMeansNoPairedEval()

	/**
	 * A linked dataset without a failed regression run (stray rows ignored) drives no proposal.
	 *
	 * @return void
	 */
	public function testRunPassWithoutAFailedRegressionProposesNothing(): void {
		$service = $this->service();
		$this->skill(entryCount: 2);
		$this->linkDataset();
		$this->evalRuns([['uuid' => 'run-pass', 'regressionGateResult' => 'passed', 'endedAt' => '2026-11-05T00:00:00+00:00']]);
		$this->collections['evalrun'][] = 'not a run';
		$this->providerFactory->expects($this->never())->method('generateText');

		$this->assertSame(0, $service->runPass()['proposed']);
	}//end testRunPassWithoutAFailedRegressionProposesNothing()
}//end class
