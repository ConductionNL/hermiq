<?php

/**
 * The Skill schema's three GitHub provenance fields (skills-catalog): optional
 * strings, `publishedAt` a date-time, and a skill without them stays valid.
 *
 * @category Tests
 * @package  OCA\Hermiq\Tests\Unit\Settings
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/skills-catalog/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real Skill payloads against the register's own Skill schema.
 */
class SkillProvenanceSchemaShapeTest extends TestCase {

	private const PROVENANCE = ['githubOwner', 'githubRepo', 'publishedAt'];

	/**
	 * The decoded register, as objects.
	 *
	 * @var object
	 */
	private object $register;


	/**
	 * Load the register fresh for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->register = json_decode(json: (string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'));

	}//end setUp()


	/**
	 * Whether a payload validates against the register's Skill schema.
	 *
	 * @param array<string, mixed> $payload The object to validate.
	 *
	 * @return bool
	 */
	private function validSkill(array $payload): bool {
		$node = json_decode(json: (string)json_encode($this->register->components->schemas->Skill));
		$this->stripSlugRefs(node: $node);
		return (new Validator())->validate(json_decode(json: (string)json_encode($payload)), $node)->isValid();

	}//end validSkill()


	/**
	 * Remove every `$ref` that is not a JSON pointer (OpenRegister resolves slugs, not the validator).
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

			$this->stripSlugRefs(node: $child);
		}

	}//end stripSlugRefs()


	/**
	 * The register is at 0.14.0 or later and its Skill schema exposes the three
	 * provenance fields as optional strings, `publishedAt` typed date-time.
	 *
	 * @spec openspec/specs/skills-catalog/spec.md#the-skill-schema-exposes-the-three-optional-provenance-fields-after-re-import
	 *
	 * @return void
	 */
	public function testTheSkillSchemaExposesTheThreeOptionalProvenanceFields(): void {
		$this->assertTrue(version_compare((string)$this->register->info->version, '0.14.0', '>='));

		$skill = $this->register->components->schemas->Skill;
		foreach (self::PROVENANCE as $field) {
			$this->assertObjectHasProperty($field, $skill->properties, $field);
			$this->assertSame('string', $skill->properties->$field->type, $field);
			$this->assertNotContains($field, (array)($skill->required ?? []), $field);
		}

		$this->assertSame('date-time', $skill->properties->publishedAt->format);
		$this->assertFalse(isset($skill->properties->githubOwner->format));
		$this->assertFalse(isset($skill->properties->githubRepo->format));

		$published = [
			'name'        => 'pdf-summary',
			'githubOwner' => 'ConductionNL',
			'githubRepo'  => 'skills',
			'publishedAt' => '2026-12-19T10:00:00+00:00',
		];
		$this->assertTrue($this->validSkill(payload: $published));
		$this->assertFalse($this->validSkill(payload: ['name' => 'pdf-summary', 'githubOwner' => 42]));

	}//end testTheSkillSchemaExposesTheThreeOptionalProvenanceFields()


	/**
	 * A skill made before the fields existed (no provenance at all) still
	 * validates unchanged, and no field carries a default that would backfill it.
	 *
	 * @spec openspec/specs/skills-catalog/spec.md#existing-skills-stay-valid-and-unchanged-when-the-fields-are-added
	 *
	 * @return void
	 */
	public function testAnExistingSkillWithoutProvenanceStaysValidAndIsNotBackfilled(): void {
		$existing = [
			'name'        => 'meeting-notes',
			'description' => 'Turns a transcript into minutes',
			'body'        => "# Meeting notes\n\nSummarise the decisions.",
			'state'       => 'active',
		];
		$this->assertTrue($this->validSkill(payload: $existing));

		$skill = $this->register->components->schemas->Skill;
		foreach (self::PROVENANCE as $field) {
			$this->assertFalse(property_exists($skill->properties->$field, 'default'), $field . ' must not default');
		}

	}//end testAnExistingSkillWithoutProvenanceStaysValidAndIsNotBackfilled()
}//end class
