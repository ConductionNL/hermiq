<?php

/**
 * The EvalDataset schema in the shipped register: what a dataset write may carry.
 *
 * A dataset is a plain OpenRegister object written through the generic object path,
 * so the schema in lib/Settings/hermiq_register.json is the only rule a create or an
 * update meets. These tests validate the payloads the dataset form and the skill link
 * send against that schema with Opis, and check that no route adds a bespoke write.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Register
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-evals/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Register;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates EvalDataset payloads against the real schema.
 *
 * @spec openspec/specs/agent-evals/spec.md
 */
class EvalDatasetSchemaTest extends TestCase {

	private const SKILL = '5f0c6a3e-1d2b-4c8e-9a7f-3b2d1e0f4a5c';

	/**
	 * The EvalDataset schema from the register file, with OpenRegister's slug `$ref`s
	 * removed (they name schemas, not JSON pointers).
	 *
	 * @return object The schema.
	 */
	private function schema(): object {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'));
		$schema   = $register->components->schemas->EvalDataset;
		$this->stripSlugRefs($schema);

		return $schema;
	}//end schema()

	/**
	 * Remove every `$ref` that is not a JSON pointer, recursively.
	 *
	 * @param mixed $node A schema node.
	 *
	 * @return void
	 */
	private function stripSlugRefs(mixed $node): void {
		if (is_object($node) === false && is_array($node) === false) {
			return;
		}

		foreach ($node as $key => $child) {
			if ($key === '$ref' && is_string($child) === true && str_starts_with($child, '#') === false) {
				unset($node->{'$ref'});
				continue;
			}

			$this->stripSlugRefs($child);
		}
	}//end stripSlugRefs()

	/**
	 * Whether a payload is a valid EvalDataset.
	 *
	 * @param array<string, mixed> $payload The payload a write sends.
	 *
	 * @return bool Whether the schema accepts it.
	 */
	private function valid(array $payload): bool {
		return (new Validator())->validate(json_decode((string)json_encode($payload)), $this->schema())->isValid();
	}//end valid()

	/**
	 * A dataset with a name and cases is accepted, and it needs both a name and a prompt per case.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#scenario-owner-creates-a-dataset-with-cases
	 */
	public function testADatasetWithANameAndCasesIsAccepted(): void {
		$this->assertTrue(
			$this->valid(
				[
					'name'  => 'Daily briefing smoke test',
					'cases' => [
						['prompt' => 'Summarise the day', 'expectationType' => 'contains', 'expectedSubstring' => 'agenda'],
						['prompt' => 'Is the tone polite?', 'expectationType' => 'rubric', 'rubric' => 'The answer is polite.'],
					],
				]
			)
		);
		$this->assertFalse($this->valid(['cases' => []]), 'A dataset without a name is refused.');
		$this->assertFalse(
			$this->valid(['name' => 'No prompt', 'cases' => [['expectationType' => 'contains']]]),
			'A case without a prompt is refused.'
		);
		$this->assertFalse(
			$this->valid(['name' => 'Odd type', 'cases' => [['prompt' => 'x', 'expectationType' => 'vibes']]]),
			'A case with an unknown expectation type is refused.'
		);
	}//end testADatasetWithANameAndCasesIsAccepted()

	/**
	 * Linking a skill sets `skillRefs` to uuids, unsetting it back to an empty list also saves.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#scenario-linking-a-skill-is-a-plain-object-write
	 */
	public function testLinkingAndUnlinkingASkillAreBothPlainWrites(): void {
		$this->assertTrue($this->valid(['name' => 'Skill eval', 'skillRefs' => [self::SKILL]]));
		$this->assertTrue($this->valid(['name' => 'Skill eval', 'skillRefs' => []]));
		$this->assertTrue($this->valid(['name' => 'Skill eval']), 'The link is optional.');
		$this->assertFalse(
			$this->valid(['name' => 'Skill eval', 'skillRefs' => ['not-a-uuid']]),
			'A reference that is not a skill uuid is refused.'
		);
	}//end testLinkingAndUnlinkingASkillAreBothPlainWrites()

	/**
	 * No route creates, updates or deletes a dataset: those writes use the generic object path.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-evals/spec.md#scenario-owner-creates-a-dataset-with-cases
	 */
	public function testNoBespokeRouteWritesADataset(): void {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';

		foreach ($routes['routes'] as $route) {
			$this->assertDoesNotMatchRegularExpression(
				'/^evalDataset#/i',
				(string)$route['name'],
				'Dataset create, update and delete use the generic object path.'
			);
		}
	}//end testNoBespokeRouteWritesADataset()
}//end class
