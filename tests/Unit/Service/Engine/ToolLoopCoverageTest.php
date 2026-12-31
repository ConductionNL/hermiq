<?php

/**
 * ToolLoop edge paths: the catalog filter, disclosure without the search tool,
 * the flow owner, the agent switch and the guardrail tool policy.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/hydra-console-agent-leaves/specs/agent-tool-governance/spec.md#requirement-a-flow-invoked-as-an-agent-tool-is-attributed-to-an-owning-uid
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Service\Agent\AgentAvailabilityService;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\GuardrailPolicyService;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\Hermiq\Tests\Support\ToolSurfaceArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Hermiq\Service\Engine\ToolLoop::class)]
#[UsesClass(\OCA\Hermiq\Mcp\CustomToolDescriptors::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentAvailability::class)]
#[UsesClass(\OCA\Hermiq\Service\ComputerUse\ComputerActionRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FacadeToolInvoker::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\FunctionInfoBuilder::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCall::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolCallReporter::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolDispatch::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusal::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolRefusals::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\TurnGuard::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolSearchService::class)]
#[UsesClass(\OCA\Hermiq\Service\Workspace\RepoEffectingGrants::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\GrantArgumentConstraints::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\RunArgumentInjector::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolTraceExtra::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\ToolStepRecord::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\DryRunPreview::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\HeldMessageDraft::class)]
final class ToolLoopCoverageTest extends TestCase {

	/**
	 * The flow tool, read-only and reaching only its user so no approval gate applies.
	 */
	private const RUN_FLOW = ['name' => 'openregister_runFlow', 'mcpId' => 'openregister.runFlow', 'description' => 'Run', 'parameters' => [], 'readOnlyHint' => true, 'reach' => 'self'];

	/**
	 * The arguments each facade call received.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $invoked = [];

	/**
	 * A facade that answers listTools from the callback and records invokeTool.
	 *
	 * @param callable|null $listTools Answers listTools.
	 *
	 * @return ToolRegistryFacade
	 */
	private function facade(?callable $listTools=null): ToolRegistryFacade {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback($listTools ?? static fn (): array => []);
		$facade->method('invokeTool')->willReturnCallback(
			function (string $toolId, array $arguments): array {
				$this->invoked[] = $arguments;
				return ['result' => ['ok' => true], 'isError' => false];
			}
		);
		return $facade;
	}//end facade()

	/**
	 * The loop under test.
	 *
	 * @param ToolRegistryFacade          $facade       The facade.
	 * @param ToolGrantResolver|null      $resolver     The grant resolver.
	 * @param int                         $threshold    The disclosure threshold.
	 * @param IUserSession|null           $session      The session.
	 * @param AgentAvailabilityService|null $availability The agent switch.
	 * @param GuardrailPolicyService|null $guardrails   The guardrail policy.
	 *
	 * @return ToolLoop
	 */
	private function loop(
		ToolRegistryFacade $facade,
		?ToolGrantResolver $resolver=null,
		int $threshold=30,
		?IUserSession $session=null,
		?AgentAvailabilityService $availability=null,
		?GuardrailPolicyService $guardrails=null,
	): ToolLoop {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn($threshold);

		return new ToolLoop(
			toolRegistryFacade: $facade,
			logger: new NullLogger(),
			grantResolver: $resolver ?? new ToolGrantResolver(),
			toolSearchService: new ToolSearchService(),
			approvalService: $this->createMock(ApprovalService::class),
			appConfig: $appConfig,
			guardrailPolicyService: $guardrails,
			userSession: $session,
			availabilityService: $availability
		);
	}//end loop()

	/**
	 * An agent fixture.
	 *
	 * @param array<string, mixed> $payload The agent object.
	 * @param string|null          $owner   The object owner.
	 *
	 * @return ObjectEntity
	 */
	private static function agent(array $payload=[], ?string $owner=null): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setOwner($owner);
		$agent->setObject($payload);
		return $agent;
	}//end agent()

	/**
	 * A session whose user has the given uid, or no user.
	 *
	 * @param string|null $uid The uid.
	 *
	 * @return IUserSession
	 */
	private function session(?string $uid): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}

		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * Run the flow tool once through the built function infos.
	 *
	 * @param ToolLoop          $loop  The loop.
	 * @param ObjectEntity|null $agent The agent.
	 *
	 * @return array<string, mixed> The decoded answer.
	 */
	private static function runFlow(ToolLoop $loop, ?ObjectEntity $agent): array {
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceArgs::request(functions: [self::RUN_FLOW], agent: $agent));
		return (array)json_decode((string)$infos[0]->callWithArguments(['flowId' => 'f-1']), true);
	}//end runFlow()

	/**
	 * The catalog filter keeps only array descriptors whose id was resolved.
	 *
	 * @return void
	 */
	public function testTheCatalogFilterKeepsResolvedDescriptorsOnly(): void {
		$wanted = ['name' => 'a_b_c', 'mcpId' => 'a.b.c'];
		$resolver = $this->createMock(ToolGrantResolver::class);
		$resolver->method('baseToolIds')->willReturnArgument(0);
		$resolver->method('hasWildcardGrant')->willReturn(true);
		$resolver->method('resolve')->willReturn(['a.b.c']);
		$facade = $this->facade(listTools: static fn (array $whitelist): array => ['junk', $wanted, ['name' => 'other']]);

		$functions = $this->loop(facade: $facade, resolver: $resolver)->listAgentFunctions(agent: self::agent(payload: ['tools' => []]));

		$this->assertSame([$wanted], $functions);
	}//end testTheCatalogFilterKeepsResolvedDescriptorsOnly()

	/**
	 * Above the threshold but without a reachable search tool, the full set is kept.
	 *
	 * @return void
	 */
	public function testDisclosureFailsOpenWithoutTheSearchTool(): void {
		$all = [['name' => 'x_y_search', 'mcpId' => 'x.y.search'], ['name' => 'x_y_get', 'mcpId' => 'x.y.get']];
		$facade = $this->facade(listTools: static fn (array $whitelist): array => (in_array('hermiq.searchTools', $whitelist, true) === true) ? [] : $all);

		$functions = $this->loop(facade: $facade, threshold: 1)->listAgentFunctions(agent: self::agent(payload: ['tools' => ['x.y.search', 'x.y.get']]));

		$this->assertSame($all, $functions);
	}//end testDisclosureFailsOpenWithoutTheSearchTool()

	/**
	 * The flow owner is the session user, else the agent's acting user, else its owner;
	 * without any the flow is refused.
	 *
	 * @return void
	 */
	public function testTheFlowOwnerIsResolvedInOrder(): void {
		$this->assertSame('ok', array_keys(self::runFlow(loop: $this->loop(facade: $this->facade(), session: $this->session(uid: ' bob ')), agent: self::agent(payload: ['actingUser' => 'carol'])))[0]);
		$this->assertSame('bob', $this->invoked[0]['triggeredBy']);

		self::runFlow(loop: $this->loop(facade: $this->facade(), session: $this->session(uid: null)), agent: self::agent(payload: ['actingUser' => 'carol']));
		$this->assertSame('carol', $this->invoked[1]['triggeredBy']);

		self::runFlow(loop: $this->loop(facade: $this->facade()), agent: self::agent(owner: ' dave '));
		$this->assertSame('dave', $this->invoked[2]['triggeredBy']);

		$answer = self::runFlow(loop: $this->loop(facade: $this->facade()), agent: self::agent());
		$this->assertCount(3, $this->invoked, 'A flow without an owner is never queued.');
		$this->assertStringContainsString('owner', (string)json_encode($answer));
	}//end testTheFlowOwnerIsResolvedInOrder()

	/**
	 * A switched-off agent's turn stops at its next tool call.
	 *
	 * @return void
	 */
	public function testASwitchedOffAgentStopsAtTheNextToolCall(): void {
		$availability = $this->createMock(AgentAvailabilityService::class);
		$availability->expects($this->once())->method('isOn')->with('agent-1')->willReturn(false);

		self::runFlow(loop: $this->loop(facade: $this->facade(), session: $this->session(uid: 'bob'), availability: $availability), agent: self::agent());

		$this->assertSame([], $this->invoked);
	}//end testASwitchedOffAgentStopsAtTheNextToolCall()

	/**
	 * The organisation's guardrail policy reaches the invoker: a denied tool is not called.
	 *
	 * @return void
	 */
	public function testAGuardrailDenyReachesTheInvoker(): void {
		$guardrails = $this->createMock(GuardrailPolicyService::class);
		$guardrails->expects($this->once())->method('effectivePolicyFor')->with('org-x')
			->willReturn(['toolPolicy' => [['toolId' => 'openregister.runFlow', 'classification' => 'deny']]]);
		$loop = $this->loop(facade: $this->facade(), session: $this->session(uid: 'bob'), guardrails: $guardrails);

		$infos = $loop->buildFunctionInfos(run: ToolSurfaceArgs::request(functions: [self::RUN_FLOW], agent: self::agent(), organisation: 'org-x'));
		$answer = (array)json_decode((string)$infos[0]->callWithArguments(['flowId' => 'f-1']), true);

		$this->assertSame([], $this->invoked);
		$this->assertTrue($answer['isError'] ?? false);
	}//end testAGuardrailDenyReachesTheInvoker()
}//end class
