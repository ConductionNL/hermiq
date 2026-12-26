<?php

/**
 * Who may create, update and delete hermiq's objects through OpenRegister's object API (hermiq#2660).
 *
 * OpenRegister refuses an action that a non-empty `authorization` block does not
 * list, and admits owners and admins before it checks the block. So a schema that
 * lists `read` and no write action is writable by its owner and by admins only:
 * the missing actions are the guard, not an unfinished edit. Granting
 * `create`, `update` or `delete` to `authenticated` would let every signed-in
 * user rewrite other people's agents, which is why a fleet-wide change of that
 * kind was withdrawn in August 2026 (hermiq#319).
 *
 * This test pins the write rules of every schema in `lib/Settings/hermiq_register.json`
 * to the decision recorded below. Widening a schema, or adding one, fails the test
 * until the new rule is recorded here with a reason in a reviewed change.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Settings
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

namespace OCA\Hermiq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Pins every schema's write rules in the register.
 *
 * @coversNothing Guards a declarative register file, not a PHP class.
 */
class RegisterWriteRulesTest extends TestCase {

	/**
	 * The write actions an `authorization` block can list.
	 *
	 * @var array<int, string>
	 */
	private const WRITE_ACTIONS = ['create', 'update', 'delete'];

	/**
	 * Schemas that list write rules, with the rules as recorded and why.
	 *
	 * @var array<string, array{rules: array<string, array<int, mixed>>, reason: string}>
	 */
	private const RECORDED_WRITE_RULES = [
		'RemoteAgent' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Connecting a remote agent is an administrator decision.',
		],
		'Session' => [
			'rules' => ['create' => [['group' => 'authenticated', 'match' => ['userId' => '$userId']]]],
			'reason' => 'A user opens sessions in their own name only; the match ties the object to the caller.',
		],
		'Agent' => [
			'rules' => ['create' => ['authenticated']],
			'reason' => 'Every signed-in user may create their own agent; the creator becomes its owner. Update and delete stay with the owner and admins.',
		],
		'DelegatedRun' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Delegated runs are set up by administrators.',
		],
		'ToolAccessRequest' => [
			'rules' => ['create' => ['authenticated'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Any signed-in user may ask for tool access; only an administrator decides on it.',
		],
		'ComputerTarget' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Targets a computer-using agent may reach are an administrator decision.',
		],
		'RecordSummary' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Summaries are written by the app on behalf of administrators, not by users.',
		],
		'ReportSubscription' => [
			'rules' => [
				'create' => ['authenticated'],
				'update' => [['group' => 'authenticated', 'match' => ['person' => '$userId']]],
				'delete' => [['group' => 'authenticated', 'match' => ['person' => '$userId']]],
			],
			'reason' => 'A user subscribes themselves; changing or removing a subscription is limited to the person it names.',
		],
		'DepartmentControl' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Department controls are an administrator decision.',
		],
		'PublicChannel' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Opening a public channel is an administrator decision.',
		],
		'PublicConversation' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Public conversations are written by the app on behalf of administrators.',
		],
		'AgentBuild' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'Agent builds are started and changed by administrators.',
		],
		'AnswerCacheEntry' => [
			'rules' => ['create' => ['admin'], 'update' => ['admin'], 'delete' => ['admin']],
			'reason' => 'The answer cache is written by the app on behalf of administrators.',
		],
	];

	/**
	 * Schemas that list `read` and no write action: owner and admin only.
	 *
	 * @var array<int, string>
	 */
	private const READ_ONLY_SCHEMAS = [
		'AgentTemplate',
		'AgentWebhook',
		'AiFeature',
		'Approval',
		'AssistantPrompt',
		'Budget',
		'Context',
		'Control',
		'ControlFramework',
		'Conversation',
		'CourseRecommendation',
		'CustomTool',
		'EvalDataset',
		'EvalRun',
		'EvalSchedule',
		'Feedback',
		'Goal',
		'GraphEntity',
		'GraphRelation',
		'GuardrailPolicy',
		'Handoff',
		'Incident',
		'IntakeConversation',
		'KnowledgeBase',
		'LiteracyCompletion',
		'LiteracyLesson',
		'Memory',
		'Message',
		'ModelPolicy',
		'OutsideAgentRegistration',
		'ReportGroup',
		'Schedule',
		'SessionTurn',
		'Skill',
		'SkillDraft',
		'SkillSource',
		'TenantControl',
		'UserProfile',
	];

	/**
	 * The register's schemas, by component key.
	 *
	 * @return array<string, array<string, mixed>> The schemas.
	 */
	private function schemas(): array {
		$register = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'),
			true
		);
		$this->assertIsArray($register, 'The register must be valid JSON.');

		$schemas = ($register['components']['schemas'] ?? null);
		$this->assertIsArray($schemas, 'The register must declare its schemas.');

		return $schemas;
	}//end schemas()

	/**
	 * One schema's write rules as declared, with the actions it does not list left out.
	 *
	 * @param array<string, mixed> $schema The schema.
	 *
	 * @return array<string, array<int, mixed>> The write rules by action.
	 */
	private function writeRules(array $schema): array {
		$block = ($schema['authorization'] ?? []);
		$rules = [];
		foreach (self::WRITE_ACTIONS as $action) {
			if (array_key_exists($action, $block) === true) {
				$rules[$action] = $block[$action];
			}
		}

		return $rules;
	}//end writeRules()

	/**
	 * Every schema is either recorded with its write rules or recorded as read-only.
	 *
	 * @return void
	 */
	public function testEverySchemaHasARecordedDecision(): void {
		$recorded = array_merge(array_keys(self::RECORDED_WRITE_RULES), self::READ_ONLY_SCHEMAS);
		foreach (array_keys($this->schemas()) as $name) {
			$this->assertContains(
				$name,
				$recorded,
				$name . ' has no recorded write-rule decision: add it to RECORDED_WRITE_RULES or READ_ONLY_SCHEMAS with a reason.'
			);
		}

		foreach ($recorded as $name) {
			$this->assertArrayHasKey($name, $this->schemas(), $name . ' is recorded but no longer in the register.');
		}
	}//end testEverySchemaHasARecordedDecision()

	/**
	 * Each schema's create, update and delete entries equal the recorded ones.
	 *
	 * @return void
	 */
	public function testWriteRulesMatchTheRecordedDecision(): void {
		foreach ($this->schemas() as $name => $schema) {
			$expected = (self::RECORDED_WRITE_RULES[$name]['rules'] ?? []);
			$this->assertSame(
				$expected,
				$this->writeRules(schema: $schema),
				$name . ' write rules differ from the recorded decision.'
			);
		}
	}//end testWriteRulesMatchTheRecordedDecision()

	/**
	 * A grant to every signed-in user without a match is refused unless it is a reasoned exception.
	 *
	 * @return void
	 */
	public function testNoUnreasonedWriteGrantToEverySignedInUser(): void {
		$allowed = ['Agent' => ['create'], 'ToolAccessRequest' => ['create'], 'ReportSubscription' => ['create']];
		foreach ($this->schemas() as $name => $schema) {
			foreach ($this->writeRules(schema: $schema) as $action => $entries) {
				if (in_array('authenticated', $entries, true) === true) {
					$this->assertContains(
						$action,
						($allowed[$name] ?? []),
						$name . ' grants ' . $action . ' to every signed-in user without a reasoned exception.'
					);
				}
			}
		}
	}//end testNoUnreasonedWriteGrantToEverySignedInUser()

	/**
	 * A schema that lists `read` and no write action passes: omission is the guard.
	 *
	 * @return void
	 */
	public function testReadOnlySchemasListNoWriteAction(): void {
		$schemas = $this->schemas();
		foreach (self::READ_ONLY_SCHEMAS as $name) {
			$block = ($schemas[$name]['authorization'] ?? []);
			$this->assertNotEmpty($block, $name . ' must keep a non-empty block: an empty one is evaluated as open.');
			$this->assertArrayHasKey('read', $block, $name . ' must list read.');
			$this->assertSame([], $this->writeRules(schema: $schemas[$name]), $name . ' must list no write action.');
		}
	}//end testReadOnlySchemasListNoWriteAction()

	/**
	 * Every recorded decision carries a reason.
	 *
	 * @return void
	 */
	public function testEveryRecordedRuleHasAReason(): void {
		foreach (self::RECORDED_WRITE_RULES as $name => $record) {
			$this->assertNotSame('', trim($record['reason']), $name . ' needs a reason.');
		}
	}//end testEveryRecordedRuleHasAReason()
}//end class
