<?php

/**
 * The Talk-bridge properties of the Hermiq register: what Conversation, Message and
 * Agent accept, what stays optional, and that every added property is titled
 * (talk-chat-bridge-schema).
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
 * @spec openspec/specs/talk-chat-bridge-schema/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Validates real payloads against the register's own schemas.
 */
class TalkBridgeRegisterShapeTest extends TestCase {

	private const UUID = '5f0c6a3e-1d2b-4c8e-9a7f-3b2d1e0f4a51';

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
	 * @param string               $schema  The schema name (Conversation, Message or Agent).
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
	 * A conversation keeps its bound room token, and the token is a top-level string.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-a-conversation-stores-its-bound-room-token
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-the-binding-is-filterable-at-the-top-level
	 */
	public function testAConversationStoresItsBoundRoomToken(): void {
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID, 'talkRoomToken' => 'abc123']));
		$this->assertFalse($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID, 'talkRoomToken' => ['not', 'a string']]));
		$this->assertSame('string', $this->properties(schema: 'Conversation')->talkRoomToken->type);
		$this->assertObjectNotHasProperty('talkRoomToken', $this->properties(schema: 'Conversation')->metadata->properties ?? new \stdClass());
		$this->assertObjectNotHasProperty('allOf', $this->register->components->schemas->Conversation);
		$this->assertObjectNotHasProperty('if', $this->register->components->schemas->Conversation);

	}//end testAConversationStoresItsBoundRoomToken()


	/**
	 * Everything the Talk bridge added is optional, so a conversation or message
	 * from before it still validates.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-talkroomtoken-is-optional
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-a-pre-existing-conversation-still-validates
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-re-importing-the-register-does-not-corrupt-the-schemas
	 */
	public function testTheTalkBridgePropertiesAreOptional(): void {
		$schemas = $this->register->components->schemas;
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID]));
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['title' => 'Old', 'userId' => 'alice', 'agentId' => self::UUID, 'metadata' => ['source' => 'web']]));
		$this->assertSame(['agentId'], $schemas->Conversation->required);
		$this->assertSame(['conversationId', 'role'], $schemas->Message->required);
		$this->assertNotContains('talkEnabled', $schemas->Agent->required);

	}//end testTheTalkBridgePropertiesAreOptional()


	/**
	 * A shared conversation lists its participants in order, and an unset roster is valid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-a-shared-conversation-lists-its-participants
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-an-unset-roster-means-owner-only
	 */
	public function testASharedConversationListsItsParticipants(): void {
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID, 'participants' => ['alice', 'bob']]));
		$this->assertFalse($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID, 'participants' => 'alice']));
		$this->assertSame('array', $this->properties(schema: 'Conversation')->participants->type);
		$this->assertSame('string', $this->properties(schema: 'Conversation')->participants->items->type);
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID]));

	}//end testASharedConversationListsItsParticipants()


	/**
	 * A user turn carries its author, an assistant turn has none.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-a-user-turn-records-who-sent-it
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-an-assistant-turn-has-no-author
	 */
	public function testAUserTurnRecordsWhoSentItAndAnAssistantTurnHasNoAuthor(): void {
		$user = ['conversationId' => self::UUID, 'role' => 'user', 'authorId' => 'alice', 'authorDisplayName' => 'Alice Jansen'];
		$this->assertTrue($this->valid(schema: 'Message', payload: $user));
		$this->assertFalse($this->valid(schema: 'Message', payload: ['conversationId' => self::UUID, 'role' => 'user', 'authorId' => 7]));
		$this->assertTrue($this->valid(schema: 'Message', payload: ['conversationId' => self::UUID, 'role' => 'assistant']));

	}//end testAUserTurnRecordsWhoSentItAndAnAssistantTurnHasNoAuthor()


	/**
	 * An agent opts in to Talk with a boolean that defaults to unreachable.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-an-agent-opts-in-to-talk
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-existing-agents-default-to-unreachable
	 */
	public function testAnAgentOptsInToTalkAndDefaultsToUnreachable(): void {
		$this->assertTrue($this->valid(schema: 'Agent', payload: ['name' => 'Helper', 'talkEnabled' => true]));
		$this->assertFalse($this->valid(schema: 'Agent', payload: ['name' => 'Helper', 'talkEnabled' => 'yes']));
		$this->assertTrue($this->valid(schema: 'Agent', payload: ['name' => 'Old agent']));
		$this->assertFalse($this->properties(schema: 'Agent')->talkEnabled->default);

	}//end testAnAgentOptsInToTalkAndDefaultsToUnreachable()


	/**
	 * Every added property declares a non-empty title.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-every-added-property-is-titled
	 */
	public function testEveryAddedPropertyIsTitled(): void {
		$added = [
			'Conversation' => ['talkRoomToken', 'participants'],
			'Message'      => ['authorId', 'authorDisplayName'],
		];
		foreach ($added as $schema => $names) {
			foreach ($names as $name) {
				$this->assertIsString($this->properties(schema: $schema)->$name->title, "$schema.$name");
				$this->assertNotSame('', trim($this->properties(schema: $schema)->$name->title), "$schema.$name");
			}
		}

	}//end testEveryAddedPropertyIsTitled()


	/**
	 * The import only updates already-existing schemas when info.version rose past the
	 * release that carried the Talk properties (0.19.3 -> 0.20.0), and the property a
	 * room-token filter targets is a plain string on the Conversation schema.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-the-version-bump-makes-the-import-land
	 */
	public function testTheVersionBumpMakesTheImportLand(): void {
		$version = (string)$this->register->info->version;
		$this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
		$this->assertGreaterThanOrEqual(0, version_compare($version, '0.20.0'), 'info.version must not drop below the bump that shipped the Talk properties');

		$token = $this->properties(schema: 'Conversation')->talkRoomToken;
		$this->assertSame('string', $token->type);
		$this->assertTrue($this->valid(schema: 'Conversation', payload: ['agentId' => self::UUID, 'talkRoomToken' => 'abc123xy']));

	}//end testTheVersionBumpMakesTheImportLand()


	/**
	 * The author's display name is stored as plain text captured at send time, so a later rename
	 * cannot change it: the schema holds a string, not a reference resolved on read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-display-name-survives-a-rename
	 */
	public function testADisplayNameSurvivesARename(): void {
		$name = $this->properties(schema: 'Message')->authorDisplayName;
		$this->assertSame('string', $name->type);
		$this->assertObjectNotHasProperty('$ref', $name);
		$this->assertObjectNotHasProperty('format', $name);
		$this->assertStringContainsString('send time', (string)$name->description);

		$stored = ['conversationId' => self::UUID, 'role' => 'user', 'authorId' => 'alice', 'authorDisplayName' => 'Alice Jansen'];
		$this->assertTrue($this->valid(schema: 'Message', payload: $stored));

	}//end testADisplayNameSurvivesARename()


	/**
	 * Without the code change the shape is inert: no added property is required, bound by a
	 * conditional, or given a default that would write a value on its own (an unset roster
	 * stays owner-only, so participants is the one property allowed to carry one).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/talk-chat-bridge-schema/spec.md#scenario-the-shape-is-inert-without-the-code-change
	 */
	public function testTheShapeIsInertWithoutTheCodeChange(): void {
		$schemas = $this->register->components->schemas;
		$added   = [
			'Conversation' => ['talkRoomToken', 'participants'],
			'Message'      => ['authorId', 'authorDisplayName'],
		];
		foreach ($added as $schema => $names) {
			foreach ($names as $name) {
				$this->assertNotContains($name, $schemas->$schema->required, "$schema.$name");
				if ($name !== 'participants') {
					$this->assertObjectNotHasProperty('default', $this->properties(schema: $schema)->$name, "$schema.$name");
				}
			}

			$this->assertObjectNotHasProperty('allOf', $schemas->$schema, $schema);
			$this->assertObjectNotHasProperty('if', $schemas->$schema, $schema);
		}

	}//end testTheShapeIsInertWithoutTheCodeChange()
}//end class
