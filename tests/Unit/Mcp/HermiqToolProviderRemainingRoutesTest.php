<?php

/**
 * HermiqToolProvider: file write routes, askPerson, askRemoteAgent and custom tools.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Mcp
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

namespace OCA\Hermiq\Tests\Unit\Mcp;

use OCA\Hermiq\Mcp\HandoffTools;
use OCA\Hermiq\Mcp\HermiqToolProvider;
use OCA\Hermiq\Mcp\NextcloudDeckTool;
use OCA\Hermiq\Mcp\NextcloudFileTools;
use OCA\Hermiq\Mcp\NextcloudMailTool;
use OCA\Hermiq\Service\CourseRecommendationEngine;
use OCA\Hermiq\Service\CustomTool\CustomToolService;
use OCA\Hermiq\Service\DelegationService;
use OCA\Hermiq\Service\MemoryService;
use OCA\Hermiq\Service\NcNative\MailReadService;
use OCA\Hermiq\Service\NcNative\NcNativeWriteService;
use OCA\Hermiq\Service\RemoteAgent\RemoteTasks;
use OCA\Hermiq\Service\ToolAccessRequestService;
use OCA\Hermiq\Service\WebResearch\WebFetchService;
use OCA\Hermiq\Service\WebResearch\WebSearchClient;
use OCP\App\IAppManager;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * @covers \OCA\Hermiq\Mcp\HermiqToolProvider
 * @covers \OCA\Hermiq\Mcp\HandoffTools
 * @uses   \OCA\Hermiq\Mcp\CodeSandboxToolDescriptors
 * @uses   \OCA\Hermiq\Mcp\NativeToolCall
 * @uses   \OCA\Hermiq\Mcp\ToolErrorEnvelope
 * @uses   \OCA\Hermiq\Mcp\CustomToolDescriptors
 * @uses   \OCA\Hermiq\Mcp\AgentMemoryTools
 * @uses   \OCA\Hermiq\Service\Research\ResearchTool
 * @uses   \OCA\Hermiq\Mcp\NextcloudDeckTool
 * @uses   \OCA\Hermiq\Mcp\NextcloudFileTools
 * @uses   \OCA\Hermiq\Mcp\NextcloudMailTool
 */
final class HermiqToolProviderRemainingRoutesTest extends TestCase {

	/**
	 * Mock container.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface $container;

	/**
	 * Mock write service.
	 *
	 * @var NcNativeWriteService&MockObject
	 */
	private NcNativeWriteService $writes;

	/**
	 * Fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->container = $this->createMock(ContainerInterface::class);
		$this->writes = $this->createMock(NcNativeWriteService::class);
	}//end setUp()

	/**
	 * The provider.
	 *
	 * @param HandoffTools|null $handoff The handoff tools.
	 *
	 * @return HermiqToolProvider
	 */
	private function provider(?HandoffTools $handoff = null): HermiqToolProvider {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new HermiqToolProvider(
			$session,
			new NextcloudFileTools($this->createMock(IRootFolder::class), $this->createMock(IContactsManager::class), $this->createMock(ICalendarManager::class)),
			new NextcloudMailTool(mailer: $this->createMock(IMailer::class)),
			new NextcloudDeckTool(appManager: $this->createMock(IAppManager::class), container: $this->container, logger: $this->createMock(LoggerInterface::class)),
			$this->container,
			$this->createMock(CourseRecommendationEngine::class),
			$this->createMock(MemoryService::class),
			$this->createMock(WebSearchClient::class),
			$this->createMock(WebFetchService::class),
			$this->createMock(DelegationService::class),
			$this->writes,
			$this->createMock(MailReadService::class),
			$this->createMock(ToolAccessRequestService::class),
			$this->createMock(LoggerInterface::class),
			$handoff
		);
	}//end provider()

	/**
	 * createFile and moveFile act as the signed-in user.
	 *
	 * @return void
	 */
	public function testCreateAndMoveFileActAsTheUser(): void {
		$this->writes->expects($this->once())->method('createFile')->with('alice', ['path' => 'a.txt'])->willReturn(['created' => 'a.txt']);
		$this->writes->expects($this->once())->method('moveFile')->with('alice', ['from' => 'a', 'to' => 'b'])->willReturn(['moved' => true]);

		$this->assertSame(['created' => 'a.txt'], $this->provider()->invokeTool('hermiq.createFile', ['path' => 'a.txt']));
		$this->assertSame(['moved' => true], $this->provider()->invokeTool('hermiq.moveFile', ['from' => 'a', 'to' => 'b']));
	}//end testCreateAndMoveFileActAsTheUser()

	/**
	 * askPerson is engine-only.
	 *
	 * @return void
	 */
	public function testAskPersonIsNotInvocableThroughTheFacade(): void {
		$this->assertSame(
			['error' => ['code' => 'internal_only', 'message' => 'hermiq.askPerson is handled internally by the Hermiq engine and is not invocable via the facade.']],
			$this->provider()->invokeTool('hermiq.askPerson', ['question' => 'x'])
		);
	}//end testAskPersonIsNotInvocableThroughTheFacade()

	/**
	 * Without remote tasks wired, askRemoteAgent says remote agents are unavailable.
	 *
	 * @return void
	 */
	public function testAskRemoteAgentWithoutRemoteTasksIsUnavailable(): void {
		$expected = ['error' => 'remote_agent_unavailable', 'message' => 'Remote agents are not available on this instance.'];

		$this->assertSame($expected, $this->provider()->invokeTool('hermiq.askRemoteAgent', ['remoteAgent' => 'x', 'task' => 'y']));
		$this->assertSame($expected, $this->provider(new HandoffTools())->invokeTool('hermiq.askRemoteAgent', ['remoteAgent' => 'x', 'task' => 'y']));
	}//end testAskRemoteAgentWithoutRemoteTasksIsUnavailable()

	/**
	 * askRemoteAgent forwards the agent handle and task to the remote tasks.
	 *
	 * @return void
	 */
	public function testAskRemoteAgentForwardsToTheRemoteTasks(): void {
		$remote = $this->createMock(RemoteTasks::class);
		$remote->expects($this->once())->method('ask')->with('kvk', 'Look up 123')->willReturn(['status' => 'completed', 'answer' => 'ok']);

		$this->assertSame(
			['status' => 'completed', 'answer' => 'ok'],
			$this->provider(new HandoffTools(remoteTasks: $remote))->invokeTool('hermiq.askRemoteAgent', ['remoteAgent' => 'kvk', 'task' => 'Look up 123'])
		);
	}//end testAskRemoteAgentForwardsToTheRemoteTasks()

	/**
	 * The organisation's custom tools join the catalogue.
	 *
	 * @return void
	 */
	public function testCustomToolsJoinTheCatalogue(): void {
		$customTools = $this->createMock(CustomToolService::class);
		$customTools->method('descriptors')->willReturn([['id' => 'hermiq.custom_check', 'name' => 'Check']]);
		$this->container->method('get')->willReturnCallback(
			static function (string $id) use ($customTools): mixed {
				if ($id === CustomToolService::class) {
					return $customTools;
				}

				throw new \RuntimeException('not here');
			}
		);

		$ids = array_column($this->provider()->getTools(), 'id');

		$this->assertContains('hermiq.custom_check', $ids);
	}//end testCustomToolsJoinTheCatalogue()

	/**
	 * A container that answers something else than the invoker fails the custom tool call.
	 *
	 * @return void
	 */
	public function testACustomToolWithoutAnInvokerFails(): void {
		$this->container->method('get')->willReturn(new stdClass());

		$this->assertSame(
			['error' => ['code' => 'tool_failed', 'message' => 'The tool call failed.']],
			$this->provider()->invokeTool('hermiq.custom_check', [])
		);
	}//end testACustomToolWithoutAnInvokerFails()
}//end class
