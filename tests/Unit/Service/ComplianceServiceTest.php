<?php

/**
 * Unit tests for ComplianceService (compliance-control-packs).
 *
 * Covers the six evidenceSource dispatch branches (each reads only its one named
 * seam and returns satisfied/partial/unevidenced), the dashboard's per-framework
 * coverage/gap aggregation, the auditor's-pack export passing `exportAuditTrail()`
 * through unmodified, and the factsheet assembling Agent/AiFeature/Approval/Incident
 * data live with no new persisted object.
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
 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
 * @spec openspec/changes/compliance-control-packs/tasks.md#task-4-complianceservice-dashboard-export-and-factsheet-aggregation
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Hermiq\Service\AiFeature\AiFeatureLookup;
use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Compliance\EvidenceReports;
use OCA\Hermiq\Service\ComplianceService;
use OCA\Hermiq\Service\Eval\BiasCheckEvidence;
use OCA\Hermiq\Service\OrganisationControlService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\Hermiq\Service\OrganisationOpsService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Contract\ObjectFindOptions as PublishedObjectFindOptions;

/**
 * Tests for the compliance-control-packs ComplianceService.
 *
 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
 */
class ComplianceServiceTest extends TestCase {

	/**
	 * An ObjectEntity carrying the given payload/uuid/owner (schema-agnostic fixture).
	 *
	 * @param string $uuid The object uuid.
	 * @param array<string, mixed> $payload The object payload.
	 * @param string $owner The object owner uid.
	 *
	 * @return ObjectEntity
	 */
	private function object(string $uuid, array $payload, string $owner = ''): ObjectEntity {
		$e = new ObjectEntity();
		$e->setUuid($uuid);
		$e->setObject($payload);
		if ($owner !== '') {
			$e->setOwner($owner);
		}

		return $e;
	}//end object()

	/**
	 * A stateful ObjectService test double keyed by schema (mirrors OrganisationOpsServiceTest).
	 *
	 * @param array<string, array<int, ObjectEntity>> $bySchema Schema slug → objects.
	 *
	 * @return ObjectService
	 */
	private function objectService(array $bySchema): ObjectService {
		return new class($bySchema) extends ObjectService {
			private ?string $schema = null;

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
		};

	}//end objectService()

	/**
	 * A single control fixture referencing the given evidenceSource, seeded
	 * alongside its one EU AI Act ControlFramework so `dashboard()` can compute it.
	 *
	 * @param string $evidenceSource The evidenceSource enum value.
	 *
	 * @return ObjectService An ObjectService double carrying exactly this one
	 *                       framework + control (no agent/incident schema data).
	 */
	private function catalogueWith(string $evidenceSource): ObjectService {
		return $this->objectService(
			[
				'agentcontrolframework' => [$this->object('fw1', ['slug' => 'eu-ai-act', 'name' => 'EU AI Act'])],
				'agentcompliancecontrol' => [
					$this->object(
						'c1',
						[
							'frameworkSlug' => 'eu-ai-act',
							'controlId' => 'art.x',
							'title' => 'Test control',
							'sourceUrl' => 'https://example.test/',
							'evidenceSource' => $evidenceSource,
						]
					),
				],
			]
		);

	}//end catalogueWith()

	/**
	 * Build a ComplianceService with the given ObjectService double and
	 * evidence-seam service mocks (any omitted mock defaults to a bare createMock).
	 *
	 * @param ObjectService $objectService The catalogue/agent/incident double.
	 * @param OrganisationOpsService|null $tenantOpsService Optional custom mock.
	 * @param ApprovalService|null $approvalService Optional custom mock.
	 * @param OrganisationControlService|null $tenantControlService Optional custom mock.
	 * @param EffectiveModelPolicy|null $modelPolicyService Optional custom mock.
	 * @param AiFeatureService|null $aiFeatureService Optional custom mock.
	 * @param AiFeatureLookup|null $aiFeatureLookup Optional custom mock.
	 *
	 * @return ComplianceService
	 */
	private function service(
		ObjectService $objectService,
		?OrganisationOpsService $tenantOpsService = null,
		?ApprovalService $approvalService = null,
		?OrganisationControlService $tenantControlService = null,
		?EffectiveModelPolicy $modelPolicyService = null,
		?AiFeatureService $aiFeatureService = null,
		?AiFeatureLookup $aiFeatureLookup = null,
	): ComplianceService {
		return new ComplianceService(
			objectService: $objectService,
			tenantOpsService: ($tenantOpsService ?? $this->createMock(OrganisationOpsService::class)),
			approvalService: ($approvalService ?? $this->createMock(ApprovalService::class)),
			tenantControlService: ($tenantControlService ?? $this->createMock(OrganisationControlService::class)),
			modelPolicyService: ($modelPolicyService ?? $this->createMock(EffectiveModelPolicy::class)),
			aiFeatureService: ($aiFeatureService ?? $this->createMock(AiFeatureService::class)),
			aiFeatureLookup: ($aiFeatureLookup ?? $this->createMock(AiFeatureLookup::class)),
		);

	}//end service()

	/**
	 * Compute the single control row for a given evidenceSource by loading a
	 * one-control-one-framework dashboard.
	 *
	 * @param string $evidenceSource The evidenceSource to exercise.
	 * @param OrganisationOpsService|null $tenantOpsService Optional custom mock.
	 * @param ApprovalService|null $approvalService Optional custom mock.
	 * @param OrganisationControlService|null $tenantControlService Optional custom mock.
	 * @param EffectiveModelPolicy|null $modelPolicyService Optional custom mock.
	 * @param AiFeatureService|null $aiFeatureService Optional custom mock.
	 *
	 * @return array<string, mixed> The computed control row (status/detail).
	 */
	private function statusFor(
		string $evidenceSource,
		?OrganisationOpsService $tenantOpsService = null,
		?ApprovalService $approvalService = null,
		?OrganisationControlService $tenantControlService = null,
		?EffectiveModelPolicy $modelPolicyService = null,
		?AiFeatureService $aiFeatureService = null,
	): array {
		$service = $this->service(
			objectService: $this->catalogueWith(evidenceSource: $evidenceSource),
			tenantOpsService: $tenantOpsService,
			approvalService: $approvalService,
			tenantControlService: $tenantControlService,
			modelPolicyService: $modelPolicyService,
			aiFeatureService: $aiFeatureService,
		);

		$dashboard = $service->dashboard(organisation: 'org-a');
		$this->assertNotEmpty($dashboard['frameworks'][0]['controls'], 'Fixture control must appear under its framework.');

		return $dashboard['frameworks'][0]['controls'][0];
	}//end statusFor()

	/**
	 * compliance-ai-literacy: the article 4 control dispatches to the literacy
	 * report, and nothing else decides its status.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-ai-act-article-4-control-reads-its-status-from-completions-req-ailit-003
	 */
	public function testTheAiLiteracyControlReadsTheLiteracyReport(): void {
		$report = $this->createMock(\OCA\Hermiq\Kernel\Contracts\LiteracyReportInterface::class);
		$report->expects($this->once())->method('evidence')->with('org-a')->willReturn(
			['status' => 'partial', 'detail' => '40 of 50 people who used an agent in the last 90 days completed the course.']
		);

		$service = new ComplianceService(
			objectService: $this->catalogueWith(evidenceSource: 'ai-literacy-completion'),
			tenantOpsService: $this->createMock(OrganisationOpsService::class),
			approvalService: $this->createMock(ApprovalService::class),
			tenantControlService: $this->createMock(OrganisationControlService::class),
			modelPolicyService: $this->createMock(EffectiveModelPolicy::class),
			aiFeatureService: $this->createMock(AiFeatureService::class),
			aiFeatureLookup: $this->createMock(AiFeatureLookup::class),
			evidenceReports: new EvidenceReports(literacyReport: $report),
		);

		$control = $service->dashboard(organisation: 'org-a')['frameworks'][0]['controls'][0];
		$this->assertSame('partial', $control['status']);
		$this->assertSame('40 of 50 people who used an agent in the last 90 days completed the course.', $control['detail']);

	}//end testTheAiLiteracyControlReadsTheLiteracyReport()

	/**
	 * The audit-trail-recordkeeping evidence branch reads exportAuditTrail() and
	 * reports satisfied/unevidenced by recordCount only — never partial.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
	 */
	public function testAuditTrailEvidenceSatisfiedAndUnevidenced(): void {
		$withRecords = $this->createMock(OrganisationOpsService::class);
		$withRecords->method('exportAuditTrail')->willReturn(['recordCount' => 3]);
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'audit-trail-recordkeeping', tenantOpsService: $withRecords)['status']
		);

		$withoutRecords = $this->createMock(OrganisationOpsService::class);
		$withoutRecords->method('exportAuditTrail')->willReturn(['recordCount' => 0]);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'audit-trail-recordkeeping', tenantOpsService: $withoutRecords)['status']
		);

	}//end testAuditTrailEvidenceSatisfiedAndUnevidenced()

	/**
	 * The approval-gate-oversight branch: satisfied when at least one decided
	 * approval exists; partial when approvals exist but are all pending;
	 * unevidenced when none exist.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-each-evidence-source-maps-to-exactly-one-existing-hermiq-seam
	 */
	public function testApprovalEvidenceThreeStates(): void {
		$none = $this->createMock(ApprovalService::class);
		$none->method('listForOrganisation')->willReturn([]);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'approval-gate-oversight', approvalService: $none)['status']
		);

		$allPending = $this->createMock(ApprovalService::class);
		$allPending->method('listForOrganisation')->willReturn([$this->object('a1', ['status' => 'pending'])]);
		$this->assertSame(
			'partial',
			$this->statusFor(evidenceSource: 'approval-gate-oversight', approvalService: $allPending)['status']
		);

		$decided = $this->createMock(ApprovalService::class);
		$decided->method('listForOrganisation')->willReturn(
			[$this->object('a2', ['status' => 'approved', 'decidedBy' => 'alice', 'decidedAt' => '2026-01-01T00:00:00+00:00'])]
		);
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'approval-gate-oversight', approvalService: $decided)['status']
		);

	}//end testApprovalEvidenceThreeStates()

	/**
	 * The kill-switch-stop-mechanism branch: satisfied when a TenantControl object
	 * exists for the organisation (regardless of engaged state), unevidenced otherwise.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
	 */
	public function testKillSwitchEvidence(): void {
		$provisioned = $this->createMock(OrganisationControlService::class);
		$provisioned->method('getForOrganisation')->willReturn($this->object('tc1', ['engaged' => false]));
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'kill-switch-stop-mechanism', tenantControlService: $provisioned)['status']
		);

		$missing = $this->createMock(OrganisationControlService::class);
		$missing->method('getForOrganisation')->willReturn(null);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'kill-switch-stop-mechanism', tenantControlService: $missing)['status']
		);

	}//end testKillSwitchEvidence()

	/**
	 * The model-policy-risk-control branch: satisfied for an org policy with a
	 * non-empty allowlist, partial for the instance default (or an empty org
	 * allowlist), unevidenced for the fail-closed fallback.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
	 */
	public function testModelPolicyEvidenceThreeStates(): void {
		$own = $this->createMock(EffectiveModelPolicy::class);
		$own->method('effectivePolicyFor')->willReturn(['source' => 'organisation', 'allowed' => [['provider' => 'openai', 'models' => []]]]);
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'model-policy-risk-control', modelPolicyService: $own)['status']
		);

		$instance = $this->createMock(EffectiveModelPolicy::class);
		$instance->method('effectivePolicyFor')->willReturn(['source' => 'instance', 'allowed' => [['provider' => 'openai', 'models' => []]]]);
		$this->assertSame(
			'partial',
			$this->statusFor(evidenceSource: 'model-policy-risk-control', modelPolicyService: $instance)['status']
		);

		$fallback = $this->createMock(EffectiveModelPolicy::class);
		$fallback->method('effectivePolicyFor')->willReturn(['source' => 'fallback', 'allowed' => []]);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'model-policy-risk-control', modelPolicyService: $fallback)['status']
		);

	}//end testModelPolicyEvidenceThreeStates()

	/**
	 * The capability-review-least-privilege branch: satisfied when every agent has
	 * a current review, partial for a mix, unevidenced with no agents or none reviewed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
	 */
	public function testAccessReviewEvidenceStates(): void {
		$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');

		$allReviewed = $this->createMock(OrganisationOpsService::class);
		$allReviewed->method('accessReviewList')->willReturn(['agents' => [['reviewedAt' => $now], ['reviewedAt' => $now]]]);
		$allReviewed->method('getRetentionMonths')->willReturn(6);
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'capability-review-least-privilege', tenantOpsService: $allReviewed)['status']
		);

		$mixed = $this->createMock(OrganisationOpsService::class);
		$mixed->method('accessReviewList')->willReturn(['agents' => [['reviewedAt' => $now], ['reviewedAt' => null]]]);
		$mixed->method('getRetentionMonths')->willReturn(6);
		$this->assertSame(
			'partial',
			$this->statusFor(evidenceSource: 'capability-review-least-privilege', tenantOpsService: $mixed)['status']
		);

		$none = $this->createMock(OrganisationOpsService::class);
		$none->method('accessReviewList')->willReturn(['agents' => []]);
		$none->method('getRetentionMonths')->willReturn(6);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'capability-review-least-privilege', tenantOpsService: $none)['status']
		);

	}//end testAccessReviewEvidenceStates()

	/**
	 * The dpo-ack-design-time-gate branch: satisfied when at least one AiFeature is
	 * enabled, partial when features exist but none enabled, unevidenced when none
	 * are registered.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/compliance-control-packs/tasks.md#task-3-complianceservice-computed-evidence-mapping
	 */
	public function testAiFeatureEvidenceStates(): void {
		$enabled = $this->createMock(AiFeatureService::class);
		$enabled->method('listFeatures')->willReturn([$this->object('f1', ['lifecycle' => 'enabled'])]);
		$this->assertSame(
			'satisfied',
			$this->statusFor(evidenceSource: 'dpo-ack-design-time-gate', aiFeatureService: $enabled)['status']
		);

		$disabledOnly = $this->createMock(AiFeatureService::class);
		$disabledOnly->method('listFeatures')->willReturn([$this->object('f2', ['lifecycle' => 'disabled'])]);
		$this->assertSame(
			'partial',
			$this->statusFor(evidenceSource: 'dpo-ack-design-time-gate', aiFeatureService: $disabledOnly)['status']
		);

		$none = $this->createMock(AiFeatureService::class);
		$none->method('listFeatures')->willReturn([]);
		$this->assertSame(
			'unevidenced',
			$this->statusFor(evidenceSource: 'dpo-ack-design-time-gate', aiFeatureService: $none)['status']
		);

	}//end testAiFeatureEvidenceStates()

	/**
	 * The dashboard aggregates per-framework coverage and lists every non-satisfied
	 * control in the gap list.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-a-compliance-dashboard-shows-per-framework-coverage-and-the-gap-list
	 * @spec openspec/specs/compliance-control-packs/spec.md#scenario-an-admin-views-coverage-and-gaps-for-their-organisation
	 */
	public function testDashboardAggregatesCoverageAndGaps(): void {
		$frameworks = [$this->object('fw1', ['slug' => 'eu-ai-act', 'name' => 'EU AI Act'])];
		$controls = [
			$this->object(
				'c1',
				[
					'frameworkSlug' => 'eu-ai-act',
					'controlId' => 'art.12',
					'title' => 'Record-keeping',
					'sourceUrl' => 'https://example.test/12',
					'evidenceSource' => 'audit-trail-recordkeeping',
				]
			),
			$this->object(
				'c2',
				[
					'frameworkSlug' => 'eu-ai-act',
					'controlId' => 'art.26',
					'title' => 'Deployer duties',
					'sourceUrl' => 'https://example.test/26',
					'evidenceSource' => 'kill-switch-stop-mechanism',
				]
			),
		];

		$tenantOps = $this->createMock(OrganisationOpsService::class);
		$tenantOps->method('exportAuditTrail')->willReturn(['recordCount' => 5]);

		$tenantControl = $this->createMock(OrganisationControlService::class);
		$tenantControl->method('getForOrganisation')->willReturn(null);

		$service = $this->service(
			objectService: $this->objectService(['agentcontrolframework' => $frameworks, 'agentcompliancecontrol' => $controls]),
			tenantOpsService: $tenantOps,
			tenantControlService: $tenantControl,
		);

		$dashboard = $service->dashboard(organisation: 'org-a');

		$this->assertCount(1, $dashboard['frameworks']);
		$this->assertSame('eu-ai-act', $dashboard['frameworks'][0]['slug']);
		$this->assertSame(50, $dashboard['frameworks'][0]['coveragePercent']);
		$this->assertCount(1, $dashboard['gaps'], 'Only the unevidenced kill-switch control is a gap.');
		$this->assertSame('art.26', $dashboard['gaps'][0]['controlId']);
		$this->assertSame('https://example.test/26', $dashboard['gaps'][0]['sourceUrl'], 'A gap links to its source.');
		$this->assertNotSame('', $dashboard['gaps'][0]['detail'], 'A gap explains why it is a gap.');
		$this->assertSame('unevidenced', $dashboard['gaps'][0]['status']);

	}//end testDashboardAggregatesCoverageAndGaps()

	/**
	 * auditorPack() passes exportAuditTrail()'s return value through unmodified,
	 * nested under `auditTrail`, alongside `complianceCoverage`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-the-auditors-pack-export-extends-the-existing-art-12-export
	 */
	public function testAuditorPackWrapsAuditTrailUnmodified(): void {
		$rawExport = ['export' => 'eu-ai-act-audit', 'recordCount' => 2, 'records' => [['action' => 'run']]];
		$tenantOps = $this->createMock(OrganisationOpsService::class);
		$tenantOps->method('exportAuditTrail')->willReturn($rawExport);

		$service = $this->service(objectService: $this->objectService([]), tenantOpsService: $tenantOps);

		$pack = $service->auditorPack(organisation: 'org-a');

		$this->assertSame($rawExport, $pack['auditTrail']);
		$this->assertArrayHasKey('complianceCoverage', $pack);
		$this->assertArrayHasKey('generatedAt', $pack);

	}//end testAuditorPackWrapsAuditTrailUnmodified()

	/**
	 * factsheet() assembles Agent/AiFeature/Approval/Incident data live and returns
	 * null for a non-existent agent (no fabricated envelope).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/compliance-control-packs/spec.md#requirement-an-ai-factsheet-summarises-an-agents-governance-lifecycle
	 */
	public function testFactsheetAssemblesAllFourSourcesAndNullsWhenAgentMissing(): void {
		$agent = $this->object(
			'agent-1',
			[
				'name' => 'Permit assistant',
				'provider' => 'openai',
				'model' => 'gpt-4o-mini',
				'tools' => ['a.b.get'],
				'type' => 'chat-companion',
				'actingUser' => 'bob',
				'reviewedAt' => '2026-01-01T00:00:00+00:00',
			],
			'alice'
		);
		$incident = $this->object(
			'inc-1',
			['description' => 'Oops', 'impact' => 'Minor', 'linkedAgentId' => 'agent-1', 'createdAt' => '2026-01-02T00:00:00+00:00']
		);

		$aiFeatureLookup = $this->createMock(AiFeatureLookup::class);
		$aiFeatureLookup->method('findBySlug')->willReturn(
			$this->object('af-1', ['riskCategory' => 'high', 'lifecycle' => 'enabled', 'dpoAckBy' => 'dpo', 'dpoAckAt' => '2026-01-01T00:00:00+00:00'])
		);

		$approvalService = $this->createMock(ApprovalService::class);
		$approvalService->method('listForAgent')->willReturn(
			[
				$this->object(
					'appr-1',
					['status' => 'approved', 'decidedBy' => 'dpo', 'decidedAt' => '2026-01-01T00:00:00+00:00', 'requestedAt' => '2025-12-31T00:00:00+00:00']
				),
			]
		);

		$service = $this->service(
			objectService: $this->objectService(['agent' => [$agent], 'incident' => [$incident]]),
			approvalService: $approvalService,
			aiFeatureLookup: $aiFeatureLookup,
		);

		$factsheet = $service->factsheet(agentId: 'agent-1');

		$this->assertNotNull($factsheet);
		$this->assertSame('Permit assistant', $factsheet['agent']['name']);
		$this->assertSame('alice', $factsheet['agent']['owner']);
		$this->assertSame('high', $factsheet['aiFeature']['riskCategory']);
		$this->assertCount(1, $factsheet['approvals']);
		$this->assertSame('approved', $factsheet['approvals'][0]['status']);
		$this->assertCount(1, $factsheet['incidents']);
		$this->assertSame('Oops', $factsheet['incidents'][0]['description']);
		// The row carries exactly the factsheet fields, nothing else from the incident.
		$this->assertSame(
			expected: ['description' => 'Oops', 'impact' => 'Minor', 'createdAt' => '2026-01-02T00:00:00+00:00'],
			actual: $factsheet['incidents'][0]
		);
		$this->assertSame('2026-01-01T00:00:00+00:00', $factsheet['lastReviewedAt']);

		$this->assertNull($service->factsheet(agentId: 'does-not-exist'));

	}//end testFactsheetAssemblesAllFourSourcesAndNullsWhenAgentMissing()

	/**
	 * The bias-testing controls dispatch to the bias check evidence, and nothing else
	 * decides their status (reuse-scheduled-bias-evals).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-the-latest-bias-check-is-visible-as-evidence-req-biaseval-004
	 */
	public function testTheBiasTestingControlReadsTheBiasCheckEvidence(): void {
		$evidence = $this->createMock(type: BiasCheckEvidence::class);
		$evidence->expects($this->once())->method('evidence')->willReturn(
			['status' => 'partial', 'detail' => '1 of 2 agent(s) with a scheduled bias check had one in the last 45 days.']
		);

		$service = new ComplianceService(
			objectService: $this->catalogueWith(evidenceSource: 'bias-eval-recency'),
			tenantOpsService: $this->createMock(type: OrganisationOpsService::class),
			approvalService: $this->createMock(type: ApprovalService::class),
			tenantControlService: $this->createMock(type: OrganisationControlService::class),
			modelPolicyService: $this->createMock(type: EffectiveModelPolicy::class),
			aiFeatureService: $this->createMock(type: AiFeatureService::class),
			aiFeatureLookup: $this->createMock(type: AiFeatureLookup::class),
			evidenceReports: new EvidenceReports(biasCheckEvidence: $evidence),
		);

		$control = $service->dashboard(organisation: 'org-a')['frameworks'][0]['controls'][0];
		$this->assertSame(expected: 'partial', actual: $control['status']);
		$this->assertSame(expected: '1 of 2 agent(s) with a scheduled bias check had one in the last 45 days.', actual: $control['detail']);

		$withoutEvidence = $this->statusFor(evidenceSource: 'bias-eval-recency');
		$this->assertSame(expected: 'unevidenced', actual: $withoutEvidence['status'], message: 'Without the evidence service the control is unevidenced.');
	}//end testTheBiasTestingControlReadsTheBiasCheckEvidence()

	/**
	 * The factsheet carries the agent's latest bias check, or null for "No bias check run".
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-the-latest-bias-check-is-visible-as-evidence-req-biaseval-004
	 */
	public function testTheFactsheetCarriesTheLatestBiasCheck(): void {
		$check    = ['runId' => 'run-1', 'datasetId' => 'bias-1', 'passRate' => 0.95, 'date' => '2026-09-01', 'startedAt' => '2026-09-01T06:00:00+00:00'];
		$evidence = $this->createMock(type: BiasCheckEvidence::class);
		$evidence->method('latestFor')->willReturnMap([['agent-1', $check]]);

		$agent         = $this->object(uuid: 'agent-1', payload: ['name' => 'Permit intake helper'], owner: 'alice');
		$objectService = $this->objectService(bySchema: ['agent' => [$agent]]);
		$service       = new ComplianceService(
			objectService: $objectService,
			tenantOpsService: $this->createMock(type: OrganisationOpsService::class),
			approvalService: $this->createMock(type: ApprovalService::class),
			tenantControlService: $this->createMock(type: OrganisationControlService::class),
			modelPolicyService: $this->createMock(type: EffectiveModelPolicy::class),
			aiFeatureService: $this->createMock(type: AiFeatureService::class),
			aiFeatureLookup: $this->createMock(type: AiFeatureLookup::class),
			evidenceReports: new EvidenceReports(biasCheckEvidence: $evidence),
		);

		$this->assertSame(expected: $check, actual: $service->factsheet(agentId: 'agent-1')['biasCheck']);
		$this->assertNull(actual: $this->service(objectService: $objectService)->factsheet(agentId: 'agent-1')['biasCheck']);
	}//end testTheFactsheetCarriesTheLatestBiasCheck()
}//end class
