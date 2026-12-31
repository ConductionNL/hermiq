<?php

/**
 * The agent-engine schemas of the Hermiq register: what Agent, Conversation, Message
 * and Feedback accept and refuse (agent-engine-schemas).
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
 * @spec openspec/specs/agent-engine-schemas/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real payloads against the register's own engine schemas.
 */
class AgentEngineSchemasShapeTest extends TestCase {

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
	 * An agent with only a name validates, and the schema defaults it to active, private and no grants.
	 *
	 * @spec openspec/specs/agent-engine-schemas/spec.md#agent-schema-is-importable-into-the-hermiq-register
	 *
	 * @return void
	 */
	public function testAnAgentWithOnlyANameValidatesWithItsDefaults(): void {
		$agent = $this->register->components->schemas->Agent;

		$this->assertTrue($this->valid(schema: 'Agent', payload: ['name' => 'Permit assistant']));
		$this->assertFalse($this->valid(schema: 'Agent', payload: ['description' => 'no name']));
		$this->assertSame(['name'], $agent->required);
		$this->assertTrue($agent->properties->active->default);
		$this->assertTrue($agent->properties->isPrivate->default);
		$this->assertSame([], $agent->properties->tools->default);

	}//end testAnAgentWithOnlyANameValidatesWithItsDefaults()


	/**
	 * A conversation names its agent by uuid; that is all it needs, and it cannot go without it.
	 *
	 * @spec openspec/specs/agent-engine-schemas/spec.md#conversation-schema-is-importable-and-references-an-agent-by-uuid
	 *
	 * @return void
	 */
	public function testAConversationReferencesItsAgentByUuid(): void {
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID]));
		$this->assertFalse($this->valid(schema: 'Conversation', payload: ['title' => 'No agent']));
		$this->assertSame('uuid', $this->register->components->schemas->Conversation->properties->agentId->format);

	}//end testAConversationReferencesItsAgentByUuid()


	/**
	 * A message keeps its companion context as an object, and a role outside the four is refused.
	 *
	 * @spec openspec/specs/agent-engine-schemas/spec.md#message-schema-is-importable-and-preserves-the-companion-context-snapshot
	 *
	 * @return void
	 */
	public function testAMessageKeepsItsContextAndRefusesAnUnknownRole(): void {
		$context = ['appId' => 'openregister', 'pageKind' => 'detail', 'capturedAt' => '2026-12-19T10:00:00Z'];
		$message = ['conversationId' => self::UUID, 'role' => 'user', 'content' => 'Hallo', 'context' => $context];

		$this->assertTrue($this->valid(schema: 'Message', payload: $message));
		foreach (['system', 'user', 'assistant', 'tool'] as $role) {
			$this->assertTrue($this->valid(schema: 'Message', payload: ['role' => $role] + $message), $role);
		}

		$this->assertFalse($this->valid(schema: 'Message', payload: ['role' => 'moderator'] + $message));
		$this->assertFalse($this->valid(schema: 'Message', payload: ['context' => 'appId=openregister'] + $message), 'the context is a structure, not a string');
		$this->assertSame('object', $this->register->components->schemas->Message->properties->context->type);

	}//end testAMessageKeepsItsContextAndRefusesAnUnknownRole()


	/**
	 * Feedback without any one of its references or its type is refused.
	 *
	 * @spec openspec/specs/agent-engine-schemas/spec.md#feedback-requires-its-uuid-references-and-type
	 *
	 * @return void
	 */
	public function testFeedbackRequiresItsReferencesAndType(): void {
		$feedback = [
			'messageId'      => self::UUID,
			'conversationId' => self::UUID,
			'agentId'        => self::UUID,
			'userId'         => 'alice',
			'type'           => 'positive',
		];

		$this->assertTrue($this->valid(schema: 'Feedback', payload: $feedback));
		foreach (['messageId', 'agentId', 'userId', 'type'] as $field) {
			$without = $feedback;
			unset($without[$field]);
			$this->assertFalse($this->valid(schema: 'Feedback', payload: $without), 'missing ' . $field);
		}

	}//end testFeedbackRequiresItsReferencesAndType()


	/**
	 * An AI feature that says nothing about labelling reads as not labelled.
	 *
	 * @spec openspec/specs/ai-feature-governance/spec.md
	 *
	 * @return void
	 */
	public function testAnAiFeatureDefaultsToNotLabelled(): void {
		$feature = $this->register->components->schemas->AiFeature;

		$this->assertSame('boolean', $feature->properties->outputsLabelled->type);
		$this->assertFalse($feature->properties->outputsLabelled->default);
		$this->assertNotContains('outputsLabelled', ($feature->required ?? []));

	}//end testAnAiFeatureDefaultsToNotLabelled()

	/**
	 * The Agent schema declares an empty tool list as its default, and that list grants nothing.
	 *
	 * @spec openspec/specs/agent-engine-schemas/spec.md
	 *
	 * @return void
	 */
	public function testAnAgentToolListDefaultsToEmptyAndGrantsNothing(): void {
		$tools = $this->register->components->schemas->Agent->properties->tools;

		$this->assertSame('array', $tools->type);
		$this->assertSame([], $tools->default);
		$this->assertStringContainsString('An EMPTY array grants NOTHING', $tools->description);

	}//end testAnAgentToolListDefaultsToEmptyAndGrantsNothing()


	/**
	 * The Agent schema's applicationSlug is an optional string and never required.
	 *
	 * @spec openspec/specs/hermiq-agent-application-slug/spec.md
	 *
	 * @return void
	 */
	public function testApplicationSlugIsOptionalOnTheAgentSchema(): void {
		$agent = $this->register->components->schemas->Agent;

		$this->assertSame('string', $agent->properties->applicationSlug->type);
		$this->assertNotContains('applicationSlug', ($agent->required ?? []));

	}//end testApplicationSlugIsOptionalOnTheAgentSchema()
}//end class
