<?php

/**
 * Unit tests for RunArgumentInjector.
 *
 * The run's own identity (agent, conversation, project, owner) is put on the
 * arguments of the tools that need it, and a model-supplied value never stands
 * in for it.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Engine
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-tool-governance/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Mcp\BrowserToolDescriptors;
use OCA\Hermiq\Service\Engine\RunArgumentInjector;
use OCA\Hermiq\Service\Engine\ToolCall;
use OCA\Hermiq\Service\Research\ResearchTool;
use PHPUnit\Framework\TestCase;

/**
 * Tests RunArgumentInjector::apply().
 */
class RunArgumentInjectorTest extends TestCase {

	/**
	 * A memory tool gets the agent and the run's project key, never the model's.
	 *
	 * @return void
	 */
	public function testMemoryToolGetsAgentAndRunProjectKey(): void {
		$injector = new RunArgumentInjector(agentId: 'agent-1', conversationId: 'c-1', projectKey: ' proj ');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.rememberMemory', arguments: ['text' => 'x', 'projectKey' => 'other']),
			queuesFlow: false
		);

		$this->assertEquals(['text' => 'x', 'projectKey' => 'proj', 'agentId' => 'agent-1'], $result);
	}//end testMemoryToolGetsAgentAndRunProjectKey()

	/**
	 * Without a project on the run, a model-supplied project key is dropped.
	 *
	 * @return void
	 */
	public function testMemoryToolDropsProjectKeyWhenRunHasNone(): void {
		$injector = new RunArgumentInjector(agentId: 'agent-1');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.recallMemory', arguments: ['projectKey' => 'sneaky']),
			queuesFlow: false
		);

		$this->assertArrayNotHasKey('projectKey', $result);
		$this->assertSame('agent-1', $result['agentId']);
	}//end testMemoryToolDropsProjectKeyWhenRunHasNone()

	/**
	 * A tool outside every list is passed on untouched.
	 *
	 * @return void
	 */
	public function testUnrelatedToolIsUntouched(): void {
		$injector = new RunArgumentInjector(agentId: 'agent-1', conversationId: 'c-1', projectKey: 'p', ownerUid: 'alice');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.webSearch', arguments: ['query' => 'q', 'agentId' => 'model']),
			queuesFlow: false
		);

		$this->assertSame(['query' => 'q', 'agentId' => 'model'], $result);
	}//end testUnrelatedToolIsUntouched()

	/**
	 * Without an agent on the run nothing is injected, whatever the tool.
	 *
	 * @return void
	 */
	public function testNoAgentOnRunInjectsNoAgentId(): void {
		$injector = new RunArgumentInjector(agentId: null);
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.createTask', arguments: ['title' => 't']),
			queuesFlow: false
		);

		$this->assertSame(['title' => 't'], $result);
	}//end testNoAgentOnRunInjectsNoAgentId()

	/**
	 * The agent of the run overwrites an agent id the model supplied.
	 *
	 * @return void
	 */
	public function testRunAgentOverwritesModelAgent(): void {
		$injector = new RunArgumentInjector(agentId: 'real');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.sendTalkMessage', arguments: ['agentId' => 'forged']),
			queuesFlow: false
		);

		$this->assertSame('real', $result['agentId']);
	}//end testRunAgentOverwritesModelAgent()

	/**
	 * Browser and research tools also get the conversation.
	 *
	 * @return void
	 */
	public function testBrowserAndResearchToolsGetConversation(): void {
		$injector = new RunArgumentInjector(agentId: 'a', conversationId: 'conv-9');

		foreach ([BrowserToolDescriptors::IDS[0], ResearchTool::ID] as $toolId) {
			$result = $injector->apply(call: new ToolCall(toolId: $toolId, arguments: []), queuesFlow: false);
			$this->assertSame(['agentId' => 'a', 'conversationId' => 'conv-9'], $result, $toolId);
		}

		$memory = $injector->apply(call: new ToolCall(toolId: 'hermiq.forgetMemory', arguments: []), queuesFlow: false);
		$this->assertArrayNotHasKey('conversationId', $memory);
	}//end testBrowserAndResearchToolsGetConversation()

	/**
	 * A flow-queuing call carries the run's owner, replacing a model-supplied one.
	 *
	 * @return void
	 */
	public function testFlowQueuingCallCarriesRunOwner(): void {
		$injector = new RunArgumentInjector(agentId: 'a', ownerUid: ' alice ');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.runFlow', arguments: ['triggeredBy' => 'mallory', 'hermiqTurn' => 'x']),
			queuesFlow: true
		);

		$this->assertSame(['triggeredBy' => 'alice'], $result);
	}//end testFlowQueuingCallCarriesRunOwner()

	/**
	 * A flow-queuing call on a run with no owner loses any owner the model supplied.
	 *
	 * @return void
	 */
	public function testFlowQueuingCallWithoutOwnerDropsModelOwner(): void {
		$injector = new RunArgumentInjector(agentId: 'a');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.runFlow', arguments: ['triggeredBy' => 'mallory', 'k' => 1]),
			queuesFlow: true
		);

		$this->assertSame(['k' => 1], $result);
	}//end testFlowQueuingCallWithoutOwnerDropsModelOwner()

	/**
	 * A call that does not queue a flow keeps the arguments the model gave, owner included.
	 *
	 * @return void
	 */
	public function testNonFlowCallKeepsOwnerArgumentAsGiven(): void {
		$injector = new RunArgumentInjector(agentId: 'a', ownerUid: 'alice');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.webFetch', arguments: ['triggeredBy' => 'x']),
			queuesFlow: false
		);

		$this->assertSame(['triggeredBy' => 'x'], $result);
	}//end testNonFlowCallKeepsOwnerArgumentAsGiven()

	/**
	 * A custom tool carries the owner and the turn (agent and conversation) even when it queues no flow.
	 *
	 * @return void
	 */
	public function testCustomToolCarriesOwnerAndTurn(): void {
		$injector = new RunArgumentInjector(agentId: 'a', conversationId: 'conv-1', ownerUid: 'alice');
		$result   = $injector->apply(
			call: new ToolCall(toolId: 'hermiq.custom_weather', arguments: ['city' => 'Utrecht']),
			queuesFlow: false
		);

		$this->assertSame('Utrecht', $result['city']);
		$this->assertSame('alice', $result['triggeredBy']);
		$this->assertSame(['agentId' => 'a', 'conversationId' => 'conv-1'], $result['hermiqTurn']);
	}//end testCustomToolCarriesOwnerAndTurn()
}//end class
