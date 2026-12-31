<?php

/**
 * Unit tests for NextcloudChatMapper's defensive paths: malformed tool definitions,
 * malformed tool calls, tool results sent back in a round, and a task without an error.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Llm
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Llm;

use LLPhant\Chat\Message as LLPhantMessage;
use OCA\Hermiq\Service\Llm\NextcloudChatMapper;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for NextcloudChatMapper.
 */
#[CoversClass(\OCA\Hermiq\Service\Llm\NextcloudChatMapper::class)]
class NextcloudChatMapperTest extends TestCase {

	/**
	 * Entries without a name are dropped; a missing or typeless schema becomes an object schema.
	 *
	 * @return void
	 */
	public function testBuildToolsSkipsNamelessEntriesAndCompletesSchemas(): void {
		$json = (new NextcloudChatMapper())->buildTools(
			[
				'not-an-array',
				['description' => 'no name'],
				['name' => 'a', 'parameters' => 'junk'],
				['name' => 'b', 'parameters' => ['properties' => ['q' => ['type' => 'string']]]],
			]
		);

		$this->assertSame(
			'[{"type":"function","function":{"name":"a","description":"","parameters":{"type":"object","properties":{}}}},'
			. '{"type":"function","function":{"name":"b","description":"","parameters":{"properties":{"q":{"type":"string"}},"type":"object"}}}]',
			$json
		);
	}//end testBuildToolsSkipsNamelessEntriesAndCompletesSchemas()

	/**
	 * System texts join, the closing user turn becomes the input, and an echoed copy of it is sent once.
	 *
	 * @return void
	 */
	public function testSplitHistorySeparatesSystemInputAndEchoedTurn(): void {
		$split = (new NextcloudChatMapper())->splitHistory(
			[
				LLPhantMessage::system('Eerste.'),
				LLPhantMessage::system('Tweede.'),
				LLPhantMessage::user('Hallo'),
				LLPhantMessage::assistant('Dag'),
				LLPhantMessage::user('Vraag'),
				LLPhantMessage::user('Vraag'),
			]
		);

		$this->assertSame("Eerste.\n\nTweede.", $split['system']);
		$this->assertSame('Vraag', $split['input']);
		$this->assertSame(
			['{"role":"user","content":"Hallo"}', '{"role":"assistant","content":"Dag"}'],
			$split['history']
		);
	}//end testSplitHistorySeparatesSystemInputAndEchoedTurn()

	/**
	 * A history that does not end on a user turn has no input, and an empty history has no turns.
	 *
	 * @return void
	 */
	public function testSplitHistoryWithoutClosingUserTurnHasNoInput(): void {
		$mapper = new NextcloudChatMapper();

		$split = $mapper->splitHistory([LLPhantMessage::user('Hallo'), LLPhantMessage::assistant('Dag')]);
		$this->assertSame('', $split['input']);
		$this->assertCount(2, $split['history']);

		$this->assertSame(['system' => '', 'input' => '', 'history' => []], $mapper->splitHistory([]));
	}//end testSplitHistoryWithoutClosingUserTurnHasNoInput()

	/**
	 * Non-JSON is no calls; nameless entries are dropped; string args are decoded and bad args become empty.
	 *
	 * @return void
	 */
	public function testParseToolCallsToleratesMalformedInput(): void {
		$mapper = new NextcloudChatMapper();

		$this->assertSame([], $mapper->parseToolCalls('not json'));
		$this->assertSame(
			[
				['id' => 'x', 'name' => 'a', 'args' => ['q' => 1]],
				['id' => '', 'name' => 'b', 'args' => []],
			],
			$mapper->parseToolCalls('[5, {"id":"nameless"}, {"id":"x","name":"a","arguments":"{\"q\":1}"}, {"name":"b","args":"broken"}]')
		);
	}//end testParseToolCallsToleratesMalformedInput()

	/**
	 * Tool results of the previous round are appended as tool messages before the assistant turn.
	 *
	 * @return void
	 */
	public function testAppendRoundAddsToolMessages(): void {
		$history = (new NextcloudChatMapper())->appendRound(
			history: [],
			input: '',
			toolMessages: [['tool_call_id' => 'c1', 'name' => 'search', 'content' => 'ok']],
			text: 't',
			toolCalls: []
		);

		$this->assertSame(
			[
				'{"role":"tool","tool_call_id":"c1","name":"search","content":"ok"}',
				'{"role":"assistant","content":"t","tool_calls":[]}',
			],
			$history
		);
	}//end testAppendRoundAddsToolMessages()

	/**
	 * A task without an error message is described by its status.
	 *
	 * @return void
	 */
	public function testErrorOfTaskWithoutMessageNamesTheStatus(): void {
		$task = new Task('core:text2text', [], 'hermiq', 'alice');
		$task->setStatus(Task::STATUS_FAILED);

		$this->assertSame('status ' . Task::STATUS_FAILED, (new NextcloudChatMapper())->errorOf($task));
	}//end testErrorOfTaskWithoutMessageNamesTheStatus()
}//end class
