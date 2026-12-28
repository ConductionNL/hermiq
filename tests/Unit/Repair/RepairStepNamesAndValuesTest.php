<?php

/**
 * More repair steps' display names, and the migration and seed value objects.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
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

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\MigrateConversationsToSessions;
use OCA\Hermiq\Repair\Migration\FamilyMigration;
use OCA\Hermiq\Repair\Migration\MigratedConversation;
use OCA\Hermiq\Repair\Migration\ProvenanceTarget;
use OCA\Hermiq\Repair\PruneRetiredAgentFlowSchemas;
use OCA\Hermiq\Repair\ReportToolessAgents;
use OCA\Hermiq\Repair\Seed\LearningsSeedTarget;
use OCA\Hermiq\Repair\SeedAgentBuilder;
use OCA\Hermiq\Repair\SeedAgentTemplates;
use OCA\Hermiq\Repair\SeedBundledFlows;
use OCA\Hermiq\Repair\SeedHydraTriageAgent;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(\OCA\Hermiq\Repair\MigrateConversationsToSessions::class)]
#[CoversClass(\OCA\Hermiq\Repair\PruneRetiredAgentFlowSchemas::class)]
#[CoversClass(\OCA\Hermiq\Repair\ReportToolessAgents::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedAgentBuilder::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedAgentTemplates::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedBundledFlows::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedHydraTriageAgent::class)]
#[CoversClass(\OCA\Hermiq\Repair\Migration\FamilyMigration::class)]
#[CoversClass(\OCA\Hermiq\Repair\Migration\MigratedConversation::class)]
#[CoversClass(\OCA\Hermiq\Repair\Migration\ProvenanceTarget::class)]
#[CoversClass(\OCA\Hermiq\Repair\Seed\LearningsSeedTarget::class)]
final class RepairStepNamesAndValuesTest extends TestCase {

	/**
	 * Each repair step and its name.
	 *
	 * @return array<string, array{0: class-string<IRepairStep>, 1: string}>
	 */
	public static function names(): array {
		return [
			'conversations'   => [MigrateConversationsToSessions::class, 'Copy hermiq conversations onto the session schema (session-data-migration)'],
			'prune agentflow' => [PruneRetiredAgentFlowSchemas::class, 'Prune the retired agentflow / agentflowrun schemas from OpenRegister'],
			'toolless'        => [ReportToolessAgents::class, 'Report agents with no tools configured (tool-scope-security-default)'],
			'agent builder'   => [SeedAgentBuilder::class, 'Seed the Agent builder agent and its skill (agents-plain-language-builder)'],
			'templates'       => [SeedAgentTemplates::class, 'Seed starter agent templates (agent-template-gallery)'],
			'bundled flows'   => [SeedBundledFlows::class, 'Seed the bundled hydra flows (disabled, ownerless)'],
			'triage agent'    => [SeedHydraTriageAgent::class, 'Seed the Hydra Triage agent (hydra-console-agent-leaves)'],
		];
	}//end names()

	/**
	 * A repair step names itself without its collaborators.
	 *
	 * @param class-string<IRepairStep> $class The step.
	 * @param string                    $name  The expected name.
	 *
	 * @return void
	 */
	#[DataProvider('names')]
	public function testTheStepNamesItself(string $class, string $name): void {
		$this->assertSame($name, (new ReflectionClass($class))->newInstanceWithoutConstructor()->getName());
	}//end testTheStepNamesItself()

	/**
	 * The migration and seed value objects carry what they were given.
	 *
	 * @return void
	 */
	public function testTheValueObjectsCarryTheirFields(): void {
		$output = $this->createMock(IOutput::class);
		$entity = new ObjectEntity();
		$entity->setUuid('c-1');

		$family = new FamilyMigration(output: $output, sourceSchema: 'agentconversation', targetSchema: 'agentsession');
		$this->assertSame(['agentconversation', 'agentsession'], [$family->sourceSchema, $family->targetSchema]);
		$this->assertSame($output, $family->output);

		$migrated = new MigratedConversation(sourceSchema: 'agentconversation', targetSchema: 'agentsession', uuid: 'c-1', source: $entity);
		$this->assertSame('c-1', $migrated->uuid);
		$this->assertSame($entity, $migrated->source);

		$target = new ProvenanceTarget(targetSchema: 'agentsession', uuid: 'c-1');
		$this->assertSame(['agentsession', 'c-1'], [$target->targetSchema, $target->uuid]);

		$seed = new LearningsSeedTarget(skill: $entity, output: $output);
		$this->assertSame($entity, $seed->skill);
		$this->assertNull($seed->refreshed);
		$this->assertSame(['a'], (new LearningsSeedTarget(skill: $entity, output: $output, refreshed: ['a']))->refreshed);
	}//end testTheValueObjectsCarryTheirFields()
}//end class
