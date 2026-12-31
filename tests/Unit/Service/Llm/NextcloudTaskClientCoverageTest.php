<?php

/**
 * Coverage tests for NextcloudTaskClient: the translated admin message, a task manager
 * that cannot list types or name a provider, the tool-call cap, a dispatch that throws,
 * and the asynchronous wait that finishes or cannot cancel.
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

use LLPhant\Chat\Message;
use OCA\Hermiq\Service\Llm\NextcloudTaskClient;
use OCA\Hermiq\Service\Llm\ProviderUnavailableException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Coverage tests for NextcloudTaskClient.
 */
#[CoversClass(\OCA\Hermiq\Service\Llm\NextcloudTaskClient::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\NextcloudChatMapper::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ProviderUnavailableException::class)]
#[UsesClass(\OCA\Hermiq\Service\Llm\ToolCallRunner::class)]
class NextcloudTaskClientCoverageTest extends TestCase {

	/**
	 * The admin message goes through the translator when one is given.
	 *
	 * @return void
	 */
	public function testAdminMessageIsTranslatedWhenATranslatorIsGiven(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects($this->once())->method('t')
			->with('Configure an AI provider under Administration settings > Artificial intelligence.')
			->willReturn('Stel een AI-provider in.');

		$client = new NextcloudTaskClient($this->createMock(IManager::class), new NullLogger(), null, $l10n);

		$this->assertSame('Stel een AI-provider in.', $client->adminMessage());
	}//end testAdminMessageIsTranslatedWhenATranslatorIsGiven()

	/**
	 * A task manager that cannot list its types makes every type unavailable and logs it.
	 *
	 * @return void
	 */
	public function testUnlistableTaskTypesAreUnavailable(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypeIds')->willThrowException(new RuntimeException('boom'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'[NextcloudTaskClient] Could not list the available task types',
			$this->callback(static fn (array $context): bool => $context['error'] === 'boom')
		);

		$client = new NextcloudTaskClient($manager, $logger);

		$this->assertFalse($client->isAvailable('core:text2text'));
	}//end testUnlistableTaskTypesAreUnavailable()

	/**
	 * An available type whose provider cannot be named reports an empty provider name.
	 *
	 * @return void
	 */
	public function testAvailabilityWithUnnamedProvider(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypeIds')->willReturn(['core:text2text', 'core:text2text:chat', 'core:text2text:chatwithtools']);
		$manager->method('getPreferredProvider')->willThrowException(new RuntimeException('no provider'));

		$availability = (new NextcloudTaskClient($manager, new NullLogger()))->availability();

		$this->assertNotSame([], $availability);
		foreach ($availability as $entry) {
			$this->assertTrue($entry['available']);
			$this->assertSame('', $entry['provider']);
		}
	}//end testAvailabilityWithUnnamedProvider()

	/**
	 * A preferred provider that cannot be resolved while running gives the admin message.
	 *
	 * @return void
	 */
	public function testRunWithUnresolvableProviderGivesTheAdminMessage(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypeIds')->willReturn(['core:text2text']);
		$manager->method('getPreferredProvider')->willThrowException(new RuntimeException('gone'));
		$manager->expects($this->never())->method('runTask');

		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionCode(503);
		$this->expectExceptionMessage(NextcloudTaskClient::ADMIN_MESSAGE);
		(new NextcloudTaskClient($manager, new NullLogger()))->generate(prompt: 'x', userId: 'alice');
	}//end testRunWithUnresolvableProviderGivesTheAdminMessage()

	/**
	 * A task that throws while running is logged and becomes a 503 with its message.
	 *
	 * @return void
	 */
	public function testThrowingTaskBecomesProviderUnavailable(): void {
		$manager = $this->syncManager(['core:text2text']);
		$manager->method('runTask')->willThrowException(new RuntimeException('provider crashed'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[NextcloudTaskClient] Nextcloud AI task could not run', $this->anything());

		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionCode(503);
		$this->expectExceptionMessage('Nextcloud AI task could not run: provider crashed');
		(new NextcloudTaskClient($manager, $logger))->generate(prompt: 'x', userId: 'alice');
	}//end testThrowingTaskBecomesProviderUnavailable()

	/**
	 * A model that keeps calling tools stops at the cap, sends earlier tool results back
	 * in the history, and replies with the cap message when it gave no text.
	 *
	 * @return void
	 */
	public function testToolCallCapStopsTheLoop(): void {
		$manager = $this->syncManager(['core:text2text:chatwithtools']);
		$tasks = [];
		$manager->expects($this->exactly(3))->method('runTask')->willReturnCallback(
			static function (Task $task) use (&$tasks): Task {
				$tasks[] = $task;
				$task->setStatus(Task::STATUS_SUCCESSFUL);
				$task->setOutput(['output' => '', 'tool_calls' => '[{"name":"search","id":"c' . count($tasks) . '","args":{}}]']);
				return $task;
			}
		);
		$executed = 0;
		$client = new NextcloudTaskClient($manager, new NullLogger());

		$reply = $client->chat(
			messageHistory: [Message::user('Find')],
			userId: 'bob',
			functions: [['name' => 'search']],
			toolExecutor: static function () use (&$executed): string {
				$executed++;
				return 'ok';
			},
			maxToolCalls: 2
		);

		$this->assertSame('Tool call limit reached for this turn.', $reply);
		$this->assertTrue($client->lastCallHitToolCap());
		$this->assertSame(2, $executed);
		$this->assertContains('{"role":"tool","tool_call_id":"c1","name":"search","content":"ok"}', $tasks[2]->getInput()['history']);
	}//end testToolCallCapStopsTheLoop()

	/**
	 * An asynchronous provider that finishes after one poll returns its output, using the
	 * wall clock when no time factory is given.
	 *
	 * @return void
	 */
	public function testAsyncProviderFinishingAfterAPollReturnsItsOutput(): void {
		$manager = $this->asyncManager();
		$polls = 0;
		$manager->method('getTask')->willReturnCallback(
			static function (int $id) use (&$polls): Task {
				$polls++;
				$task = new Task('core:text2text', [], 'hermiq', 'alice');
				$task->setId($id);
				$task->setStatus(Task::STATUS_RUNNING);
				if ($polls > 1) {
					$task->setStatus(Task::STATUS_SUCCESSFUL);
					$task->setOutput(['output' => 'done']);
				}

				return $task;
			}
		);

		$this->assertSame('done', (new NextcloudTaskClient($manager, new NullLogger()))->generate(prompt: 'x', userId: 'alice'));
		$this->assertSame(2, $polls);
	}//end testAsyncProviderFinishingAfterAPollReturnsItsOutput()

	/**
	 * A timed-out task that cannot be cancelled is logged and still times out.
	 *
	 * @return void
	 */
	public function testUncancellableTimedOutTaskStillTimesOut(): void {
		$manager = $this->asyncManager();
		$manager->method('getTask')->willReturnCallback(
			static function (int $id): Task {
				$task = new Task('core:text2text', [], 'hermiq', 'alice');
				$task->setStatus(Task::STATUS_SCHEDULED);
				return $task;
			}
		);
		$manager->expects($this->once())->method('cancelTask')->with(7)->willThrowException(new RuntimeException('locked'));
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnOnConsecutiveCalls(1000, 5000);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with('[NextcloudTaskClient] Could not cancel a timed-out task', $this->anything());

		$this->expectException(ProviderUnavailableException::class);
		$this->expectExceptionCode(504);
		(new NextcloudTaskClient($manager, $logger, $clock))->generate(prompt: 'x', userId: 'alice', timeoutSeconds: 10);
	}//end testUncancellableTimedOutTaskStillTimesOut()

	/**
	 * A task manager whose types are served by one synchronous provider.
	 *
	 * @param list<string> $types The available task type ids.
	 *
	 * @return IManager&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function syncManager(array $types): IManager {
		$provider = $this->createMock(ISynchronousProvider::class);
		$provider->method('getId')->willReturn('integration_openai:chat');
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypeIds')->willReturn($types);
		$manager->method('getPreferredProvider')->willReturn($provider);
		return $manager;
	}//end syncManager()

	/**
	 * A task manager whose text2text type is served by an asynchronous provider; scheduled tasks get id 7.
	 *
	 * @return IManager&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function asyncManager(): IManager {
		$provider = $this->createMock(IProvider::class);
		$provider->method('getId')->willReturn('some_exapp:text');
		$manager = $this->createMock(IManager::class);
		$manager->method('getAvailableTaskTypeIds')->willReturn(['core:text2text']);
		$manager->method('getPreferredProvider')->willReturn($provider);
		$manager->expects($this->never())->method('runTask');
		$manager->method('scheduleTask')->willReturnCallback(
			static function (Task $task): void {
				$task->setId(7);
			}
		);
		return $manager;
	}//end asyncManager()
}//end class
