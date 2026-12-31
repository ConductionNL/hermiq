<?php

/**
 * Unit tests for SkillService (skills-catalog + agent-capability-profile).
 *
 * Covers `installOnAgent()`'s bidirectional join: the skill-side `installedOn` append
 * (existing behavior) AND the new agent-side `skillInstalls` sync — including idempotency
 * and the best-effort guarantee that a missing/unreadable agent never fails the
 * skill-side install.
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
 * @spec openspec/changes/agent-capability-profile/tasks.md#task-4-1
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\SkillMaturityService;
use OCA\Hermiq\Service\SkillSerializer;
use OCA\Hermiq\Service\SkillService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for SkillService.
 *
 * @spec openspec/changes/agent-capability-profile/tasks.md#task-4-1
 */
class SkillServiceTest extends TestCase {
	/**
	 * A Skill ObjectEntity with the given payload.
	 *
	 * @param array<string, mixed> $payload The object data.
	 * @param string $uuid The object uuid.
	 *
	 * @return ObjectEntity
	 */
	private function skill(array $payload, string $uuid = 'skill-uuid'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end skill()

	/**
	 * An Agent ObjectEntity with the given payload.
	 *
	 * @param array<string, mixed>|null $payload The object data (null = agent not found).
	 * @param string $uuid The object uuid.
	 *
	 * @return ObjectEntity|null
	 */
	private function agent(?array $payload, string $uuid = 'agent-uuid'): ?ObjectEntity {
		if ($payload === null) {
			return null;
		}

		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($payload);
		return $entity;
	}//end agent()

	/**
	 * installOnAgent appends the agent uuid to Skill.installedOn AND the skill uuid to
	 * Agent.skillInstalls — a genuine bidirectional join.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-profile/tasks.md#task-4-1
	 *
	 * @spec openspec/specs/agent-capability-profile/spec.md#scenario-a-skill-is-installed-onto-an-agent
	 */
	public function testInstallOnAgentSyncsBothDirections(): void {
		$skill = $this->skill(['name' => 'Gap report', 'installedOn' => []]);
		$agent = $this->agent(['name' => 'Analyst', 'skillInstalls' => []]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function (string $id) use ($skill, $agent): ?ObjectEntity {
				if ($id === 'skill-uuid') {
					return $skill;
				}

				if ($id === 'agent-uuid') {
					return $agent;
				}

				return null;
			}
		);

		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved[] = ['schema' => $schema, 'uuid' => $uuid, 'data' => $object];
				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$service->installOnAgent(skillId: 'skill-uuid', agentId: 'agent-uuid');

		$this->assertCount(2, $saved, 'Both the skill and the agent must be saved.');

		$skillSave = current(array_filter($saved, static fn (array $s): bool => $s['schema'] === 'agentskill'));
		$this->assertSame(['agent-uuid'], $skillSave['data']['installedOn']);

		$agentSave = current(array_filter($saved, static fn (array $s): bool => $s['schema'] === 'agent'));
		$this->assertSame(['skill-uuid'], $agentSave['data']['skillInstalls']);

	}//end testInstallOnAgentSyncsBothDirections()

	/**
	 * Installing the same skill twice on the same agent is idempotent on BOTH sides —
	 * no duplicate uuids, and the agent-side write is skipped entirely when already synced.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-profile/tasks.md#task-4-1
	 */
	public function testInstallOnAgentIsIdempotent(): void {
		$skill = $this->skill(['name' => 'Gap report', 'installedOn' => ['agent-uuid']]);
		$agent = $this->agent(['name' => 'Analyst', 'skillInstalls' => ['skill-uuid']]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			fn (string $id): ?ObjectEntity => ($id === 'skill-uuid') ? $skill : $agent
		);

		$agentSaveCount = 0;
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$agentSaveCount): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				if ($schema === 'agent') {
					$agentSaveCount++;
				}

				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$service->installOnAgent(skillId: 'skill-uuid', agentId: 'agent-uuid');

		$this->assertSame(0, $agentSaveCount, 'Already-synced skillInstalls must not trigger a redundant save.');

	}//end testInstallOnAgentIsIdempotent()

	/**
	 * A missing/unreadable agent does NOT fail the skill-side install — Skill.installedOn
	 * remains the authoritative "installed somewhere" record.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-profile/tasks.md#task-4-1
	 */
	public function testMissingAgentDoesNotFailSkillSideInstall(): void {
		$skill = $this->skill(['name' => 'Gap report', 'installedOn' => []]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			fn (string $id): ?ObjectEntity => ($id === 'skill-uuid') ? $skill : null
		);

		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved[] = ['schema' => $schema, 'data' => $object];
				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result = $service->installOnAgent(skillId: 'skill-uuid', agentId: 'ghost-agent');

		$this->assertNotNull($result, 'The skill-side install must still succeed.');
		$this->assertCount(1, $saved, 'Only the skill is saved when the agent cannot be found.');
		$this->assertSame(['ghost-agent'], $saved[0]['data']['installedOn']);

	}//end testMissingAgentDoesNotFailSkillSideInstall()

	/**
	 * A skill that does not exist returns null and never touches the agent.
	 *
	 * @return void
	 */
	public function testInstallOnAgentReturnsNullForMissingSkill(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn(null);
		$objectService->expects($this->never())->method('saveObject');

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result = $service->installOnAgent(skillId: 'ghost-skill', agentId: 'agent-uuid');

		$this->assertNull($result);

	}//end testInstallOnAgentReturnsNullForMissingSkill()

	/**
	 * uninstallFromAgent removes the agent uuid from Skill.installedOn AND the skill uuid
	 * from Agent.skillInstalls — the bidirectional mirror of installOnAgent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-detail-surface/specs/skills-catalog/spec.md#requirement-detach-an-installed-skill-from-an-agent
	 */
	public function testUninstallFromAgentDesyncsBothDirections(): void {
		$skill = $this->skill(['name' => 'Gap report', 'installedOn' => ['agent-uuid', 'other-agent']]);
		$agent = $this->agent(['name' => 'Analyst', 'skillInstalls' => ['skill-uuid', 'other-skill']]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			function (string $id) use ($skill, $agent): ?ObjectEntity {
				if ($id === 'skill-uuid') {
					return $skill;
				}

				if ($id === 'agent-uuid') {
					return $agent;
				}

				return null;
			}
		);

		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved[] = ['schema' => $schema, 'uuid' => $uuid, 'data' => $object];
				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$service->uninstallFromAgent(skillId: 'skill-uuid', agentId: 'agent-uuid');

		$this->assertCount(2, $saved, 'Both the skill and the agent must be saved.');

		$skillSave = current(array_filter($saved, static fn (array $s): bool => $s['schema'] === 'agentskill'));
		$this->assertSame(['other-agent'], $skillSave['data']['installedOn'], 'Only the target agent is removed from installedOn.');

		$agentSave = current(array_filter($saved, static fn (array $s): bool => $s['schema'] === 'agent'));
		$this->assertSame(['other-skill'], $agentSave['data']['skillInstalls'], 'Only the target skill is removed from skillInstalls.');

	}//end testUninstallFromAgentDesyncsBothDirections()

	/**
	 * Detaching a skill that is not associated with the agent is idempotent — the skill-side
	 * save is a no-op filter and the agent-side write is skipped entirely when already absent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-detail-surface/specs/skills-catalog/spec.md#requirement-detach-an-installed-skill-from-an-agent
	 */
	public function testUninstallFromAgentIsIdempotent(): void {
		$skill = $this->skill(['name' => 'Gap report', 'installedOn' => []]);
		$agent = $this->agent(['name' => 'Analyst', 'skillInstalls' => []]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturnCallback(
			fn (string $id): ?ObjectEntity => ($id === 'skill-uuid') ? $skill : $agent
		);

		$agentSaveCount = 0;
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$agentSaveCount): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				if ($schema === 'agent') {
					$agentSaveCount++;
				}

				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result = $service->uninstallFromAgent(skillId: 'skill-uuid', agentId: 'agent-uuid');

		$this->assertNotNull($result, 'The skill-side detach still succeeds.');
		$this->assertSame(0, $agentSaveCount, 'An already-absent skillInstalls entry must not trigger a redundant save.');

	}//end testUninstallFromAgentIsIdempotent()

	/**
	 * A skill that does not exist returns null and never touches the agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-detail-surface/specs/skills-catalog/spec.md#requirement-detach-an-installed-skill-from-an-agent
	 */
	public function testUninstallFromAgentReturnsNullForMissingSkill(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn(null);
		$objectService->expects($this->never())->method('saveObject');

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result = $service->uninstallFromAgent(skillId: 'ghost-skill', agentId: 'agent-uuid');

		$this->assertNull($result);

	}//end testUninstallFromAgentReturnsNullForMissingSkill()

	/**
	 * updateSkill() applies the computed-maturity write guard (skill-maturity): a
	 * hand-set maturityLevel 7 and a forged l4 never survive the merge path, while
	 * targetLevel and ordinary fields persist.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-maturity/spec.md#requirement-maturitylevel-and-computed-evidence-are-never-client-writable
	 */
	public function testUpdateSkillIgnoresClientSuppliedComputedMaturity(): void {
		$skill = $this->skill(
			[
				'name' => 'a-skill',
				'body' => 'stored body',
				'maturityLevel' => 2,
				'targetLevel' => 2,
				'levelEvidence' => [
					'l1' => [
						'passed' => true,
						'checkedAt' => '2026-07-01T00:00:00+00:00',
					],
				],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn($skill);

		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$extend = $options->extend;
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$saved = $object;
				$entity = new ObjectEntity();
				$entity->setUuid((string)$uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result = $service->updateSkill(
			skillId: 'skill-uuid',
			data: [
				'name' => 'a-skill',
				'body' => 'edited body',
				'maturityLevel' => 7,
				'targetLevel' => 4,
				'levelEvidence' => [
					'l4' => [
						'attestedBy' => 'attacker',
						'attestedAt' => '2026-07-01T00:00:00+00:00',
					],
				],
			]
		);

		$this->assertNotNull($result);
		$this->assertSame(2, $saved['maturityLevel'], 'The stored maturityLevel must win.');
		$this->assertArrayNotHasKey('l4', $saved['levelEvidence'], 'A forged attestation must be dropped.');
		$this->assertSame(
			'2026-07-01T00:00:00+00:00',
			$saved['levelEvidence']['l1']['checkedAt'],
			'Stored computed evidence must be carried forward.'
		);
		$this->assertSame(4, $saved['targetLevel'], 'Curator intent stays freely editable.');
		$this->assertSame('edited body', $saved['body'], 'Ordinary fields stay editable.');

	}//end testUpdateSkillIgnoresClientSuppliedComputedMaturity()

	/**
	 * updateSkill() keeps every stored field a partial payload does not name: saveObject
	 * replaces the object, so a description-only edit must not null the skill text.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-09-06-skills-catalog/tasks.md#3-skillservice
	 */
	public function testUpdateSkillKeepsStoredFieldsOfAPartialPayload(): void {
		$skill = $this->skill(['name' => 'a-skill', 'description' => 'old', 'body' => 'stored body', 'maturityLevel' => 2]);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn($skill);

		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$saved = $object;
				$entity = new ObjectEntity();
				$entity->setUuid((string)$options->uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$result  = $service->updateSkill(skillId: 'skill-uuid', data: ['description' => 'new']);

		$this->assertNotNull($result);
		$this->assertSame('new', $saved['description'], 'The named field changes.');
		$this->assertSame('stored body', $saved['body'], 'A field the payload omits keeps its stored value.');
		$this->assertSame('a-skill', $saved['name'], 'The required name survives a partial payload.');
		$this->assertSame(2, $saved['maturityLevel'], 'The stored maturityLevel still wins.');

	}//end testUpdateSkillKeepsStoredFieldsOfAPartialPayload()

	/**
	 * A skill installed on an agent and published to GitHub keeps both after an edit of its body alone:
	 * only the surfaced fields are replaced, never the install join or the provenance.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skills-catalog/spec.md#scenario-editing-preserves-fields-the-form-does-not-surface
	 */
	public function testEditingTheBodyKeepsTheInstallAndTheProvenance(): void {
		$skill = $this->skill(
			[
				'name' => 'a-skill',
				'body' => 'old body',
				'installedOn' => ['agent-uuid'],
				'githubOwner' => 'acme',
				'githubRepo' => 'skills',
				'publishedAt' => '2026-12-01T10:00:00+00:00',
			]
		);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn($skill);
		$saved = [];
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$saved): ObjectEntity {
				$saved = $object;
				$entity = new ObjectEntity();
				$entity->setUuid((string)$options->uuid);
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SkillService($objectService, $this->createMock(SkillSerializer::class), new SkillMaturityService($objectService), new NullLogger());
		$service->updateSkill(skillId: 'skill-uuid', data: ['body' => 'new body']);

		$this->assertSame('new body', $saved['body']);
		$this->assertSame(['agent-uuid'], $saved['installedOn'], 'The install association survives the edit.');
		$this->assertSame(['acme', 'skills', '2026-12-01T10:00:00+00:00'], [$saved['githubOwner'], $saved['githubRepo'], $saved['publishedAt']], 'The provenance survives the edit.');
	}//end testEditingTheBodyKeepsTheInstallAndTheProvenance()

	/**
	 * The publish-time file selection ships `learnings.md` and STRIPS
	 * `learning-candidates.md` — the ONE selection both publish routes (GitHub
	 * primary and the OpenConnector secondary via `exportSkill()`) use; the
	 * serializer's byte-for-byte fidelity is untouched because the strip is file
	 * SELECTION, not serialization.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-can-be-published-to-a-tagged-github-repository-as-the-primary-path
	 */
	public function testPublishFileSelectionStripsCandidatesAndKeepsLearnings(): void {
		$skill = new ObjectEntity();
		$skill->setUuid('skill-uuid');
		$skill->setObject(
			[
				'name' => 'tender-summary',
				'frontmatter' => "name: tender-summary\ndescription: Summarise a tender publication.",
				'body' => "# Tender Summary\nBody line.",
				'files' => [
					[
						'name' => 'references/exemption-grounds.md',
						'content' => 'reference content',
					],
					[
						'name' => 'learnings.md',
						'content' => '# Learnings',
					],
					[
						'name' => 'learning-candidates.md',
						'content' => '- [2026-07-20] {domain} unvetted observation <!-- runs: 00000000-0000-0000-0000-000000000000 -->',
					],
				],
			]
		);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('find')->willReturn($skill);

		$serializer = new SkillSerializer();
		$service = new SkillService($objectService, $serializer, new SkillMaturityService($objectService), new NullLogger());

		$selection = $service->publishFileSelection(skillId: 'skill-uuid');
		$names = array_column($selection, 'name');

		$this->assertContains('learnings.md', $names, 'A skill\'s vetted experience travels with it (ADR-068 §3).');
		$this->assertContains('references/exemption-grounds.md', $names);
		$this->assertNotContains('learning-candidates.md', $names, 'Unvetted observations never leave the instance.');
		// Each file keeps its content.
		$this->assertSame(expected: '# Learnings', actual: array_column($selection, 'content', 'name')['learnings.md']);

		// Fidelity: the exported package's frontmatter/body round-trip byte-for-byte
		// — the selection changed WHICH files ship, never how content serializes.
		$package = $service->exportSkill(skillId: 'skill-uuid');
		$parsed = $serializer->fromPackage(package: (string)$package);
		$this->assertSame($skill->getObject()['frontmatter'], $parsed['frontmatter']);
		$this->assertSame($skill->getObject()['body'], $parsed['body']);
		$this->assertStringNotContainsString('unvetted observation', (string)$package);

	}//end testPublishFileSelectionStripsCandidatesAndKeepsLearnings()
}//end class
