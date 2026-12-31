<?php

/**
 * The tender-summary demo seed adds its learnings files once, with the level evidence that goes with them.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec exclude Seed data for the demo skill, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\EnsuresTenderSummaryLearnings;
use OCA\Hermiq\Repair\Seed\LearningsSeedTarget;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversTrait(\OCA\Hermiq\Repair\EnsuresTenderSummaryLearnings::class)]
#[UsesClass(LearningsSeedTarget::class)]
class EnsuresTenderSummaryLearningsTest extends TestCase {

	/**
	 * A class that uses the trait, with the seed step made callable.
	 *
	 * @return object
	 */
	private function seeder(): object {
		return new class {
			use EnsuresTenderSummaryLearnings;

			private const REGISTER_SLUG = 'hermiq';

			private const SKILL_SCHEMA = 'agentskill';

			/**
			 * Expose the private seed step.
			 *
			 * @param ObjectService       $service The object service.
			 * @param LearningsSeedTarget $target  The target.
			 *
			 * @return void
			 */
			public function seed(ObjectService $service, LearningsSeedTarget $target): void {
				$this->ensureLearningsSeed(objectService: $service, target: $target);
			}
		};

	}//end seeder()

	/**
	 * Run the seed step on a skill with the given data.
	 *
	 * @param array<string, mixed>      $data      The skill's stored object.
	 * @param array<string, mixed>|null $refreshed The freshness-refreshed copy, or null.
	 * @param ObjectService             $service   The object service that receives the save.
	 * @param IOutput                   $output    The repair output.
	 *
	 * @return void
	 */
	private function seedSkill(array $data, ?array $refreshed, ObjectService $service, IOutput $output): void {
		$skill = $this->createMock(ObjectEntity::class);
		$skill->method('getObject')->willReturn($data);
		$skill->method('getUuid')->willReturn('skill-uuid');

		$step = $this->seeder();

		$step->seed($service, new LearningsSeedTarget(skill: $skill, output: $output, refreshed: $refreshed));
	}//end seedSkill()

	/**
	 * The seed text carries one promoted marker per learning and the five section headings.
	 *
	 * @return void
	 */
	public function testSeedContentCarriesTheSectionsAndMarkers(): void {
		$content = $this->seeder()::seedLearningsContent();

		foreach (['Patterns That Work', 'Mistakes to Avoid', 'Domain Knowledge', 'Open Questions', 'Consolidated Principles'] as $heading) {
			$this->assertStringContainsString('## ' . $heading, $content);
		}

		$this->assertSame(6, substr_count($content, '<!-- promoted ' . gmdate('Y-m-d') . ' | runs: '));
		$this->assertSame(2, substr_count($this->seeder()::seedCandidatesContent(), "\n"));
	}//end testSeedContentCarriesTheSectionsAndMarkers()

	/**
	 * The level-6 evidence counts what the seed files hold.
	 *
	 * @return void
	 */
	public function testLevelSixEvidenceMatchesTheSeedFiles(): void {
		$evidence = $this->seeder()::seedL6Evidence();

		$this->assertSame(2, $evidence['candidateCount']);
		$this->assertSame(6, $evidence['learningsCount']);
		$this->assertSame(gmdate('Y-m-d') . 'T09:00:00+00:00', $evidence['lastCaptureAt']);
		$this->assertSame($evidence['lastCaptureAt'], $evidence['lastPromotedAt']);
	}//end testLevelSixEvidenceMatchesTheSeedFiles()

	/**
	 * A skill without the files gains both of them and the level-6 evidence, and is saved.
	 *
	 * @return void
	 */
	public function testAMissingSeedIsAddedWithItsEvidence(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('saveObject')->with(
			$this->callback(function (array $object): bool {
				$names = array_column($object['files'], 'name');
				return $names === ['learnings.md', 'learning-candidates.md']
					&& $object['levelEvidence']['l6']['learningsCount'] === 6;
			})
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('gained the demo learnings files'));

		$this->seedSkill(data: ['files' => []], refreshed: null, service: $service, output: $output);
	}//end testAMissingSeedIsAddedWithItsEvidence()

	/**
	 * A skill that has both files and no refreshed copy is left alone and nothing is saved.
	 *
	 * @return void
	 */
	public function testAPresentSeedIsSkipped(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->never())->method('saveObject');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('already present (learnings included)'));

		$files = [['name' => 'learnings.md', 'content' => 'x'], ['name' => 'learning-candidates.md', 'content' => 'y']];
		$this->seedSkill(data: ['files' => $files], refreshed: null, service: $service, output: $output);
	}//end testAPresentSeedIsSkipped()

	/**
	 * A present seed with a refreshed copy is saved from that copy, without touching its files or evidence.
	 *
	 * @return void
	 */
	public function testARefreshedSeedIsSavedWithItsFilesKept(): void {
		$files = [['name' => 'learnings.md', 'content' => 'x'], ['name' => 'learning-candidates.md', 'content' => 'y']];
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('saveObject')->with(
			$this->callback(fn (array $object): bool => $object['files'] === $files && $object['fresh'] === true && isset($object['levelEvidence']) === false)
		);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('freshness refreshed'));

		$this->seedSkill(data: ['files' => []], refreshed: ['files' => $files, 'fresh' => true], service: $service, output: $output);
	}//end testARefreshedSeedIsSavedWithItsFilesKept()

	/**
	 * Existing level-6 evidence is not overwritten when only a file is missing.
	 *
	 * @return void
	 */
	public function testExistingEvidenceIsKept(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())->method('saveObject')->with(
			$this->callback(fn (array $object): bool => $object['levelEvidence']['l6'] === ['learningsCount' => 1])
		);
		$output = $this->createMock(IOutput::class);

		$this->seedSkill(
			data: ['files' => [['name' => 'learnings.md']], 'levelEvidence' => ['l6' => ['learningsCount' => 1]]],
			refreshed: null,
			service: $service,
			output: $output
		);
	}//end testExistingEvidenceIsKept()
}//end class
