<?php

/**
 * The SkillDraft schema and Skill.lastAcceptedVersionAt (skill-self-improvement):
 * declared as the spec lists them, optional, inert, and a skill made before
 * them stays valid with no backfill.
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
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-the-skilldraft-schema-and-skilllastacceptedversionat-are-optional-inert-register-fields
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real payloads against the register's SkillDraft and Skill schemas.
 */
class SkillDraftSchemaShapeTest extends TestCase {

	private const UUID = '5f0c6a3e-1d2b-4c8e-9a7f-3b2d1e0f4a51';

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
	 * Whether a payload validates against one of the register's schemas.
	 *
	 * @param string               $schema  The schema name.
	 * @param array<string, mixed> $payload The object to validate.
	 *
	 * @return bool
	 */
	private function valid(string $schema, array $payload): bool {
		$node = json_decode(json: (string)json_encode($this->register->components->schemas->$schema));
		$this->stripSlugRefs(node: $node);
		return (new Validator())->validate(json_decode(json: (string)json_encode($payload)), $node)->isValid();

	}//end valid()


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
	 * The `agentskilldraft` schema carries every listed property, the two enums
	 * and the `proposed` default, requires only `skillId`, and has no conditional
	 * blocks.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#the-upgraded-register-exposes-the-skilldraft-schema
	 *
	 * @return void
	 */
	public function testTheRegisterExposesTheSkillDraftSchema(): void {
		$draft = $this->register->components->schemas->SkillDraft;
		$listed = [
			'skillId', 'baseVersionId', 'trigger', 'status', 'proposedFrontmatter', 'proposedBody', 'proposedFiles',
			'provenance', 'scanVerdict', 'scanReport', 'evalEvidence', 'noEvalEvidence', 'approvalId',
			'editedBeforeAccept', 'editedBy', 'rejectedLearningRefs', 'auditNote', 'decidedBy', 'decidedAt',
		];

		$this->assertSame('agentskilldraft', $draft->slug);
		$this->assertSame(['skillId'], $draft->required);
		foreach ($listed as $property) {
			$this->assertObjectHasProperty($property, $draft->properties, $property);
		}

		$this->assertSame(['threshold', 'regression', 'manual'], $draft->properties->trigger->enum);
		$this->assertSame(['proposed', 'awaiting-approval', 'accepted', 'rejected', 'discarded'], $draft->properties->status->enum);
		$this->assertSame('proposed', $draft->properties->status->default);
		foreach (['if', 'then', 'else', 'allOf'] as $keyword) {
			$this->assertObjectNotHasProperty($keyword, $draft, $keyword);
		}

		$this->assertTrue($this->valid(schema: 'SkillDraft', payload: ['skillId' => self::UUID]));
		$this->assertTrue($this->valid(schema: 'SkillDraft', payload: ['skillId' => self::UUID, 'trigger' => 'regression', 'status' => 'awaiting-approval']));
		$this->assertFalse($this->valid(schema: 'SkillDraft', payload: ['trigger' => 'manual']));
		$this->assertFalse($this->valid(schema: 'SkillDraft', payload: ['skillId' => self::UUID, 'status' => 'merged']));
		$this->assertFalse($this->valid(schema: 'SkillDraft', payload: ['skillId' => self::UUID, 'trigger' => 'nightly']));

	}//end testTheRegisterExposesTheSkillDraftSchema()


	/**
	 * A skill made before `lastAcceptedVersionAt` existed validates unchanged, and
	 * the field is an optional date-time with no default to backfill it.
	 *
	 * @spec openspec/specs/skill-self-improvement/spec.md#existing-skills-stay-valid-when-the-field-is-added
	 *
	 * @return void
	 */
	public function testAnExistingSkillStaysValidWithoutLastAcceptedVersionAt(): void {
		$skill = $this->register->components->schemas->Skill;
		$field = $skill->properties->lastAcceptedVersionAt;

		$this->assertSame('string', $field->type);
		$this->assertSame('date-time', $field->format);
		$this->assertFalse(property_exists($field, 'default'));
		$this->assertNotContains('lastAcceptedVersionAt', (array)($skill->required ?? []));
		$this->assertTrue($this->valid(schema: 'Skill', payload: ['name' => 'meeting-notes', 'state' => 'active', 'body' => '# Notes']));

	}//end testAnExistingSkillStaysValidWithoutLastAcceptedVersionAt()
}//end class
