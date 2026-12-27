<?php

/**
 * ComplianceService edge paths: malformed catalogue rows, the remaining evidence
 * states and the factsheet's empty slices.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-13-compliance-control-packs/tasks.md#task-4-complianceservice-dashboard-export-and-factsheet-aggregation
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\AiFeature\AiFeatureLookup;
use OCA\Hermiq\Service\AiFeatureService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\ComplianceService;
use OCA\Hermiq\Service\EffectiveModelPolicy;
use OCA\Hermiq\Service\OrganisationControlService;
use OCA\Hermiq\Service\OrganisationOpsService;
use OCA\OpenRegister\Contract\ObjectFindOptions as PublishedObjectFindOptions;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Hermiq\Service\ComplianceService::class)]
#[UsesClass(\OCA\Hermiq\Service\Compliance\EvidenceReports::class)]
final class ComplianceServiceCoverageTest extends TestCase {

	/**
	 * How often the object service's find() was called.
	 *
	 * @var int
	 */
	public int $finds = 0;

	/**
	 * An entity fixture.
	 *
	 * @param string               $uuid    The uuid.
	 * @param array<string, mixed> $payload The object.
	 *
	 * @return ObjectEntity
	 */
	private static function object(string $uuid, array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end object()

	/**
	 * An object service answering from a schema map (which may hold non-objects).
	 *
	 * @param array<string, list<mixed>> $bySchema Schema => rows.
	 *
	 * @return ObjectService
	 */
	private function objectService(array $bySchema): ObjectService {
		return new class($bySchema, $this) extends ObjectService {
			private ?string $schema = null;

			/**
			 * @param array<string, list<mixed>>    $bySchema The rows.
			 * @param ComplianceServiceCoverageTest $test     Counts the finds.
			 */
			public function __construct(private array $bySchema, private ComplianceServiceCoverageTest $test) {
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
				$this->test->finds++;
				foreach (($this->bySchema[(string)$options?->schema] ?? []) as $object) {
					if ($object instanceof ObjectEntity && $object->getUuid() === (string)$id) {
						return $object;
					}
				}

				return null;
			}
		};
	}//end objectService()

	/**
	 * The service under test.
	 *
	 * @param ObjectService               $objects  The object service.
	 * @param OrganisationOpsService|null $ops      The ops service.
	 * @param EffectiveModelPolicy|null   $policy   The model policy.
	 * @param AiFeatureLookup|null        $features The feature lookup.
	 *
	 * @return ComplianceService
	 */
	private function service(ObjectService $objects, ?OrganisationOpsService $ops=null, ?EffectiveModelPolicy $policy=null, ?AiFeatureLookup $features=null): ComplianceService {
		return new ComplianceService(
			objectService: $objects,
			tenantOpsService: $ops ?? $this->createMock(OrganisationOpsService::class),
			approvalService: $this->createMock(ApprovalService::class),
			tenantControlService: $this->createMock(OrganisationControlService::class),
			modelPolicyService: $policy ?? $this->createMock(EffectiveModelPolicy::class),
			aiFeatureService: $this->createMock(AiFeatureService::class),
			aiFeatureLookup: $features ?? $this->createMock(AiFeatureLookup::class),
		);
	}//end service()

	/**
	 * A catalogue of two frameworks, one empty, and one control of the given source
	 * plus an orphan control and a non-object row.
	 *
	 * @param string $evidenceSource The control's evidence source.
	 *
	 * @return array<string, list<mixed>>
	 */
	private static function catalogue(string $evidenceSource): array {
		return [
			'agentcontrolframework' => ['junk', self::object('fw1', ['slug' => 'eu', 'name' => 'EU']), self::object('fw2', ['slug' => 'empty', 'name' => 'Empty'])],
			'agentcompliancecontrol' => [
				self::object('c1', ['frameworkSlug' => 'eu', 'controlId' => 'a', 'title' => 'A', 'evidenceSource' => $evidenceSource]),
				self::object('c2', ['frameworkSlug' => 'gone', 'controlId' => 'b', 'title' => 'B', 'evidenceSource' => $evidenceSource]),
			],
		];
	}//end catalogue()

	/**
	 * The dashboard skips non-object frameworks and orphan controls, and an empty framework covers 0%.
	 *
	 * @return void
	 */
	public function testTheDashboardToleratesAMalformedCatalogue(): void {
		$ops = $this->createMock(OrganisationOpsService::class);
		$ops->method('exportAuditTrail')->willReturn(['recordCount' => 1]);

		$dashboard = $this->service(objects: $this->objectService(bySchema: self::catalogue(evidenceSource: 'audit-trail-recordkeeping')), ops: $ops)->dashboard(organisation: 'org-a');

		$this->assertSame(['eu', 'empty'], array_column($dashboard['frameworks'], 'slug'));
		$this->assertSame(['a'], array_column($dashboard['frameworks'][0]['controls'], 'controlId'));
		$this->assertSame([], $dashboard['frameworks'][1]['controls']);
		$this->assertSame(0, $dashboard['frameworks'][1]['coveragePercent']);
	}//end testTheDashboardToleratesAMalformedCatalogue()

	/**
	 * An organisation policy that allows no providers is partial evidence.
	 *
	 * @return void
	 */
	public function testAnEmptyOrganisationModelPolicyIsPartial(): void {
		$policy = $this->createMock(EffectiveModelPolicy::class);
		$policy->method('effectivePolicyFor')->willReturn(['source' => 'organisation', 'allowed' => []]);

		$dashboard = $this->service(objects: $this->objectService(bySchema: self::catalogue(evidenceSource: 'model-policy-risk-control')), policy: $policy)->dashboard(organisation: 'org-a');

		$this->assertSame('partial', $dashboard['frameworks'][0]['controls'][0]['status']);
		$this->assertStringContainsString('allows no providers', $dashboard['frameworks'][0]['controls'][0]['detail']);
	}//end testAnEmptyOrganisationModelPolicyIsPartial()

	/**
	 * Agents whose reviews are stale or unreadable are none reviewed.
	 *
	 * @return void
	 */
	public function testStaleOrUnreadableReviewsAreUnevidenced(): void {
		$ops = $this->createMock(OrganisationOpsService::class);
		$ops->method('accessReviewList')->willReturn(['agents' => [['reviewedAt' => 'not a date'], ['reviewedAt' => '2001-01-01T00:00:00+00:00']]]);
		$ops->method('getRetentionMonths')->willReturn(6);

		$control = $this->service(objects: $this->objectService(bySchema: self::catalogue(evidenceSource: 'capability-review-least-privilege')), ops: $ops)
			->dashboard(organisation: 'org-a')['frameworks'][0]['controls'][0];

		$this->assertSame('unevidenced', $control['status']);
		$this->assertSame('None of the 2 agent(s) has ever been reviewed.', $control['detail']);
	}//end testStaleOrUnreadableReviewsAreUnevidenced()

	/**
	 * An empty agent id is never looked up; an agent whose type names no registered AI feature has none,
	 * and incident rows that are not objects are skipped.
	 *
	 * @return void
	 */
	public function testTheFactsheetsEmptySlices(): void {
		$features = $this->createMock(AiFeatureLookup::class);
		$features->expects($this->once())->method('findBySlug')->with('unregistered')->willReturn(null);
		$service = $this->service(
			objects: $this->objectService(bySchema: [
				'agent' => [self::object('agent-1', ['name' => 'Onbekend type', 'type' => 'unregistered'])],
				'incident' => ['junk', self::object('inc-1', ['description' => 'Oeps', 'linkedAgentId' => 'agent-1'])],
			]),
			features: $features
		);

		$this->assertNull($service->findAgent(agentId: ''));
		$this->assertSame(0, $this->finds);

		$factsheet = $service->factsheet(agentId: 'agent-1');
		$this->assertNull($factsheet['aiFeature']);
		$this->assertSame(['Oeps'], array_column($factsheet['incidents'], 'description'));
	}//end testTheFactsheetsEmptySlices()
}//end class
