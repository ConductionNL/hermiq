<?php

/**
 * Unit tests for ToolLoop + FacadeToolInvoker (agent-engine-port).
 *
 * Covers the Agent.tools whitelist enforcement (empty = allow all, ADR-035
 * Decision 4), per-request selectedTools narrowing including the empty-intersection
 * guard, legacy bare-id expansion, descriptor → FunctionInfo conversion (including
 * the free-form-object-to-string guard), and the invoker's facade dispatch with
 * tool_call/tool_result channel frames.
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
 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Engine;

use OCA\Hermiq\Mcp\ImageToolDescriptors;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\Engine\FacadeToolInvoker;
use OCA\Hermiq\Service\Engine\RunTraceCollector;
use OCA\Hermiq\Service\Engine\StreamYieldChannel;
use OCA\OpenRegister\Service\Capability\ToolGrantResolutionException;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\Hermiq\Service\Engine\ToolLoop;
use OCA\Hermiq\Service\Engine\ToolSurfaceRun;
use OCA\Hermiq\Service\ToolSearchService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for the facade-backed tool loop.
 *
 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
 * @spec openspec/changes/agent-tool-governance-and-disclosure/tasks.md#task-2
 * @spec openspec/changes/agent-tool-governance-and-disclosure/tasks.md#task-3
 */
class ToolLoopTest extends TestCase {
	/**
	 * Build a ToolLoop with real (stateless) governance collaborators — a real
	 * `ToolGrantResolver`/`ToolSearchService`, and a mock `ApprovalService`/
	 * `IAppConfig` defaulting the disclosure threshold to 30 (agent-tool-governance-and-disclosure)
	 * so pre-existing small-function-count tests never trip progressive disclosure.
	 *
	 * @param ToolRegistryFacade $facade The (mocked) facade.
	 * @param int $threshold Disclosure threshold override.
	 *
	 * @return ToolLoop
	 */
	private function loop(ToolRegistryFacade $facade, int $threshold = 30): ToolLoop {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn($threshold);

		return new ToolLoop(
			$facade,
			new NullLogger(),
			new ToolGrantResolver(),
			new ToolSearchService(),
			$this->createMock(ApprovalService::class),
			$appConfig
		);

	}//end loop()

	/**
	 * An Agent ObjectEntity with the given tools whitelist.
	 *
	 * @param array|null $tools The tools[] whitelist (null = field absent).
	 *
	 * @return ObjectEntity
	 */
	private function agent(?array $tools): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('agent-uuid');
		$payload = ['name' => 'Test agent'];
		if ($tools !== null) {
			$payload['tools'] = $tools;
		}

		$entity->setObject($payload);
		return $entity;
	}//end agent()

	/**
	 * A null agent yields no tools and never hits the facade.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testNullAgentYieldsNoToolsWithoutFacadeCall(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->never())->method('listTools');

		$loop = $this->loop(facade: $facade);
		$this->assertSame([], $loop->listAgentFunctions(agent: null));

	}//end testNullAgentYieldsNoToolsWithoutFacadeCall()

	/**
	 * An EMPTY whitelist means "all discovered [non-write] tools allowed":
	 * listTools([]) is called and its full result returned (ADR-035 Decision 4
	 * default) for every descriptor default-deny does not strip. Both fixture
	 * ids here are read-classified (a `.search` derived id each), so neither is
	 * stripped — see `testEmptyWhitelistPostFiltersDefaultDenyWithoutASecondFacadeCall`
	 * for the stripping behaviour itself, and
	 * `ToolGrantResolverTest::testEmptyGrantsAllowsAllExceptDerivedWritesAndFailsClosedOnHintlessNonDerivedIds()`
	 * for the hermiq-prefer-tool-hints fail-closed case this fixture deliberately avoids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testEmptyWhitelistYieldsNoToolsAtAll(): void {
		$all = [
			['name' => 'decidesk_listMeetings', 'mcpId' => 'decidesk.meeting.search', 'description' => 'List', 'parameters' => []],
			['name' => 'openregister_search', 'mcpId' => 'openregister.schemas.search', 'description' => 'Search', 'parameters' => []],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())
			->method('listTools')
			->with([])
			->willReturn($all);

		$loop = $this->loop(facade: $facade);

		// An agent with no configured tools gets NONE. This asserted `$all` until
		// 2026-08-16, when the measurement showed that default handing 89% of
		// agents ~101,000 tokens of tool definitions per turn -- over half a 200K
		// context window -- purely because nobody had filled the field in.
		$this->assertSame([], $loop->listAgentFunctions(agent: $this->agent(tools: [])));

	}//end testEmptyWhitelistYieldsNoToolsAtAll()

	/**
	 * A tools field that is absent, null-valued or only blank entries is an empty
	 * grant list too: no functions, and no exception (a tool-less agent is a
	 * legitimate conversational agent).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-empty-grants-yield-nothing
	 */
	public function testBlankGrantEntriesYieldNoToolsAtAll(): void {
		$all = [
			['name' => 'decidesk_listMeetings', 'mcpId' => 'decidesk.meeting.search', 'description' => 'List', 'parameters' => []],
			['name' => 'openregister_search', 'mcpId' => 'openregister.schemas.search', 'description' => 'Search', 'parameters' => []],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn($all);
		$loop = $this->loop(facade: $facade);

		$this->assertSame([], $loop->listAgentFunctions(agent: $this->agent(tools: null)));
		$this->assertSame([], $loop->listAgentFunctions(agent: $this->agent(tools: ['', '   ', "\t"])));

	}//end testBlankGrantEntriesYieldNoToolsAtAll()

	/**
	 * The removed `HERMIQ_LEGACY_UNSCOPED_TOOLS` switch (tool-scope-security-default)
	 * no longer widens an empty grant list, wherever it is set, and nothing in lib/
	 * reads it any more.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#scenario-no-environment-variable-can-widen-it
	 */
	public function testNoEnvironmentVariableWidensAnEmptyGrant(): void {
		$all = [
			['name' => 'openregister_search', 'mcpId' => 'openregister.schemas.search', 'description' => 'Search', 'parameters' => []],
		];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn($all);
		$loop = $this->loop(facade: $facade);

		$name = 'HERMIQ_LEGACY_UNSCOPED_TOOLS';
		putenv($name . '=1');
		$_ENV[$name]    = '1';
		$_SERVER[$name] = '1';
		try {
			$this->assertSame([], $loop->listAgentFunctions(agent: $this->agent(tools: [])));
		} finally {
			putenv($name);
			unset($_ENV[$name], $_SERVER[$name]);
		}

		$lib   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/lib', \FilesystemIterator::SKIP_DOTS));
		$found = [];
		foreach ($lib as $file) {
			if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), $name) === true) {
				$found[] = $file->getPathname();
			}
		}

		$this->assertSame([], $found, 'no lib/ code may read the removed whole-catalog switch');

	}//end testNoEnvironmentVariableWidensAnEmptyGrant()

	/**
	 * Discovery is not a route to invocation: a tool the agent can see listed but was
	 * not granted is not in the turn's functions and not in the granted set, so a
	 * call to it meets the same refusal as a call to a tool that does not exist
	 * (UnofferedToolCall).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/tool-discovery-and-access-requests/spec.md#scenario-a-discovered-tool-is-still-refused
	 */
	public function testADiscoveredButUngrantedToolIsNeitherOfferedNorGranted(): void {
		$granted    = ['name' => 'decidesk_listMeetings', 'mcpId' => 'decidesk.meeting.search', 'description' => 'List', 'parameters' => []];
		$discovered = ['name' => 'shillinq_submitVat', 'mcpId' => 'shillinq.vat_return.submit', 'description' => 'Submit', 'parameters' => []];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback(
			static fn (array $whitelist): array => array_values(
				array_filter([$granted, $discovered], static fn (array $tool): bool => in_array($tool['mcpId'], $whitelist, true))
			)
		);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(30);
		$search = new ToolSearchService();
		$loop   = new ToolLoop($facade, new NullLogger(), new ToolGrantResolver(), $search, $this->createMock(ApprovalService::class), $appConfig);

		$functions = $loop->listAgentFunctions(agent: $this->agent(tools: ['decidesk.meeting.search']));

		$this->assertSame(['decidesk.meeting.search'], array_column($functions, 'mcpId'));
		$this->assertTrue($search->isGranted(id: 'decidesk.meeting.search'));
		$this->assertFalse($search->isGranted(id: 'shillinq.vat_return.submit'));
		$this->assertFalse($search->isGranted(id: 'no.such.tool'));

	}//end testADiscoveredButUngrantedToolIsNeitherOfferedNorGranted()

	/**
	 * An agent whose allowlist names recallMemory but not rememberMemory or
	 * forgetMemory is offered only the read: the memory write tools are not in the
	 * turn's functions although the catalogue carries them.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-memory/spec.md#scenario-an-org-denies-an-agent-write-access-to-memory
	 */
	public function testAnAllowlistWithoutTheMemoryWritesOffersOnlyTheRecall(): void {
		$catalog = [
			['name' => 'hermiq_recallMemory', 'mcpId' => 'hermiq.recallMemory', 'description' => 'Recall', 'parameters' => []],
			['name' => 'hermiq_rememberMemory', 'mcpId' => 'hermiq.rememberMemory', 'description' => 'Remember', 'parameters' => []],
			['name' => 'hermiq_forgetMemory', 'mcpId' => 'hermiq.forgetMemory', 'description' => 'Forget', 'parameters' => []],
			['name' => 'decidesk_listMeetings', 'mcpId' => 'decidesk.meeting.search', 'description' => 'List', 'parameters' => []],
		];
		$facade  = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback(
			static fn (array $whitelist): array => array_values(
				array_filter($catalog, static fn (array $tool): bool => in_array($tool['mcpId'], $whitelist, true))
			)
		);

		$offered = array_column(
			$this->loop(facade: $facade)->listAgentFunctions(agent: $this->agent(tools: ['hermiq.recallMemory', 'decidesk.meeting.search'])),
			'mcpId'
		);

		$this->assertContains('hermiq.recallMemory', $offered);
		$this->assertNotContains('hermiq.rememberMemory', $offered);
		$this->assertNotContains('hermiq.forgetMemory', $offered);

	}//end testAnAllowlistWithoutTheMemoryWritesOffersOnlyTheRecall()

	/**
	 * A non-empty whitelist is passed through to listTools(); bare legacy ids
	 * are additionally expanded with the openregister. prefix.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testWhitelistPassedThroughWithLegacyExpansion(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())
			->method('listTools')
			->with(['decidesk.listMeetings', 'objects', 'openregister.objects'])
			// A resolving grant set: this test is about the whitelist that REACHES
			// the facade, and an empty return would now (correctly) raise as
			// "grants matched nothing" before the assertion could matter.
			->willReturn([['name' => 'decidesk_listMeetings']]);

		$loop = $this->loop(facade: $facade);
		$loop->listAgentFunctions(agent: $this->agent(tools: ['decidesk.listMeetings', 'objects']));

	}//end testWhitelistPassedThroughWithLegacyExpansion()

	/**
	 * selectedTools narrows a non-empty whitelist via intersection.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testSelectedToolsIntersectWhitelist(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())
			->method('listTools')
			->with(['a.one'])
			->willReturn([['name' => 'a_one']]);

		$loop = $this->loop(facade: $facade);
		$loop->listAgentFunctions(
			agent: $this->agent(tools: ['a.one', 'b.two']),
			selectedTools: ['a.one', 'c.three']
		);

	}//end testSelectedToolsIntersectWhitelist()

	/**
	 * An empty whitelist-selection intersection means NO tools — the loop must
	 * return [] and NOT call listTools([]) (which would mean "all", the exact
	 * opposite).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testEmptyIntersectionShortCircuitsToNoTools(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->never())->method('listTools');

		$loop = $this->loop(facade: $facade);
		$result = $loop->listAgentFunctions(
			agent: $this->agent(tools: ['a.one']),
			selectedTools: ['c.three']
		);

		$this->assertSame([], $result);

	}//end testEmptyIntersectionShortCircuitsToNoTools()

	/**
	 * When the agent whitelist is empty (all allowed), selectedTools becomes the
	 * effective whitelist.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-2
	 */
	public function testSelectionBecomesWhitelistWhenAgentAllowsAll(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())
			->method('listTools')
			->with(['a.one'])
			->willReturn([['name' => 'a_one']]);

		$loop = $this->loop(facade: $facade);
		$loop->listAgentFunctions(agent: $this->agent(tools: []), selectedTools: ['a.one']);

	}//end testSelectionBecomesWhitelistWhenAgentAllowsAll()

	/**
	 * A wildcard grant fetches the full catalog to expand it, then queries the
	 * facade AGAIN with the resolved (default-denied) id set — two facade calls,
	 * never a raw wildcard string reaching listTools().
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/tasks.md#task-2
	 */
	public function testWildcardGrantIsExpandedAgainstCatalogBeforeFacadeQuery(): void {
		$catalog = [
			['name' => 'pipelinq_lead_search', 'mcpId' => 'pipelinq.lead.search'],
			['name' => 'pipelinq_lead_get', 'mcpId' => 'pipelinq.lead.get'],
			['name' => 'pipelinq_lead_delete', 'mcpId' => 'pipelinq.lead.delete'],
		];
		$resolved = [
			['name' => 'pipelinq_lead_search', 'mcpId' => 'pipelinq.lead.search'],
			['name' => 'pipelinq_lead_get', 'mcpId' => 'pipelinq.lead.get'],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->exactly(2))
			->method('listTools')
			->willReturnCallback(
				function (array $whitelist) use ($catalog, $resolved): array {
					if ($whitelist === []) {
						return $catalog;
					}

					sort($whitelist);
					$this->assertSame(['pipelinq.lead.get', 'pipelinq.lead.search'], $whitelist);
					return $resolved;
				}
			);

		$loop = $this->loop(facade: $facade);
		$result = $loop->listAgentFunctions(agent: $this->agent(tools: ['pipelinq.lead.*']));

		$this->assertSame($resolved, $result);

	}//end testWildcardGrantIsExpandedAgainstCatalogBeforeFacadeQuery()

	/**
	 * A wildcard grant that expands to NOTHING must never re-query the facade
	 * with the resulting empty id list.
	 *
	 * Regression — privilege ESCALATION, the inverse of a silent zero: an empty
	 * whitelist means "all tools allowed" to the facade, so passing an empty
	 * RESOLVED set straight through turned a grant that matched nothing into a
	 * grant of the ENTIRE catalog, destructive tools included. The wildcard
	 * expanding to zero is exactly the case where that happens (the grant names a
	 * schema whose derived verb ids the catalog does not carry), and it is
	 * indistinguishable at the facade from a legitimate "all" request.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-a-turn-that-cannot-be-governed-fails-loudly-and-is-never-silently-tool-less
	 */
	public function testWildcardGrantExpandingToNothingNeverRequeriesTheFacadeWithAnEmptyWhitelist(): void {
		// The catalog carries no `openregister.schema.*` derived ids at all, so
		// the wildcard expands to zero.
		$catalog = [
			['name' => 'list_schemas'],
			['name' => 'delete_schema'],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		// Exactly ONE call — fetching the catalog to expand against. A second
		// call would necessarily carry the empty (= "all") whitelist.
		$facade->expects($this->once())
			->method('listTools')
			->with([])
			->willReturn($catalog);

		$loop = $this->loop(facade: $facade);

		$this->expectException(ToolGrantResolutionException::class);
		$loop->listAgentFunctions(agent: $this->agent(tools: ['openregister.schema.*']));

	}//end testWildcardGrantExpandingToNothingNeverRequeriesTheFacadeWithAnEmptyWhitelist()

	/**
	 * Grants that were configured but match nothing raise, rather than degrading
	 * to a silent text-only run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-a-turn-that-cannot-be-governed-fails-loudly-and-is-never-silently-tool-less
	 */
	public function testGrantsResolvingToNoToolsRaise(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn([]);

		$loop = $this->loop(facade: $facade);

		// `openregister.schemas` (plural) is not a real id — the tool is
		// `openregister.schema`. The agent loses every capability it was given.
		$this->expectException(ToolGrantResolutionException::class);
		$this->expectExceptionMessageMatches('/openregister\.schemas/');
		$loop->listAgentFunctions(agent: $this->agent(tools: ['openregister.schemas']));

	}//end testGrantsResolvingToNoToolsRaise()

	/**
	 * The `__none__` sentinel means "no tools ON PURPOSE" and must NOT raise —
	 * the one case where an empty function list is correct.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/governed-cli-mcp-transport/spec.md#requirement-a-turn-that-cannot-be-governed-fails-loudly-and-is-never-silently-tool-less
	 */
	public function testExplicitNoToolsSentinelDoesNotRaise(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn([]);

		$loop = $this->loop(facade: $facade);

		$this->assertSame(
			[],
			$loop->listAgentFunctions(agent: $this->agent(tools: [ToolGrantResolver::NO_TOOLS_SENTINEL]))
		);

	}//end testExplicitNoToolsSentinelDoesNotRaise()

	/**
	 * An empty whitelist makes ONE facade call and yields nothing.
	 *
	 * This asserted the post-filtered default-deny result until 2026-08-16. That
	 * whole-catalog path is gone: empty grants now mean no tools, so there is
	 * nothing left to post-filter. The single-facade-call property it also
	 * guarded is still worth holding.
	 *
	 * @return void
	 */
	public function testEmptyWhitelistMakesOneFacadeCallAndYieldsNothing(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('listTools')->willReturn([
			['name' => 'pipelinq_lead_search', 'mcpId' => 'pipelinq.lead.search'],
			['name' => 'pipelinq_lead_delete', 'mcpId' => 'pipelinq.lead.delete'],
		]);

		$loop = $this->loop(facade: $facade);
		$this->assertSame([], $loop->listAgentFunctions(agent: $this->agent(tools: [])));

	}//end testEmptyWhitelistMakesOneFacadeCallAndYieldsNothing()

	/**
	 * Above the disclosure threshold, only the `hermiq.searchTools` descriptor
	 * is returned — never the full resolved set.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-a-resolved-catalog-exceeds-the-disclosure-threshold
	 */
	public function testDisclosureActivatesAboveThreshold(): void {
		$many = [];
		for ($i = 0; $i < 5; $i++) {
			$many[] = ['name' => 'tool_' . $i, 'mcpId' => 'app.tool' . $i];
		}

		$searchTools = [['name' => 'hermiq_searchTools', 'mcpId' => 'hermiq.searchTools']];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback(
			function (array $whitelist) use ($many, $searchTools): array {
				if ($whitelist === ['hermiq.searchTools']) {
					return $searchTools;
				}

				return $many;
			}
		);

		$loop = $this->loop(facade: $facade, threshold: 3);
		$result = $loop->listAgentFunctions(agent: $this->agent(tools: ['app.tool0', 'app.tool1', 'app.tool2', 'app.tool3', 'app.tool4']));

		$this->assertSame($searchTools, $result);

	}//end testDisclosureActivatesAboveThreshold()

	/**
	 * Below the disclosure threshold, all resolved descriptors are returned —
	 * the meta-tool is never substituted.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-a-small-catalog-does-not-trigger-disclosure
	 */
	public function testDisclosureDoesNotActivateBelowThreshold(): void {
		$few = [
			['name' => 'a_tool', 'mcpId' => 'app.a'],
			['name' => 'b_tool', 'mcpId' => 'app.b'],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('listTools')->with(['app.a', 'app.b'])->willReturn($few);

		$loop = $this->loop(facade: $facade, threshold: 3);
		$result = $loop->listAgentFunctions(agent: $this->agent(tools: ['app.a', 'app.b']));

		$this->assertSame($few, $result);

	}//end testDisclosureDoesNotActivateBelowThreshold()

	/**
	 * Descriptors convert to FunctionInfo objects: parameters/required mapped to
	 * Parameter objects, the invoker attached as the instance, and a free-form
	 * object property represented as a string parameter (Ollama guard).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
	 */
	public function testBuildFunctionInfosConvertsDescriptors(): void {
		$descriptor = [
			'name' => 'decidesk_createMeeting',
			'description' => 'Create a meeting',
			'parameters' => [
				'properties' => [
					'title' => ['type' => 'string', 'description' => 'Meeting title'],
					'count' => ['type' => 'integer'],
					'payload' => ['type' => 'object', 'description' => 'Free-form config'],
				],
				'required' => ['title'],
			],
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$loop = $this->loop(facade: $facade);

		$infos = $loop->buildFunctionInfos(run: self::surface(functions: [$descriptor]));
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceRunBuilder::make(functions: [$descriptor]));

		$this->assertCount(1, $infos);
		$info = $infos[0];
		$this->assertSame('decidesk_createMeeting', $info->name);
		$this->assertInstanceOf(FacadeToolInvoker::class, $info->instance);
		$this->assertCount(3, $info->parameters);

		// Required names mapped back to Parameter OBJECTS.
		$this->assertCount(1, $info->requiredParameters);
		$this->assertSame('title', $info->requiredParameters[0]->name);

		// The free-form object degraded to a string parameter with guidance.
		$payloadParam = $info->parameters[2];
		$this->assertSame('payload', $payloadParam->name);
		$this->assertSame('string', $payloadParam->type);
		$this->assertStringContainsString('JSON object', $payloadParam->description);

	}//end testBuildFunctionInfosConvertsDescriptors()

	/**
	 * Characterisation of the descriptor conversion edges: entries that are not
	 * an array or carry no `name` are skipped, a descriptor without parameters
	 * yields no parameters, a non-array property definition still becomes a
	 * parameter, and a missing description defaults to an empty string.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
	 */
	public function testBuildFunctionInfosSkipsUnnamedEntriesAndDefaultsMissingParts(): void {
		$functions = [
			'not-an-array',
			['description' => 'No name'],
			['name' => 'demo_bare'],
			[
				'name' => 'demo_loose',
				'parameters' => [
					'properties' => ['flag' => 'boolean', 'title' => ['type' => 'string']],
					'required' => ['flag', 'absent'],
				],
			],
		];

		$loop = $this->loop(facade: $this->createMock(ToolRegistryFacade::class));
		$infos = $loop->buildFunctionInfos(run: self::surface(functions: $functions));
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceRunBuilder::make(functions: $functions));

		$this->assertCount(2, $infos);
		$this->assertSame('demo_bare', $infos[0]->name);
		$this->assertSame('', $infos[0]->description);
		$this->assertSame([], $infos[0]->parameters);
		$this->assertSame([], $infos[0]->requiredParameters);
		$this->assertSame('demo_loose', $infos[1]->name);
		$this->assertSame(['flag', 'title'], array_map(static fn ($p) => $p->name, $infos[1]->parameters));
		$this->assertSame(['flag'], array_map(static fn ($p) => $p->name, $infos[1]->requiredParameters));
		$this->assertSame($infos[0]->instance, $infos[1]->instance);

	}//end testBuildFunctionInfosSkipsUnnamedEntriesAndDefaultsMissingParts()

	/**
	 * The invoker routes LLPhant's magic dispatch onto invokeTool() and fans
	 * tool_call/tool_result frames out to the channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
	 */
	public function testInvokerDispatchesToFacadeAndEmitsFrames(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())
			->method('invokeTool')
			->with('decidesk_listMeetings', ['limit' => 5])
			->willReturn(
				[
					'result' => ['meetings' => ['a', 'b']],
					'isError' => false,
				]
			);

		$channel = new StreamYieldChannel();
		$toolCalls = [];
		$results = [];
		$channel->onToolCall(
			function (array $payload) use (&$toolCalls): void {
				$toolCalls[] = $payload;
			}
		);
		$channel->onToolResult(
			function (array $payload) use (&$results): void {
				$results[] = $payload;
			}
		);

		$invoker = new FacadeToolInvoker(facade: $facade, channel: $channel);

		/*
		 * Simulate LLPhant's `$instance->{$name}(...$args)` dispatch with named args.
		 */

		$encoded = $invoker->decidesk_listMeetings(limit: 5);

		$this->assertSame(['meetings' => ['a', 'b']], json_decode($encoded, true));
		$this->assertCount(1, $toolCalls);
		$this->assertSame('decidesk_listMeetings', $toolCalls[0]['toolId']);
		$this->assertSame(['limit' => 5], $toolCalls[0]['arguments']);
		$this->assertCount(1, $results);
		$this->assertFalse($results[0]['isError']);

	}//end testInvokerDispatchesToFacadeAndEmitsFrames()

	/**
	 * Without a channel the invoker is a plain blocking facade call (no frames,
	 * no error).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-engine-port/tasks.md#task-3-1
	 */
	public function testInvokerWorksWithoutChannel(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('invokeTool')->willReturn(
			[
				'result' => ['error' => 'Unknown tool: nope'],
				'isError' => true,
			]
		);

		$invoker = new FacadeToolInvoker(facade: $facade);
		$encoded = $invoker->nope();

		$this->assertSame(['error' => 'Unknown tool: nope'], json_decode($encoded, true));

	}//end testInvokerWorksWithoutChannel()

	/**
	 * `buildFunctionInfos(..., dryRun: true)` produces an invoker that
	 * neutralises a write-classified descriptor's call (run-replay-and-dry-run)
	 * — the facade is never invoked, and the descriptor's own `mcpId` is used
	 * for classification.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/run-replay-and-dry-run/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	public function testBuildFunctionInfosDryRunNeutralisesWriteTool(): void {
		$descriptor = ['name' => 'demo_create', 'description' => 'Create a thing', 'mcpId' => 'demo.schema.create'];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->never())->method('invokeTool');

		$loop = $this->loop(facade: $facade);
		$infos = $loop->buildFunctionInfos(run: self::surface(functions: [$descriptor], trace: new RunTraceCollector(), dryRun: true));
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceRunBuilder::make(functions: [$descriptor], properties: ['trace' => new RunTraceCollector(), 'dryRun' => true]));

		$invoker = $infos[0]->instance;
		$encoded = $invoker->demo_create(name: 'x');
		$decoded = json_decode($encoded, true);

		$this->assertTrue($decoded['preview']);

	}//end testBuildFunctionInfosDryRunNeutralisesWriteTool()

	/**
	 * `buildFunctionInfos(..., dryRun: true)` forwards each descriptor's
	 * declared annotations to the classifier — a 2-segment id declaring
	 * `readOnlyHint: true` AND a low `reach` is NOT neutralised, so the preview
	 * shows real data.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/run-replay-and-dry-run/specs/run-replay-and-dry-run/spec.md#requirement-dry-run-neutralises-side-effecting-tool-calls
	 */
	public function testBuildFunctionInfosDryRunForwardsDescriptorHints(): void {
		$descriptor = [
			'name' => 'pipelinq_searchLeads',
			'description' => 'Search leads',
			'mcpId' => 'pipelinq.searchLeads',
			'readOnlyHint' => true,
			'reach' => 'user',
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->once())->method('invokeTool')->willReturn(['result' => [], 'isError' => false]);

		$loop = $this->loop(facade: $facade);
		$infos = $loop->buildFunctionInfos(run: self::surface(functions: [$descriptor], dryRun: true));
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceRunBuilder::make(functions: [$descriptor], properties: ['dryRun' => true]));

		$infos[0]->instance->pipelinq_searchLeads(query: 'x');

	}//end testBuildFunctionInfosDryRunForwardsDescriptorHints()

	/**
	 * 🔴 A dry-run must NOT really invoke a read tool that egresses.
	 *
	 * `readOnlyHint: true` says the call writes nothing, and the old classifier
	 * stopped there — so a "preview" of a tool that fetches a model-chosen URL
	 * would issue the request for real. Reading is not the side effect; leaving
	 * the instance is, and a preview that has already leaked the query has done
	 * the one part of the operation that cannot be taken back.
	 *
	 * The two descriptors here differ in ONE key from the test above.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#requirement-default-deny-and-the-approval-gate-key-off-reach-in-union-with-the-existing-rule
	 */
	public function testBuildFunctionInfosDryRunNeutralisesAnEgressReadTool(): void {
		$descriptor = [
			'name' => 'hermiq_webFetch',
			'description' => 'Fetch a URL',
			'mcpId' => 'hermiq.webFetch',
			'readOnlyHint' => true,
			'scope' => 'read',
			'reach' => 'external',
		];

		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->expects($this->never())->method('invokeTool');

		$loop = $this->loop(facade: $facade);
		$infos = $loop->buildFunctionInfos(run: self::surface(functions: [$descriptor], trace: new RunTraceCollector(), dryRun: true));
		$infos = $loop->buildFunctionInfos(run: ToolSurfaceRunBuilder::make(functions: [$descriptor], properties: ['trace' => new RunTraceCollector(), 'dryRun' => true]));

		$decoded = json_decode($infos[0]->instance->hermiq_webFetch(url: 'https://example.com'), true);

		$this->assertTrue(
			$decoded['preview'],
			'A dry-run must neutralise an external-reach tool even when it declares readOnlyHint:true.'
		);

	}//end testBuildFunctionInfosDryRunNeutralisesAnEgressReadTool()
	/**
	 * The push is offered only from a grant that pins the repository and the branch;
	 * a bare push grant beside other tools drops the push and keeps the rest.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-bare-push-grant-does-not-resolve
	 */
	public function testABarePushGrantIsNotOfferedAndAScopedOneIs(): void {
		$open = ['name' => 'hermiq_workspaceOpen', 'mcpId' => 'hermiq.workspaceOpen'];
		$push = ['name' => 'hermiq_workspacePush', 'mcpId' => 'hermiq.workspacePush', 'destructiveHint' => true];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn([$open, $push]);

		$bare = $this->loop(facade: $facade)->listAgentFunctions(agent: $this->agent(tools: ['hermiq.workspaceOpen', 'hermiq.workspacePush']));
		$this->assertSame(['hermiq.workspaceOpen'], array_column($bare, 'mcpId'));

		$scoped = $this->loop(facade: $facade)->listAgentFunctions(
			agent: $this->agent(tools: ['hermiq.workspaceOpen', 'hermiq.workspacePush?repository=example-org/example-app&branch=in:feature-a,feature-b'])
		);
		$this->assertSame(['hermiq.workspaceOpen', 'hermiq.workspacePush'], array_column($scoped, 'mcpId'));

	}//end testABarePushGrantIsNotOfferedAndAScopedOneIs()

	/**
	 * An agent whose only grant is a bare push resolves to nothing and says so,
	 * at configuration time rather than mid-run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-bare-push-grant-does-not-resolve
	 */
	public function testAnAgentWithOnlyABarePushGrantFailsVisibly(): void {
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturn([['name' => 'hermiq_workspacePush', 'mcpId' => 'hermiq.workspacePush']]);

		$this->expectException(ToolGrantResolutionException::class);
		$this->loop(facade: $facade)->listAgentFunctions(agent: $this->agent(tools: ['hermiq.workspacePush']));

	}//end testAnAgentWithOnlyABarePushGrantFailsVisibly()

	/**
	 * An agent without the image grant is never offered hermiq.generateImage; one with it is.
	 *
	 * The facade stands in for OpenRegister's, which returns only the whitelisted ids;
	 * the assertion on what it is ASKED for is Hermiq's half of the filter.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/image-generation/spec.md#scenario-an-agent-without-the-grant-asks-for-an-image
	 */
	public function testTheImageToolIsOfferedOnlyWithItsGrant(): void {
		$catalog = [
			['name' => 'hermiq_readFile', 'mcpId' => 'hermiq.readFile'],
			['name' => 'hermiq_generateImage', 'mcpId' => ImageToolDescriptors::GENERATE_IMAGE],
		];
		$asked = [];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback(
			function (array $whitelist) use ($catalog, &$asked): array {
				$asked[] = $whitelist;
				return array_values(
					array_filter($catalog, static fn (array $tool): bool => in_array($tool['mcpId'], $whitelist, true))
				);
			}
		);

		$without = $this->loop(facade: $facade)->listAgentFunctions(agent: $this->agent(tools: ['hermiq.readFile']));
		$this->assertSame(['hermiq.readFile'], array_column($without, 'mcpId'));
		$this->assertNotContains(ImageToolDescriptors::GENERATE_IMAGE, array_merge(...$asked));

		$with = $this->loop(facade: $facade)->listAgentFunctions(
			agent: $this->agent(tools: ['hermiq.readFile', ImageToolDescriptors::GENERATE_IMAGE])
		);
		$this->assertSame(['hermiq.readFile', ImageToolDescriptors::GENERATE_IMAGE], array_column($with, 'mcpId'));

	}//end testTheImageToolIsOfferedOnlyWithItsGrant()
	/**
	 * An agent with only the read grant of a register schema is offered its
	 * search and get tools and never its update: the update is refused before it
	 * can be called, so the record stays as it was. With the schema's write grant
	 * the update is offered and goes through (spec-coverage-built-rows).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-tool-governance/spec.md#requirement-an-agent-reads-and-updates-register-records-within-its-grant-req-spcov-015
	 */
	public function testARegisterUpdateNeedsTheSchemasWriteGrant(): void {
		$catalog = [
			['name' => 'dossiq_permitapplication_search', 'mcpId' => 'dossiq.permitapplication.search'],
			['name' => 'dossiq_permitapplication_get', 'mcpId' => 'dossiq.permitapplication.get'],
			['name' => 'dossiq_permitapplication_create', 'mcpId' => 'dossiq.permitapplication.create'],
			['name' => 'dossiq_permitapplication_update', 'mcpId' => 'dossiq.permitapplication.update'],
		];
		$facade = $this->createMock(ToolRegistryFacade::class);
		$facade->method('listTools')->willReturnCallback(
			static function (array $whitelist) use ($catalog): array {
				if ($whitelist === []) {
					return $catalog;
				}

				return array_values(array_filter($catalog, static fn (array $tool): bool => in_array($tool['mcpId'], $whitelist, true)));
			}
		);
		$loop = $this->loop(facade: $facade);

		$readOnly = array_column($loop->listAgentFunctions(agent: $this->agent(tools: ['dossiq.permitapplication.*'])), 'mcpId');
		sort($readOnly);
		$this->assertSame(['dossiq.permitapplication.get', 'dossiq.permitapplication.search'], $readOnly);

		$writable = array_column($loop->listAgentFunctions(agent: $this->agent(tools: ['dossiq.permitapplication.*:write'])), 'mcpId');
		sort($writable);
		$this->assertSame(
			['dossiq.permitapplication.create', 'dossiq.permitapplication.get', 'dossiq.permitapplication.search', 'dossiq.permitapplication.update'],
			$writable
		);

	}//end testARegisterUpdateNeedsTheSchemasWriteGrant()

	/**
	 * A tool surface over the given descriptors, with the trace and dry-run flag set.
	 *
	 * @param array                  $functions The flattened descriptors.
	 * @param RunTraceCollector|null $trace     The trace collector.
	 * @param bool                   $dryRun    Whether the turn is a dry run.
	 *
	 * @return ToolSurfaceRun
	 */
	private static function surface(array $functions, ?RunTraceCollector $trace=null, bool $dryRun=false): ToolSurfaceRun {
		$surface            = new ToolSurfaceRun();
		$surface->functions = $functions;
		$surface->trace     = $trace;
		$surface->dryRun    = $dryRun;
		return $surface;
	}//end surface()
}//end class
