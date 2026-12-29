<?php

/**
 * Hermiq EnsuresTenderSummaryLearnings trait.
 *
 * The demo learnings the `tender-summary` seed skill carries (skill-learnings): the
 * demo file contents and l6 evidence, and the upgrade-path write that adds whatever
 * an existing seed lacks.
 *
 * @category Repair
 * @package  OCA\Hermiq\Repair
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
 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
 */

declare(strict_types=1);

namespace OCA\Hermiq\Repair;

use OCA\Hermiq\Repair\Seed\LearningsSeedTarget;
use OCA\Hermiq\Repair\Seed\SeedSkillRun;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Demo learnings for the tender-summary seed; the using class defines REGISTER_SLUG and SKILL_SCHEMA.
 */
trait EnsuresTenderSummaryLearnings {

	/**
	 * Add the missing demo learnings artifacts to the stored tender-summary seed.
	 *
	 * @param SeedSkillRun $run       OpenRegister's ObjectService, progress reporting and the skill's name.
	 * @param ObjectEntity $existing  The stored skill.
	 * @param array|null   $refreshed The freshness payload, or null when the skill is untouchable.
	 *
	 * @phpstan-param array<string, mixed>|null $refreshed
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private function ensureLearningsFor(SeedSkillRun $run, ObjectEntity $existing, ?array $refreshed): void {
		$target = new LearningsSeedTarget(skill: $existing, output: $run->output, refreshed: $refreshed);
		$this->ensureLearningsSeed(objectService: $run->objectService, target: $target);
	}//end ensureLearningsFor()

	/**
	 * The demo `learnings.md` (skill-learnings): the five fixed sections with six
	 * consultancy-context entries; Consolidated Principles deliberately EMPTY —
	 * consolidation (`skill-self-improvement`) has not run, so the maturity scorecard
	 * stays honest. Entry provenance markers use nil-UUID placeholders only.
	 *
	 * @return string The demo learnings content.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	public static function seedLearningsContent(): string {
		$date = self::seedDate();

		$nilRun = '00000000-0000-0000-0000-000000000000';
		$marker = '<!-- promoted ' . $date . ' | runs: ' . $nilRun . ' -->';
		$markdown = "# Learnings\n\n";
		$markdown .= "## Patterns That Work\n\n";
		$markdown .= '- Quoting the award-criteria weights verbatim avoids a manual re-check by the bid team. ' . $marker . "\n";
		$markdown .= '- Leading the summary with the submission deadline speeds the go/no-go call. ' . $marker . "\n\n";
		$markdown .= "## Mistakes to Avoid\n\n";
		$markdown .= '- Do not infer an estimated value when the notice says "not stated" — flag it instead. ' . $marker . "\n";
		$markdown .= '- Do not merge lots with different CPV codes into one summary block. ' . $marker . "\n\n";
		$markdown .= "## Domain Knowledge\n\n";
		$markdown .= '- TED deadlines are CET, not the contracting authority\'s local time. ' . $marker . "\n\n";
		$markdown .= "## Open Questions\n\n";
		$markdown .= '- Does the bid team want incumbent hints ranked above certification requirements? ' . $marker . "\n\n";
		$markdown .= "## Consolidated Principles\n";

		return $markdown;
	}//end seedLearningsContent()

	/**
	 * The demo `learning-candidates.md` (skill-learnings): two candidate lines in the
	 * EXACT normative grammar — one with a single nil-UUID run id, one with two — so
	 * the promotion job and the Learnings UI have real input on a fresh install.
	 *
	 * @return string The demo candidates content.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	public static function seedCandidatesContent(): string {
		$date = self::seedDate();

		return '- [' . $date . '] {domain} Framework agreements on TenderNed republish under a new notice id for each call-off. '
			. '<!-- runs: 00000000-0000-0000-0000-000000000000 -->' . "\n"
			. '- [' . $date . '] {patterns} Checking annex A for an incumbent before summarising saves a full re-read. '
			. '<!-- runs: 00000000-0000-0000-0000-000000000000,00000000-0000-0000-0000-000000000001 -->' . "\n";

	}//end seedCandidatesContent()

	/**
	 * The demo `levelEvidence.l6` activity matching the seeded files: 2 candidates,
	 * 6 promoted learnings, capture/promotion timestamps — deliberately NO
	 * `lastConsolidatedAt`, so L6 truthfully reads as not passed.
	 *
	 * @return array<string, mixed> The l6 evidence.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	public static function seedL6Evidence(): array {
		$stamp = self::seedDate() . 'T09:00:00+00:00';

		return [
			'candidateCount' => 2,
			'learningsCount' => 6,
			'lastCaptureAt' => $stamp,
			'lastPromotedAt' => $stamp,
		];

	}//end seedL6Evidence()

	/**
	 * The seed date for the demo learnings (today, UTC): a candidate seeded with a
	 * fixed historic date would be silently expired by the promotion job's 30-day
	 * rule on its very first pass, defeating the demo. Idempotency comes from the
	 * only-when-absent rule, not from byte-determinism.
	 *
	 * @return string Today's UTC date (`YYYY-MM-DD`).
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private static function seedDate(): string {
		return gmdate('Y-m-d');
	}//end seedDate()

	/**
	 * Add the missing demo learnings artifacts to an EXISTING tender-summary seed
	 * (upgrade path): each of the two files is added only when absent, and the l6
	 * activity is stamped only when no l6 evidence exists yet — an admin's edits and
	 * any real learnings activity are never overwritten. A `$refreshed` payload from
	 * `SeedFreshnessService` (fresh `lastActivityAt`, stale flipped back to active) is
	 * folded into the same single write; when both are no-ops, a re-run changes nothing.
	 *
	 * @param ObjectService $objectService The OpenRegister object service.
	 * @param LearningsSeedTarget $target The skill a learnings seed is ensured for.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private function ensureLearningsSeed(ObjectService $objectService, LearningsSeedTarget $target): void {
		$skill = $target->skill;
		$output = $target->output;
		$refreshed = $target->refreshed;
		$data = ($refreshed ?? $skill->getObject());
		$files = ($data['files'] ?? []);
		if (is_array($files) === false) {
			$files = [];
		}

		$seeded = $this->withSeedFiles(files: $files);
		$filesAdded = (count($seeded) !== count($files));
		if ($filesAdded === true) {
			$data = $this->withSeedEvidence(data: $data);
		}

		if ($filesAdded === false && $refreshed === null) {
			$output->info('tender-summary seed already present (learnings included) — skipped.');
			return;
		}

		$data['files'] = array_values($seeded);

		$objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::SKILL_SCHEMA),
				uuid: (string)$skill->getUuid()
			),
			_rbac: false,
			_multitenancy: false
		);

		if ($filesAdded === true) {
			$output->info('tender-summary seed gained the demo learnings files.');
			return;
		}

		$output->info('tender-summary seed already present — freshness refreshed.');

	}//end ensureLearningsSeed()

	/**
	 * The skill's files with each demo learnings file appended when it is absent.
	 *
	 * @param array<int|string, mixed> $files The skill's `files` array.
	 *
	 * @return array<int|string, mixed> The files, with the missing demo files added.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private function withSeedFiles(array $files): array {
		if ($this->hasFile(files: $files, name: 'learnings.md') === false) {
			$files[] = [
				'name' => 'learnings.md',
				'content' => self::seedLearningsContent(),
			];
		}

		if ($this->hasFile(files: $files, name: 'learning-candidates.md') === false) {
			$files[] = [
				'name' => 'learning-candidates.md',
				'content' => self::seedCandidatesContent(),
			];
		}

		return $files;

	}//end withSeedFiles()

	/**
	 * The payload with the demo l6 activity stamped, unless l6 evidence already exists.
	 *
	 * @param array<string, mixed> $data The skill payload.
	 *
	 * @return array<string, mixed> The payload, with `levelEvidence.l6` set when it was empty.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private function withSeedEvidence(array $data): array {
		$evidence = ($data['levelEvidence'] ?? []);
		if (is_array($evidence) === false) {
			$evidence = [];
		}

		$l6Evidence = ($evidence['l6'] ?? []);
		if (is_array($l6Evidence) === false || $l6Evidence === []) {
			$evidence['l6'] = self::seedL6Evidence();
			$data['levelEvidence'] = $evidence;
		}

		return $data;

	}//end withSeedEvidence()

	/**
	 * Whether the `files` array already carries an entry with the given name.
	 *
	 * @param array<int, mixed> $files The skill's `files` array.
	 * @param string $name The entry name.
	 *
	 * @return bool True when present.
	 *
	 * @spec openspec/specs/skill-learnings/spec.md#requirement-one-seeded-skill-demonstrates-the-learnings-shape
	 */
	private function hasFile(array $files, string $name): bool {
		foreach ($files as $file) {
			if (is_array($file) === true && (string)($file['name'] ?? '') === $name) {
				return true;
			}
		}

		return false;
	}//end hasFile()
}//end trait
