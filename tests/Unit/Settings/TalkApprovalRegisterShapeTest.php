<?php

/**
 * The Talk-approval properties of the Hermiq register: what Approval accepts for the
 * room binding and the reaction provenance, what stays optional, and that every added
 * property is titled (talk-approval-reactions-schema).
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
 * @spec openspec/specs/talk-approval-reactions-schema/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real payloads against the register's own schemas.
 */
class TalkApprovalRegisterShapeTest extends TestCase {

	private const REQUESTED = '2026-12-01T10:00:00+00:00';

	/**
	 * The decoded register, as objects.
	 *
	 * @var object
	 */
	private object $register;


	/**
	 * Load the register fresh for each test (the validator needs the `$ref`s stripped).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->register = json_decode(json: (string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'));

	}//end setUp()


	/**
	 * Whether a payload validates against one of the register's schemas.
	 *
	 * @param string               $schema  The schema name (Approval).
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

			$this->stripSlugRefs(node: $child);
		}

	}//end stripSlugRefs()


	/**
	 * A schema's property definitions.
	 *
	 * @param string $schema The schema name.
	 *
	 * @return object
	 */
	private function properties(string $schema): object {
		return $this->register->components->schemas->$schema->properties;

	}//end properties()


	/**
	 * An approval records the room and message it was posted as, and both are strings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-an-approval-records-where-it-was-posted
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-the-message-binding-is-filterable
	 */
	public function testAnApprovalRecordsWhereItWasPosted(): void {
		$base = ['status' => 'pending', 'requestedAt' => self::REQUESTED];
		$this->assertTrue($this->valid(schema: 'Approval', payload: array_merge($base, ['talkRoomToken' => 'abc123', 'talkMessageId' => '4711'])));
		$this->assertFalse($this->valid(schema: 'Approval', payload: array_merge($base, ['talkMessageId' => ['no']])));
		$this->assertSame('string', $this->properties(schema: 'Approval')->talkMessageId->type);
		$this->assertSame('string', $this->properties(schema: 'Approval')->talkRoomToken->type);

	}//end testAnApprovalRecordsWhereItWasPosted()


	/**
	 * The Talk binding and the provenance are optional, so an approval from before them validates.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-the-binding-is-optional
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-existing-approvals-carry-no-provenance
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-re-importing-does-not-corrupt-the-schema
	 */
	public function testTheTalkBindingAndTheProvenanceAreOptional(): void {
		$schema = $this->register->components->schemas->Approval;
		$this->assertTrue($this->valid(schema: 'Approval', payload: ['status' => 'pending', 'requestedAt' => self::REQUESTED]));
		$this->assertTrue($this->valid(schema: 'Approval', payload: ['status' => 'approved', 'requestedAt' => self::REQUESTED, 'decidedBy' => 'alice', 'decidedAt' => self::REQUESTED]));
		$this->assertSame(['status', 'requestedAt'], $schema->required);

	}//end testTheTalkBindingAndTheProvenanceAreOptional()


	/**
	 * A decision taken by reaction is marked, next to the existing decidedBy and decidedAt.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-a-reaction-borne-decision-is-marked-as-such
	 */
	public function testAReactionBorneDecisionIsMarkedAsSuch(): void {
		$decided = ['status' => 'approved', 'requestedAt' => self::REQUESTED, 'decidedBy' => 'alice', 'decidedAt' => self::REQUESTED];
		$this->assertTrue($this->valid(schema: 'Approval', payload: array_merge($decided, ['decidedVia' => 'reaction'])));
		$this->assertFalse($this->valid(schema: 'Approval', payload: array_merge($decided, ['decidedVia' => ['reaction']])));
		$this->assertSame('string', $this->properties(schema: 'Approval')->decidedVia->type);

	}//end testAReactionBorneDecisionIsMarkedAsSuch()


	/**
	 * Every added property declares a non-empty title.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-approval-reactions-schema/spec.md#scenario-every-added-property-is-titled
	 */
	public function testEveryAddedPropertyIsTitled(): void {
		foreach (['talkRoomToken', 'talkMessageId', 'decidedVia'] as $name) {
			$this->assertIsString($this->properties(schema: 'Approval')->$name->title, $name);
			$this->assertNotSame('', trim($this->properties(schema: 'Approval')->$name->title), $name);
		}

	}//end testEveryAddedPropertyIsTitled()
}//end class
