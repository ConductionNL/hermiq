<?php

/**
 * Repair steps: their display names, and the small helpers the seeds share.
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

use OCA\Hermiq\Repair\AssignToolAccessRequestsToSystem;
use OCA\Hermiq\Repair\BundledFlowDefinitions;
use OCA\Hermiq\Repair\CheckOpenRegisterCompatibility;
use OCA\Hermiq\Repair\CollectAppAgentTemplates;
use OCA\Hermiq\Repair\ColumnMigrationRun;
use OCA\Hermiq\Repair\EnableEngineOnInstall;
use OCA\Hermiq\Repair\FindsSeedObjectByName;
use OCA\Hermiq\Repair\InitializeSettings;
use OCA\Hermiq\Repair\MigrateAgentData;
use OCA\Hermiq\Repair\MirrorPendingApprovalsToTasks;
use OCA\Hermiq\Repair\MirrorSchedulesToEngineFlows;
use OCA\Hermiq\Repair\RemoveLegacyLlmKeys;
use OCA\Hermiq\Repair\SchemaPruneRun;
use OCA\Hermiq\Repair\ScopeExistingMemories;
use OCA\Hermiq\Repair\SeedBudgets;
use OCA\Hermiq\Repair\SeedComplianceControls;
use OCA\Hermiq\Repair\SeedModelPolicies;
use OCA\Hermiq\Repair\SeedSkillDraftExample;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Service\SchemaDeletionService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(\OCA\Hermiq\Repair\AssignToolAccessRequestsToSystem::class)]
#[CoversClass(\OCA\Hermiq\Repair\BundledFlowDefinitions::class)]
#[CoversClass(\OCA\Hermiq\Repair\CheckOpenRegisterCompatibility::class)]
#[CoversClass(\OCA\Hermiq\Repair\CollectAppAgentTemplates::class)]
#[CoversClass(\OCA\Hermiq\Repair\ColumnMigrationRun::class)]
#[CoversClass(\OCA\Hermiq\Repair\EnableEngineOnInstall::class)]
#[CoversTrait(\OCA\Hermiq\Repair\FindsSeedObjectByName::class)]
#[CoversClass(\OCA\Hermiq\Repair\InitializeSettings::class)]
#[CoversClass(\OCA\Hermiq\Repair\MigrateAgentData::class)]
#[CoversClass(\OCA\Hermiq\Repair\MirrorPendingApprovalsToTasks::class)]
#[CoversClass(\OCA\Hermiq\Repair\MirrorSchedulesToEngineFlows::class)]
#[CoversClass(\OCA\Hermiq\Repair\RemoveLegacyLlmKeys::class)]
#[CoversClass(\OCA\Hermiq\Repair\SchemaPruneRun::class)]
#[CoversClass(\OCA\Hermiq\Repair\ScopeExistingMemories::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedBudgets::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedComplianceControls::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedModelPolicies::class)]
#[CoversClass(\OCA\Hermiq\Repair\SeedSkillDraftExample::class)]
final class RepairStepNamesAndHelpersTest extends TestCase {

	/**
	 * Temporary files to remove.
	 *
	 * @var list<string>
	 */
	private array $tmp = [];

	/**
	 * Remove temporary files.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach (array_reverse($this->tmp) as $path) {
			is_dir($path) === true ? @rmdir($path) : @unlink($path);
		}

		parent::tearDown();
	}//end tearDown()

	/**
	 * Each repair step and the name it shows in `occ maintenance:repair`.
	 *
	 * @return array<string, array{0: class-string<IRepairStep>, 1: string}>
	 */
	public static function names(): array {
		return [
			'assign tool access'   => [AssignToolAccessRequestsToSystem::class, 'Give every tool-access request the system owner'],
			'compatibility'        => [CheckOpenRegisterCompatibility::class, "Verify OpenRegister provides Hermiq's agent-engine classes"],
			'app templates'        => [CollectAppAgentTemplates::class, 'Collect the agent templates installed apps offer (agents-bound-to-their-app)'],
			'engine on install'    => [EnableEngineOnInstall::class, 'Enable the Hermiq agent engine on a new install'],
			'settings'             => [InitializeSettings::class, 'Initialize Hermiq register and schemas via ConfigurationService'],
			'agent data'           => [MigrateAgentData::class, 'Migrate OpenRegister agent-engine data into hermiq-register objects (agent-data-migration)'],
			'mirror approvals'     => [MirrorPendingApprovalsToTasks::class, 'Mirror in-flight hermiq approvals as OpenRegister tasks'],
			'mirror schedules'     => [MirrorSchedulesToEngineFlows::class, 'Delegate eligible hermiq schedules to OpenRegister\'s schedule trigger'],
			'legacy keys'          => [RemoveLegacyLlmKeys::class, 'Remove the legacy cleartext LLM API keys (they live in the credential broker now)'],
			'memories'             => [ScopeExistingMemories::class, 'Make every existing agent memory the shared memory (memory-project-scopes)'],
			'budgets'              => [SeedBudgets::class, 'Seed cost-guardrail budgets (cost-guardrails)'],
			'compliance controls'  => [SeedComplianceControls::class, 'Seed compliance-control-packs catalogue (EU AI Act, ISO/IEC 42001, NIST AI RMF)'],
			'model policies'       => [SeedModelPolicies::class, 'Seed model policies (tenant-model-policy)'],
		];
	}//end names()

	/**
	 * A repair step names itself; the name needs none of its collaborators.
	 *
	 * @param class-string<IRepairStep> $class The step.
	 * @param string                    $name  The expected name.
	 *
	 * @return void
	 */
	#[DataProvider('names')]
	public function testTheStepNamesItself(string $class, string $name): void {
		$step = (new ReflectionClass($class))->newInstanceWithoutConstructor();

		$this->assertSame($name, $step->getName());
	}//end testTheStepNamesItself()

	/**
	 * A column migration run knows which columns its table has.
	 *
	 * @return void
	 */
	public function testAColumnMigrationRunKnowsItsColumns(): void {
		$run = new ColumnMigrationRun();
		$run->columns = ['soort', 'kind'];

		$this->assertTrue($run->has(column: 'soort'));
		$this->assertFalse($run->has(column: 'referentie'));
	}//end testAColumnMigrationRunKnowsItsColumns()

	/**
	 * A schema prune run carries its collaborators.
	 *
	 * @return void
	 */
	public function testASchemaPruneRunCarriesItsCollaborators(): void {
		$output = $this->createMock(IOutput::class);
		$run = new SchemaPruneRun(
			schemaMapper: $this->createMock(SchemaMapper::class),
			registerMapper: $this->createMock(RegisterMapper::class),
			deletionService: $this->createMock(SchemaDeletionService::class),
			output: $output
		);

		$this->assertSame($output, $run->output);
	}//end testASchemaPruneRunCarriesItsCollaborators()

	/**
	 * A bundled flow file without a name is reported, not loaded.
	 *
	 * @return void
	 */
	public function testABundledFlowWithoutANameIsReported(): void {
		$dir = sys_get_temp_dir() . '/hermiq-flows-' . bin2hex(random_bytes(4));
		mkdir($dir);
		$this->tmp[] = $dir;
		file_put_contents($dir . '/a.flow.json', '{"nodes": []}');
		file_put_contents($dir . '/b.flow.json', '{"name": "B"}');
		$this->tmp[] = $dir . '/a.flow.json';
		$this->tmp[] = $dir . '/b.flow.json';

		$all = (new BundledFlowDefinitions(directory: $dir))->all();

		$this->assertSame(['data' => null, 'error' => 'not a flow definition with a name'], $all['a.flow.json']);
		$this->assertSame(['data' => ['name' => 'B'], 'error' => null], $all['b.flow.json']);
	}//end testABundledFlowWithoutANameIsReported()

	/**
	 * An object service that finds the given rows.
	 *
	 * @param array<int, mixed> $rows The rows.
	 *
	 * @return ObjectService
	 */
	private function objectsFinding(array $rows): ObjectService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturn($rows);
		return $objects;
	}//end objectsFinding()

	/**
	 * A named entity.
	 *
	 * @param string $uuid The uuid.
	 * @param string $name The name.
	 *
	 * @return ObjectEntity
	 */
	private static function named(string $uuid, string $name): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject(['name' => $name]);
		return $entity;
	}//end named()

	/**
	 * Finding a seed by name skips rows that are not objects and objects of another name.
	 *
	 * @return void
	 */
	public function testFindingASeedByNameSkipsStrayRows(): void {
		$finder = new class {
			use FindsSeedObjectByName;

			private const REGISTER_SLUG = 'hermiq';

			/**
			 * Expose the lookup.
			 *
			 * @param ObjectService $objects The objects.
			 * @param string        $name    The name.
			 *
			 * @return ObjectEntity|null
			 */
			public function find(ObjectService $objects, string $name): ?ObjectEntity {
				return $this->findByName(objectService: $objects, schema: 'agent', name: $name);
			}
		};
		$match = self::named('a2', 'Inkoopassistent');

		$this->assertSame($match, $finder->find($this->objectsFinding(['junk', self::named('a1', 'Other'), $match]), 'Inkoopassistent'));
		$this->assertNull($finder->find($this->objectsFinding(['junk']), 'Inkoopassistent'));
	}//end testFindingASeedByNameSkipsStrayRows()

	/**
	 * The skill-draft example finds its skill by name, skipping stray rows.
	 *
	 * @return void
	 */
	public function testTheSkillDraftExampleFindsItsSkillByName(): void {
		$step = (new ReflectionClass(SeedSkillDraftExample::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(SeedSkillDraftExample::class, 'findSkillByName');
		$match = self::named('s2', 'Skill');

		$this->assertSame($match, $method->invoke($step, $this->objectsFinding(['junk', self::named('s1', 'Other'), $match]), 'Skill'));
	}//end testTheSkillDraftExampleFindsItsSkillByName()
}//end class
