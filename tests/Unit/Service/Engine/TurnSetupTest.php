<?php

/**
 * Hermiq TurnSetup: the tools a turn loads and what it logs before the call.
 *
 * Drives the real step with a double for the tool loop and a recording logger.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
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

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Engine\ResponseTurnRun;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Engine\TurnSetup;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Tests for TurnSetup.
 */
class TurnSetupTest extends TestCase {

	/**
	 * The info messages the step logged, with their context.
	 *
	 * @var list<array{message: string, context: array<string, mixed>}>
	 */
	private array $logged = [];

	/**
	 * A logger that keeps every message.
	 *
	 * @return AbstractLogger The logger.
	 */
	private function logger(): AbstractLogger {
		$test = $this;
		return new class($test) extends AbstractLogger {
			/**
			 * Constructor.
			 *
			 * @param TurnSetupTest $test The test that keeps the messages.
			 */
			public function __construct(private readonly TurnSetupTest $test) {
			}//end __construct()

			/**
			 * Keeps one message.
			 *
			 * @param mixed                $level   The level.
			 * @param string|Stringable    $message The message.
			 * @param array<string, mixed> $context The context.
			 *
			 * @return void
			 */
			public function log($level, string|Stringable $message, array $context = []): void {
				$this->test->keep(message: (string)$message, context: $context);
			}//end log()
		};
	}//end logger()

	/**
	 * Keeps one logged message.
	 *
	 * @param string               $message The message.
	 * @param array<string, mixed> $context The context.
	 *
	 * @return void
	 */
	public function keep(string $message, array $context): void {
		$this->logged[] = ['message' => $message, 'context' => $context];
	}//end keep()

	/**
	 * A turn for an agent with the given data.
	 *
	 * @param array<string, mixed> $agentData The agent's object.
	 *
	 * @return ResponseTurnRun The turn.
	 */
	private static function turn(array $agentData): ResponseTurnRun {
		$agent = new ObjectEntity();
		$agent->setObject($agentData);
		$run = new ResponseTurnRun(userMessage: 'hello there', context: ['text' => 'abc', 'sources' => []]);
		$run->agent = $agent;
		$run->selectedTools = ['tool-a'];
		return $run;
	}//end turn()

	/**
	 * The agent's functions are loaded for the selected tools and their names logged.
	 *
	 * @return void
	 */
	public function testTheAgentsFunctionsAreLoadedAndNamed(): void {
		$run = self::turn(agentData: ['name' => 'Helper']);
		$loop = $this->createMock(type: ToolLoop::class);
		$loop->expects($this->once())->method('listAgentFunctions')
			->with($run->agent, ['tool-a'])
			->willReturn([['name' => 'search'], ['name' => 'mail']]);

		(new TurnSetup(toolLoop: $loop, logger: $this->logger()))->loadFunctions(run: $run);

		$this->assertSame(expected: [['name' => 'search'], ['name' => 'mail']], actual: $run->progress->functions);
		$this->assertGreaterThanOrEqual(minimum: 0.0, actual: $run->progress->toolsTime);
		$this->assertCount(expectedCount: 1, haystack: $this->logged);
		$this->assertSame(expected: 2, actual: $this->logged[0]['context']['toolCount']);
		$this->assertSame(expected: ['search', 'mail'], actual: $this->logged[0]['context']['tools']);
	}//end testTheAgentsFunctionsAreLoadedAndNamed()

	/**
	 * An agent that answers only from validated passages loads no tools at all.
	 *
	 * @return void
	 */
	public function testValidatedModeLoadsNoTools(): void {
		$run = self::turn(agentData: ['answerOnlyFromValidated' => true]);
		$run->progress->functions = [['name' => 'left-over']];
		$loop = $this->createMock(type: ToolLoop::class);
		$loop->expects($this->never())->method('listAgentFunctions');

		(new TurnSetup(toolLoop: $loop, logger: $this->logger()))->loadFunctions(run: $run);

		$this->assertSame(expected: [], actual: $run->progress->functions);
		$this->assertSame(expected: [], actual: $this->logged);
	}//end testValidatedModeLoadsNoTools()

	/**
	 * An agent without tools logs nothing about tools.
	 *
	 * @return void
	 */
	public function testAnAgentWithoutToolsLogsNoToolLine(): void {
		$run = self::turn(agentData: ['answerOnlyFromValidated' => 'yes']);
		$loop = $this->createStub(type: ToolLoop::class);
		$loop->method('listAgentFunctions')->willReturn([]);

		(new TurnSetup(toolLoop: $loop, logger: $this->logger()))->loadFunctions(run: $run);

		$this->assertSame(expected: [], actual: $run->progress->functions);
		$this->assertSame(expected: [], actual: $this->logged);
	}//end testAnAgentWithoutToolsLogsNoToolLine()

	/**
	 * The turn-start line counts the message, the context, the history and the selected tools.
	 *
	 * @return void
	 */
	public function testTheTurnStartLineCountsTheTurnsInputs(): void {
		$run = self::turn(agentData: []);
		$run->messageHistory = [['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b']];

		(new TurnSetup(toolLoop: $this->createStub(type: ToolLoop::class), logger: $this->logger()))->logTurnStart(run: $run);

		$context = $this->logged[0]['context'];
		$this->assertSame(expected: 11, actual: $context['messageLength']);
		$this->assertSame(expected: 3, actual: $context['contextLength']);
		$this->assertSame(expected: 2, actual: $context['historyCount']);
		$this->assertSame(expected: 1, actual: $context['selectedTools']);
	}//end testTheTurnStartLineCountsTheTurnsInputs()

	/**
	 * Without a trace or a feature resolver no disclosure is recorded and nothing fails.
	 *
	 * @return void
	 */
	public function testNoTraceRecordsNoDisclosure(): void {
		$run = self::turn(agentData: []);

		(new TurnSetup(toolLoop: $this->createStub(type: ToolLoop::class), logger: $this->logger()))->recordProviderDisclosure(run: $run);

		$this->assertNull(actual: $run->trace);
		$this->assertSame(expected: [], actual: $this->logged);
	}//end testNoTraceRecordsNoDisclosure()
}//end class
