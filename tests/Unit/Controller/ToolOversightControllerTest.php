<?php

/**
 * Unit tests for ToolOversightController (agent-tool-governance-and-disclosure).
 *
 * Covers: the grant-annotated tool-catalog read (scope/destructiveHint/granted/
 * requiresExplicitGrant, disclosureActive), the owner-only tool-grants write
 * (single write-path via ObjectService::saveObject, refused for a non-owner),
 * and the tool-invocations oversight read (rich vs degraded source, tenant-
 * scoped correlation, empty state, CSV export) — including the access-denied/
 * not-found guards shared by all three endpoints.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/agent-tool-governance-and-disclosure/tasks.md#task-5
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use DateTime;
use OCA\Hermiq\Controller\ToolOversightController;
use OCA\Hermiq\Listener\AgentWaiverChangeListener;
use OCA\Hermiq\Service\Agent\AgentObjectMatcher;
use OCA\Hermiq\Service\Agent\GrantWaiverAudit;
use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\ToolAccessRequestService;
use OCA\Hermiq\Service\ToolOversight\ToolCallMarks;
use OCA\Hermiq\Service\ToolOversight\ToolCatalogView;
use OCA\Hermiq\Service\ToolOversight\ToolGrantWrites;
use OCA\Hermiq\Service\ToolOversight\ToolInvocationLog;
use OCA\Hermiq\Service\ToolOversight\ToolOversightAgents;
use OCA\Hermiq\Service\ToolOversight\ToolOversightServices;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Service\Capability\ToolGrantResolver;
use OCA\OpenRegister\Service\Capability\ToolGrantSet;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Mcp\Service\Mcp\ToolRegistryFacade;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for the tool-catalog / tool-grants / tool-invocations endpoints.
 *
 * @spec openspec/changes/agent-tool-governance-and-disclosure/tasks.md#task-5
 */
#[CoversClass(\OCA\Hermiq\Controller\ToolOversightController::class)]
#[CoversClass(\OCA\Hermiq\Service\ToolOversight\ToolOversightAgents::class)]
#[CoversClass(\OCA\Hermiq\Service\ToolOversight\ToolCatalogView::class)]
#[CoversClass(\OCA\Hermiq\Service\ToolOversight\ToolInvocationLog::class)]
#[CoversClass(\OCA\Hermiq\Service\ToolOversight\ToolGrantWrites::class)]
#[CoversClass(\OCA\Hermiq\Service\ToolOversight\ToolOversightServices::class)]
#[UsesClass(\OCA\Hermiq\Listener\AgentWaiverChangeListener::class)]
#[UsesClass(\OCA\Hermiq\Service\AgentAccessService::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\GrantWaiverAudit::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolAccessDecision::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolInvocationRows::class)]
#[UsesClass(\OCA\Hermiq\Service\Workspace\RepoEffectingGrants::class)]
#[UsesClass(\OCA\Hermiq\Controller\ToolAccessResolution::class)]
#[UsesClass(\OCA\Hermiq\Controller\ToolInvocationExport::class)]
#[UsesClass(\OCA\Hermiq\Controller\ToolGrantUpdate::class)]
#[UsesClass(\OCA\Hermiq\Service\ToolOversight\ToolCallMarks::class)]
class ToolOversightControllerTest extends TestCase {

	/**
	 * Mock request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest $request;

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock ToolRegistryFacade.
	 *
	 * @var ToolRegistryFacade&MockObject
	 */
	private ToolRegistryFacade $toolRegistry;

	/**
	 * Mock AuditTrailMapper.
	 *
	 * @var AuditTrailMapper&MockObject
	 */
	private AuditTrailMapper $auditTrailMapper;

	/**
	 * Mock IAppConfig.
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig $appConfig;

	/**
	 * Mock user session (alice by default).
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $userSession;

	/**
	 * Mock group manager (non-admin by default).
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groupManager;

	/**
	 * The waiver audit the controller writes through.
	 *
	 * @var GrantWaiverAudit
	 */
	private GrantWaiverAudit $waiverAudit;

	/**
	 * Wire fresh mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->toolRegistry = $this->createMock(ToolRegistryFacade::class);
		$this->auditTrailMapper = $this->createMock(AuditTrailMapper::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueInt')->willReturn(30);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

		// Non-admin by default; the owner/invited checks carry the existing tests.
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(false);

		$this->waiverAudit = new GrantWaiverAudit($this->auditTrailMapper, $this->userSession, $this->createMock(LoggerInterface::class));

	}//end setUp()

	/**
	 * Build the controller, forcing `richAuditAvailable()` to a fixed value via
	 * an anonymous subclass — the only seam for a class-shape check that is not
	 * behind an injected collaborator (see the controller's docblock).
	 *
	 * @param bool $richAvailable The forced `richAuditAvailable()` return value.
	 *
	 * @return ToolOversightController
	 */
	private function controller(bool $richAvailable = false): ToolOversightController {
		$services = new ToolOversightServices(
			agents: new ToolOversightAgents($this->objectService, new AgentAccessService($this->objectService, $this->createMock(LoggerInterface::class), $this->groupManager), $this->groupManager, $this->createMock(LoggerInterface::class)),
			catalog: new ToolCatalogView($this->toolRegistry, new ToolGrantResolver(), $this->appConfig),
			invocations: new ToolInvocationLog($this->objectService, $this->auditTrailMapper),
			grants: new ToolGrantWrites($this->objectService, $this->createMock(ToolAccessRequestService::class)),
			marks: new ToolCallMarks($this->objectService),
		);

		return new class($this->request, $this->userSession, $this->createMock(LoggerInterface::class), $services, $richAvailable) extends ToolOversightController {
			/**
			 * @param bool $richAvailable Forced return value.
			 */
			public function __construct(
				IRequest $request,
				IUserSession $userSession,
				LoggerInterface $logger,
				ToolOversightServices $services,
				private readonly bool $richAvailable,
			) {
				parent::__construct($request, $userSession, $logger, $services);
			}//end __construct()

			protected function richAuditAvailable(): bool {
				return $this->richAvailable;
			}//end richAuditAvailable()
		};

	}//end controller()

	/**
	 * Build an agent ObjectEntity.
	 *
	 * @param array<string,mixed> $payload The agent payload.
	 * @param string $owner The owner UID.
	 *
	 * @return ObjectEntity
	 */
	private function agent(array $payload, string $owner = 'alice'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('agent-1');
		$entity->setOwner($owner);
		$entity->setObject($payload);
		return $entity;
	}//end agent()

	/**
	 * Build an AuditTrail MCP-invocation stub row.
	 *
	 * @param string $user Acting user.
	 * @param string $toolId Full tool id.
	 * @param string $at ISO-ish created timestamp.
	 *
	 * @return AuditTrail
	 */
	private function mcpEntry(string $user, string $toolId, string $at): AuditTrail {
		$entry = new AuditTrail();
		$entry->setUser($user);
		$entry->setToolId($toolId);
		$entry->setAction('mcp.' . substr($toolId, (strrpos($toolId, '.') + 1)));
		$entry->setParamsDigest('deadbeef');
		$entry->setResultSummary(['isError' => false, 'id' => 'obj-1']);
		$entry->setObjectUuid('obj-1');
		$entry->setCreated(new DateTime($at));
		return $entry;
	}//end mcpEntry()

	/**
	 * toolCatalog returns the derived catalog annotated with granted/
	 * requiresExplicitGrant per the resolved (grant-filtered, default-denied) set.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/design.md#api-design
	 */
	public function testToolCatalogAnnotatesGrantedAndRequiresExplicitGrant(): void {
		$catalog = [
			['name' => 'pipelinq_lead_search', 'mcpId' => 'pipelinq.lead.search'],
			['name' => 'pipelinq_lead_delete', 'mcpId' => 'pipelinq.lead.delete'],
		];
		$this->toolRegistry->method('listTools')->willReturn($catalog);
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['pipelinq.lead.*']]));

		$response = $this->controller()->toolCatalog('agent-1');
		$data = $response->getData();

		$this->assertCount(2, $data['tools'], 'Both catalog tools must be listed, granted or not.');
		$this->assertSame(1, $data['resolvedCount'], 'Only the read verb is resolved (default-deny on delete).');
		$tools = [];
		foreach ($data['tools'] as $tool) {
			$tools[$tool['id']] = $tool;
		}

		$this->assertTrue($tools['pipelinq.lead.search']['granted']);
		$this->assertFalse($tools['pipelinq.lead.search']['destructiveHint']);
		$this->assertFalse($tools['pipelinq.lead.delete']['granted']);
		$this->assertTrue($tools['pipelinq.lead.delete']['destructiveHint']);
		$this->assertTrue($tools['pipelinq.lead.delete']['requiresExplicitGrant']);
		$this->assertFalse($data['disclosureActive']);

	}//end testToolCatalogAnnotatesGrantedAndRequiresExplicitGrant()

	/**
	 * The oversight catalogue shows a bare push grant as NOT granted, so an
	 * operator sees the misconfiguration before a run needs it; a scoped one is granted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-a-bare-push-grant-does-not-resolve
	 */
	public function testToolCatalogShowsABarePushGrantAsNotGranted(): void {
		$this->toolRegistry->method('listTools')->willReturn(
			[['name' => 'hermiq_workspacePush', 'mcpId' => 'hermiq.workspacePush', 'destructiveHint' => true]]
		);
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$this->agent(['tools' => ['hermiq.workspacePush']]),
			$this->agent(['tools' => ['hermiq.workspacePush?repository=example-org/example-app&branch=feature-a']])
		);

		$bare = $this->controller()->toolCatalog('agent-1')->getData();
		$this->assertFalse($bare['tools'][0]['granted']);
		$this->assertTrue($bare['tools'][0]['destructiveHint']);

		$scoped = $this->controller()->toolCatalog('agent-1')->getData();
		$this->assertTrue($scoped['tools'][0]['granted']);
		$this->assertTrue($scoped['tools'][0]['destructiveHint'], 'Narrowing never downgrades the classification.');

	}//end testToolCatalogShowsABarePushGrantAsNotGranted()

	/**
	 * toolCatalog refuses an agent the caller cannot view (private, non-owner,
	 * not invited) with 403 — never leaking the catalog.
	 *
	 * @return void
	 */
	public function testToolCatalogRefusesNonAccessibleAgent(): void {
		$this->objectService->method('find')->willReturn(
			$this->agent(['tools' => [], 'isPrivate' => true], 'carol')
		);

		$response = $this->controller()->toolCatalog('agent-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());

	}//end testToolCatalogRefusesNonAccessibleAgent()

	/**
	 * An instance admin may inspect the tool catalogue of a private agent they do
	 * not own — including a system-owned seeded agent (owner `__system__`) — via
	 * the oversight bypass. Without it, admins get a spurious 403 on the very
	 * agents they are meant to oversee (EU AI Act art.12/14).
	 *
	 * @return void
	 */
	public function testToolCatalogAllowsInstanceAdminOnSystemOwnedAgent(): void {
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->objectService->method('find')->willReturn(
			$this->agent(['tools' => [], 'isPrivate' => true], '__system__')
		);
		$this->toolRegistry->method('listTools')->willReturn([]);

		$response = $this->controller()->toolCatalog('agent-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testToolCatalogAllowsInstanceAdminOnSystemOwnedAgent()

	/**
	 * toolCatalog 404s when the agent cannot be found.
	 *
	 * @return void
	 */
	public function testToolCatalogNotFound(): void {
		$this->objectService->method('find')->willReturn(null);

		$response = $this->controller()->toolCatalog('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testToolCatalogNotFound()

	/**
	 * A THROWING agent lookup is the same 404, not a 500.
	 *
	 * `ObjectService::find()` documents `@throws Exception If the object is not
	 * found`, and both `toolCatalog()` and `updateToolGrants()` call
	 * `loadAgentForOversight()` OUTSIDE their own try block — so before the fix
	 * the throw escaped to the dispatcher as a framework 500 with a stack trace
	 * on a `#[NoAdminRequired]` route.
	 *
	 * @return void
	 */
	public function testToolCatalogThrowingLookupIsNotFound(): void {
		$this->objectService->method('find')->willThrowException(new DoesNotExistException('no such object'));

		$response = $this->controller()->toolCatalog('missing');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testToolCatalogThrowingLookupIsNotFound()

	/**
	 * The owner marks a tool call as misuse: 201 with the mark, written on the
	 * agent with the operator's uid (row ov-tool-oversight).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#requirement-per-agent-tool-invocation-oversight-surface-ai-act-art-12-14
	 */
	public function testTheOwnerMarksAToolCallAsMisuse(): void {
		$this->objectService->method('find')->willReturn($this->agent(['name' => 'Woo-triage', 'tools' => ['hermiq.sendMail']], 'alice'));
		$this->request->method('getParam')->with('reason')->willReturn('Sending mail is not part of this agent\'s task');

		$saved = [];
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				return new ObjectEntity();
			}
		);

		$response = $this->controller()->markToolInvocation('agent-1', 'call-17');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['callId', 'label', 'reason', 'markedBy', 'markedAt'], array_keys($response->getData()));
		$this->assertSame('misuse', $response->getData()['label']);
		$this->assertSame('alice', $response->getData()['markedBy']);
		$this->assertSame([$response->getData()], $saved[0]['toolCallMarks']);
	}//end testTheOwnerMarksAToolCallAsMisuse()

	/**
	 * A mark without a reason is refused with 400 and nothing is written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#requirement-per-agent-tool-invocation-oversight-surface-ai-act-art-12-14
	 */
	public function testAMarkWithoutAReasonIsRefused(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->request->method('getParam')->with('reason')->willReturn('  ');
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->markToolInvocation('agent-1', 'call-17');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'A mark needs a reason.'], $response->getData());
	}//end testAMarkWithoutAReasonIsRefused()

	/**
	 * Somebody who may not modify the agent cannot mark its calls.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#requirement-per-agent-tool-invocation-oversight-surface-ai-act-art-12-14
	 */
	public function testANonOwnerCannotMark(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'bob'));
		$this->request->method('getParam')->willReturn('a reason');
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->markToolInvocation('agent-1', 'call-17')->getStatus());
	}//end testANonOwnerCannotMark()

	/**
	 * The tool activity shows a marked call with its mark.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#requirement-per-agent-tool-invocation-oversight-surface-ai-act-art-12-14
	 */
	public function testTheToolActivityShowsTheMark(): void {
		$mark = ['callId' => 'entry-1', 'label' => 'misuse', 'reason' => 'r', 'markedBy' => 'alice', 'markedAt' => '2026-11-13T10:00:00+00:00'];
		$this->objectService->method('find')->willReturn($this->agent(['tools' => [], 'toolCallMarks' => [$mark]], 'alice'));
		$this->objectService->method('findAll')->willReturn([]);
		$entry = $this->mcpEntry('alice', 'hermiq.sendMail', '2026-11-12T10:00:00+00:00');
		$entry->setUuid('entry-1');
		$this->auditTrailMapper->method('findAll')->willReturn([$entry]);

		$rows = $this->controller(richAvailable: true)->toolInvocations('agent-1')->getData()['rows'];

		$this->assertCount(1, $rows);
		$this->assertSame('entry-1', $rows[0]['callId']);
		$this->assertSame($mark, $rows[0]['mark']);
	}//end testTheToolActivityShowsTheMark()

	/**
	 * The owner may persist a waiver, and the stored list and the read-back both
	 * keep the `#noapproval` entry verbatim.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/agent-capability-reach/spec.md#scenario-a-waiver-survives-a-persist-and-read-back
	 */
	public function testTheOwnersWaiverIsAcceptedAndSurvivesReadBack(): void {
		$waived = 'hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT;
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['hermiq.listFiles']], 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn(['hermiq.listFiles', $waived]);

		$saved = [];
		$this->objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function (array $object) use (&$saved): ObjectEntity {
					$saved[] = $object;
					$entity = new ObjectEntity();
					$entity->setObject($object);
					return $entity;
				}
			);

		$response = $this->controller()->updateToolGrants('agent-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus(), 'The owner is not obstructed.');
		$this->assertSame(['hermiq.listFiles', $waived], $saved[0]['tools']);
		$this->assertContains($waived, ToolGrantSet::fromStored($response->getData()['tools'])->toGrantStrings());

	}//end testTheOwnersWaiverIsAcceptedAndSurvivesReadBack()

	/**
	 * updateToolGrants persists the new grant array via ObjectService::saveObject
	 * (single write-path) for the owner.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/design.md#put-apiagentsagentidtool-grants
	 */
	public function testUpdateToolGrantsPersistsForOwner(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn(['pipelinq.lead.*', 'pipelinq.lead.delete']);

		$saved = [];
		$this->objectService->expects($this->once())
			->method('saveObject')
			->willReturnCallback(
				function (array $object) use (&$saved): ObjectEntity {
					$saved[] = $object;
					$entity = new ObjectEntity();
					$entity->setObject($object);
					return $entity;
				}
			);

		$response = $this->controller()->updateToolGrants('agent-1');

		// 🔴 PERSISTED AS A LIST, because the schema is the contract.
		//
		// This assertion used to require the structure, and that requirement was
		// wrong: `Agent.tools` is declared `type: array`, OpenRegister allows
		// exactly ONE type per property, and a structured write therefore failed
		// validation on EVERY save — an owner pressing Save on an unchanged
		// matrix got a 500. Verified live before this was changed. The structure
		// is the domain model (see ToolGrantSet); the stored shape is the list.
		$this->assertSame(
			['pipelinq.lead.*', 'pipelinq.lead.delete'],
			$saved[0]['tools'],
			'grants must be stored in the shape Agent.tools declares — a list of grant strings'
		);

		// And the same grants come back out, unchanged in meaning.
		$this->assertSame(
			['pipelinq.lead.*', 'pipelinq.lead.delete'],
			ToolGrantSet::fromStored($response->getData()['tools'])->toGrantStrings(),
			'the response must describe exactly the grants that were requested'
		);

	}//end testUpdateToolGrantsPersistsForOwner()

	/**
	 * updateToolGrants refuses a non-owner: 403, and Agent.tools is never
	 * touched (gate-7 no-admin-idor).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md
	 */
	public function testUpdateToolGrantsRefusesNonOwner(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['a.b.search']], 'carol'));
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->updateToolGrants('agent-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());

	}//end testUpdateToolGrantsRefusesNonOwner()

	/**
	 * 🔴 A non-owner may not persist a grant list carrying a waiver, and the
	 * refusal is the SAME refusal as for any other grant edit.
	 *
	 * This looks like a duplicate of the test above and is not. The one above
	 * proves the guard exists; this one proves the guard is reached on the path
	 * that matters most, because a waiver is the single most valuable thing an
	 * attacker could add to somebody else's agent — it removes the human who
	 * would otherwise notice. If a future refactor moved waiver handling ahead
	 * of the owner check (to "validate the syntax first", say), the test above
	 * would still pass.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#scenario-a-non-owner-is-refused-on-hermiqs-tool-grants-endpoint
	 */
	public function testUpdateToolGrantsRefusesANonOwnerAddingAWaiver(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['a.b.search']], 'carol'));
		$this->objectService->expects($this->never())->method('saveObject');
		$this->auditTrailMapper->expects($this->never())->method('recordObjectEvent');

		$this->request->method('getParam')->with('grants')
			->willReturn(['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT]);

		$response = $this->controller()->updateToolGrants('agent-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());

	}//end testUpdateToolGrantsRefusesANonOwnerAddingAWaiver()

	/**
	 * 🔴 Adding a waiver writes a DISTINCT audit event naming what was added.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#scenario-adding-a-waiver-writes-a-distinct-audit-event
	 */
	public function testAddingAWaiverWritesADistinctAuditEvent(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['hermiq.sendMail']], 'alice'));
		$this->request->method('getParam')->with('grants')
			->willReturn(['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT]);
		$this->objectService->method('saveObject')->willReturnCallback($this->savingWithObjectEvent());

		$captured = [];
		$this->auditTrailMapper->expects($this->once())->method('recordObjectEvent')
			->willReturnCallback(
				function (ObjectAuditEvent $event) use (&$captured) {
					$captured = ['action' => $event->action, 'context' => $event->context];
					return new AuditTrail();
				}
			);

		$this->controller()->updateToolGrants('agent-1');

		$this->assertSame(ToolOversightController::WAIVER_AUDIT_ACTION, $captured['action']);
		$this->assertSame(['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT], $captured['context']['added']);
		$this->assertSame([], $captured['context']['removed']);
		$this->assertSame('alice', $captured['context']['actor']);

	}//end testAddingAWaiverWritesADistinctAuditEvent()


	/**
	 * 🔴 Removing a waiver is audited too.
	 *
	 * Re-enabling approval is the SAFE direction, so it is tempting to log only
	 * the dangerous one. But a trail that never records the removal cannot show
	 * that a waiver was temporary, and "approval was off for two hours during
	 * the incident" is precisely what an auditor needs to establish.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#scenario-removing-a-waiver-writes-a-distinct-audit-event
	 */
	public function testRemovingAWaiverWritesADistinctAuditEvent(): void {
		$this->objectService->method('find')->willReturn(
			$this->agent(['tools' => ['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT]], 'alice')
		);
		$this->request->method('getParam')->with('grants')->willReturn(['hermiq.sendMail']);
		$this->objectService->method('saveObject')->willReturnCallback($this->savingWithObjectEvent());

		$captured = [];
		$this->auditTrailMapper->expects($this->once())->method('recordObjectEvent')
			->willReturnCallback(
				function (ObjectAuditEvent $event) use (&$captured) {
					$captured = ['action' => $event->action, 'context' => $event->context];
					return new AuditTrail();
				}
			);

		$this->controller()->updateToolGrants('agent-1');

		$this->assertSame(ToolOversightController::WAIVER_AUDIT_ACTION, $captured['action']);
		$this->assertSame(['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT], $captured['context']['removed']);
		$this->assertSame([], $captured['context']['added']);

	}//end testRemovingAWaiverWritesADistinctAuditEvent()

	/**
	 * 🔴 THE CONTROL: an ordinary grant change writes NO waiver event.
	 *
	 * Without this, both tests above would pass on an implementation that fired
	 * the audit on every single grant update — which would make the event
	 * useless for the question it exists to answer, while looking thoroughly
	 * covered.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#scenario-an-ordinary-grant-change-is-not-reported-as-a-waiver-event
	 */
	public function testAnOrdinaryGrantChangeWritesNoWaiverEvent(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => ['pipelinq.lead.search']], 'alice'));
		$this->request->method('getParam')->with('grants')
			->willReturn(['pipelinq.lead.search', 'pipelinq.lead.get']);
		$this->objectService->method('saveObject')->willReturnCallback($this->savingWithObjectEvent());

		$this->auditTrailMapper->expects($this->never())->method('recordObjectEvent');

		$response = $this->controller()->updateToolGrants('agent-1');

		$this->assertSame(200, $response->getStatus(), 'The grant change itself must still succeed.');

	}//end testAnOrdinaryGrantChangeWritesNoWaiverEvent()

	/**
	 * An unchanged waiver set is not an event either — re-saving the same list
	 * must not manufacture a trail of edits nobody made.
	 *
	 * @return void
	 */
	public function testAnUnchangedWaiverSetWritesNoEvent(): void {
		$grants = ['hermiq.sendMail' . ToolGrantResolver::WAIVER_FRAGMENT, 'pipelinq.lead.search'];

		$this->objectService->method('find')->willReturn($this->agent(['tools' => $grants], 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn(array_reverse($grants));
		$this->objectService->method('saveObject')->willReturnCallback($this->savingWithObjectEvent());

		$this->auditTrailMapper->expects($this->never())->method('recordObjectEvent');

		$this->controller()->updateToolGrants('agent-1');

	}//end testAnUnchangedWaiverSetWritesNoEvent()

	/**
	 * 🔴 The write payload carries no `@self`, no nulls and no empty objects.
	 *
	 * All three make OpenRegister's schema resolver fail with
	 * `$ref must be a non-empty string` — a 500 for the OWNER on a perfectly
	 * valid request. It only reproduces on an agent whose optional object
	 * fields were never populated, i.e. a freshly created one, which is why the
	 * endpoint looked healthy on a long-lived dev instance for months and broke
	 * the moment an e2e ran it on a clean install.
	 *
	 * `tools` is asserted separately BECAUSE it is exempt from the sweep: an
	 * intentional empty grant list must still be written, and a naive
	 * "strip everything empty" would silently drop the one field this endpoint
	 * exists to set.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-capability-reach/specs/agent-capability-reach/spec.md#requirement-only-the-agent-owner-may-persist-a-grant-list-carrying-a-waiver
	 */
	public function testWritePayloadOmitsMetadataNullsAndEmptyObjects(): void {
		$stored = [
			'name' => 'a',
			'tools' => ['x.y.search'],
			'@self' => ['id' => 'agent-1', 'owner' => 'alice'],
			'configuration' => [],
			'prompt' => null,
			'model' => 'gpt',
		];

		$this->objectService->method('find')->willReturn($this->agent($stored, 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn([]);

		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntity {
				$saved = $object;
				$entity = new ObjectEntity();
				$entity->setUuid('agent-1');
				$entity->setObject($object);
				return $entity;
			}
		);

		$response = $this->controller()->updateToolGrants('agent-1');

		$this->assertSame(200, $response->getStatus());
		$this->assertArrayNotHasKey('@self', $saved, 'OR metadata must never be written back.');
		$this->assertArrayNotHasKey('configuration', $saved, 'An empty object must be OMITTED, not sent as {}.');
		$this->assertArrayNotHasKey('prompt', $saved, 'A null must be OMITTED, not sent as null.');
		$this->assertSame('gpt', $saved['model'] ?? null, 'A populated field must still be carried forward.');
		$this->assertSame([], $saved['tools'] ?? null, 'An intentional EMPTY grant list must survive the sweep.');

	}//end testWritePayloadOmitsMetadataNullsAndEmptyObjects()

	/**
	 * A `saveObject` stub returning an entity carrying the written payload.
	 *
	 * @return callable
	 */
	private function savingEntity(): callable {
		return static function (array $object): ObjectEntity {
			$entity = new ObjectEntity();
			$entity->setUuid('agent-1');
			$entity->setObject($object);
			return $entity;
		};

	}//end savingEntity()

	/**
	 * A saveObject() stand-in that, like OpenRegister, raises the object update
	 * event inside the save, heard by the waiver listener; the old object is the
	 * one find() returns.
	 *
	 * @return callable
	 */
	private function savingWithObjectEvent(): callable {
		$matcher = $this->createMock(AgentObjectMatcher::class);
		$matcher->method('isAgent')->willReturn(true);
		$listener = new AgentWaiverChangeListener($this->waiverAudit, $matcher, $this->createMock(LoggerInterface::class));

		return function (array $object) use ($listener): ObjectEntity {
			$saved = ($this->savingEntity())($object);
			$listener->handle(new ObjectUpdatedEvent($saved, $this->objectService->find('agent-1')));
			return $saved;
		};

	}//end savingWithObjectEvent()

	/**
	 * toolInvocations (rich source) lists this agent's correlated-owner MCP
	 * invocation rows, newest first, and NEVER a row belonging to a different
	 * agent/tenant's owner.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-an-operator-reviews-an-agents-tool-activity
	 */
	public function testToolInvocationsRichSourceTenantScopedNewestFirst(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->objectService->method('findAll')->willReturn([]);

		$older = $this->mcpEntry('alice', 'pipelinq.lead.search', '2026-01-01T00:00:00+00:00');
		$newer = $this->mcpEntry('alice', 'pipelinq.lead.create', '2026-06-01T00:00:00+00:00');
		$other = $this->mcpEntry('mallory', 'pipelinq.lead.delete', '2026-06-02T00:00:00+00:00');
		$this->auditTrailMapper->method('findAll')->willReturn([$older, $newer, $other]);

		$response = $this->controller(richAvailable: true)->toolInvocations('agent-1');
		$data = $response->getData();

		$this->assertTrue($data['available']);
		$this->assertSame('or-mcp-invocation-audit', $data['source']);
		$this->assertCount(2, $data['rows'], 'Only the tenant-scoped (alice-owned) rows must appear.');
		$this->assertSame('pipelinq.lead.create', $data['rows'][0]['toolId'], 'Newest first.');
		$this->assertSame('pipelinq.lead.search', $data['rows'][1]['toolId']);

	}//end testToolInvocationsRichSourceTenantScopedNewestFirst()

	/**
	 * toolInvocations refuses a user who may not see the agent (a private agent,
	 * not the owner, not invited, not an admin) with 403, before any audit read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-an-operator-reviews-an-agents-tool-activity
	 */
	public function testToolInvocationsRefusesAUserWhoMayNotSeeTheAgentBeforeReadingTheAudit(): void {
		$this->objectService->method('find')->willReturn($this->agent(payload: ['tools' => [], 'isPrivate' => true], owner: 'bob'));
		$this->objectService->expects($this->never())->method('findAll');
		$this->auditTrailMapper->expects($this->never())->method('findAll');

		foreach ([true, false] as $richAvailable) {
			$response = $this->controller(richAvailable: $richAvailable)->toolInvocations(agentId: 'agent-1', format: 'csv');
			$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $response->getStatus());
			$this->assertSame(expected: ['error' => 'Access denied to this agent'], actual: $response->getData());
		}

	}//end testToolInvocationsRefusesAUserWhoMayNotSeeTheAgentBeforeReadingTheAudit()

	/**
	 * toolInvocations degrades gracefully when the richer shape is absent —
	 * never errors, never fabricates, and indicates the reduced detail.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-the-richer-invocation-audit-shape-is-not-yet-available
	 */
	public function testToolInvocationsDegradesGracefullyWhenRichShapeAbsent(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->objectService->method('findAll')->willReturn([]);
		$this->auditTrailMapper->method('findAll')->willReturn([]);

		$response = $this->controller(richAvailable: false)->toolInvocations('agent-1');
		$data = $response->getData();

		$this->assertFalse($data['available']);
		$this->assertSame('run-audit-log', $data['source']);
		$this->assertSame([], $data['rows']);

	}//end testToolInvocationsDegradesGracefullyWhenRichShapeAbsent()

	/**
	 * An agent with no recorded invocations renders an empty row list — never a
	 * fabricated row.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-tool-governance-and-disclosure/specs/agent-tool-governance/spec.md#scenario-an-agent-has-no-recorded-invocations
	 */
	public function testToolInvocationsEmptyState(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->objectService->method('findAll')->willReturn([]);
		$this->auditTrailMapper->method('findAll')->willReturn([]);

		$response = $this->controller(richAvailable: true)->toolInvocations('agent-1');

		$this->assertSame([], $response->getData()['rows']);

	}//end testToolInvocationsEmptyState()

	/**
	 * `format=csv` returns a downloadable CSV response instead of JSON.
	 *
	 * @return void
	 */
	public function testToolInvocationsCsvExport(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->objectService->method('findAll')->willReturn([]);
		$this->auditTrailMapper->method('findAll')->willReturn(
			[$this->mcpEntry('alice', 'pipelinq.lead.search', '2026-06-01T00:00:00+00:00')]
		);

		$response = $this->controller(richAvailable: true)->toolInvocations('agent-1', format: 'csv');

		$this->assertInstanceOf(DataDownloadResponse::class, $response);

	}//end testToolInvocationsCsvExport()

	/**
	 * toolInvocations 404s when the agent cannot be found.
	 *
	 * @return void
	 */
	public function testToolInvocationsNotFound(): void {
		$this->objectService->method('find')->willReturn(null);

		$response = $this->controller()->toolInvocations('missing');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testToolInvocationsNotFound()

	/**
	 * Serve the agent object and the tool-access-request object from one `find()`.
	 *
	 * ⚠️ Keyed on the FIRST POSITIONAL argument only. `ToolOversightController`
	 * calls `find(id: …, register: …, schema: …)` with NAMED arguments, but a
	 * PHPUnit mock cannot observe argument names: it resolves them against the
	 * real `ObjectService::find()` signature and then invokes this callback
	 * POSITIONALLY. Matching on `$args[0]` (the id) is therefore the only
	 * binding that cannot silently invert if a parameter is inserted upstream —
	 * and the agent id and request id are distinct strings, so it is unambiguous.
	 *
	 * @param ObjectEntity|null $agent   The agent to serve for 'agent-1'.
	 * @param array<string, mixed>|null $request The request payload for 'req-1'.
	 *
	 * @return void
	 */
	private function serveAgentAndRequest(?ObjectEntity $agent, ?array $request): void {
		$this->objectService->method('find')->willReturnCallback(
			function (...$args) use ($agent, $request): ?ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$id = (string)($args[0] ?? '');
				if ($id === 'agent-1') {
					return $agent;
				}

				if ($id === 'req-1' && $request !== null) {
					$entity = new ObjectEntity();
					$entity->setUuid('req-1');
					$entity->setObject($request);
					return $entity;
				}

				return null;
			}
		);

	}//end serveAgentAndRequest()

	/**
	 * A user who does not own the agent gets the SAME 404 as a missing request,
	 * and nothing is written.
	 *
	 * This is the endpoint's IDOR guard. The refusal must not distinguish "not
	 * yours" from "no such request": a distinct status would let any authenticated
	 * user enumerate which tool-access requests exist on agents they do not own.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestRefusesNonOwnerWithoutWriting(): void {
		// Owned by bob; the session user is alice.
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'bob'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'granted');
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testResolveToolAccessRequestRefusesNonOwnerWithoutWriting()

	/**
	 * An empty session uid never owns an agent, not even one whose stored owner is empty too.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestRefusesAnEmptyUidOnAnUnownedAgent(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], ''),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'granted');
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testResolveToolAccessRequestRefusesAnEmptyUidOnAnUnownedAgent()

	/**
	 * A request belonging to a DIFFERENT agent cannot be resolved through this
	 * agent's URL, even by that agent's legitimate owner.
	 *
	 * Without this check the owner of any agent could resolve any request in the
	 * register by quoting its id under their own agent — and the grant would then
	 * be written to THEIR agent, harvesting a tool another owner was asked for.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestRefusesRequestRaisedForAnotherAgent(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'alice'),
			['agentId' => 'someone-elses-agent', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'granted');
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testResolveToolAccessRequestRefusesRequestRaisedForAnotherAgent()

	/**
	 * Only 'granted' and 'refused' are decisions; anything else is a 400 and
	 * writes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-an-agent-must-be-able-to-request-access-and-must-not-be-able-to-grant-it
	 */
	public function testResolveToolAccessRequestRejectsAnUnknownDecision(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'maybe');
		$this->objectService->expects($this->never())->method('saveObject');

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testResolveToolAccessRequestRejectsAnUnknownDecision()

	/**
	 * The owner granting a request appends exactly the REQUESTED tool to
	 * `Agent.tools`, preserving the grants already there.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestGrantAppendsTheRequestedTool(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => ['hermiq.listFiles']], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'granted');

		$written = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$written): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				// Positional for the same reason serveAgentAndRequest() is.
				$written[] = $args[0];
				return new ObjectEntity();
			}
		);

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertNotSame([], $written, 'the grant write never reached ObjectService');
		$this->assertSame(
			['hermiq.listFiles', 'hermiq.sendMail'],
			$written[0]['tools'],
			'granting must APPEND the requested tool, not replace the existing grants'
		);

	}//end testResolveToolAccessRequestGrantAppendsTheRequestedTool()

	/**
	 * A grant write that FAILS is reported as a failure, never as a success.
	 *
	 * 🔴 This method widens an authorization boundary. If the write throws and
	 * the endpoint still answers 200, the owner is told the agent was granted a
	 * tool it does not hold — and the next person to look at the request sees it
	 * resolved. The translation exists so the failure is visible as a 500 rather
	 * than as an HTML error page in place of the JSON the client parses.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestReportsAFailedWrite(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'granted');

		$this->objectService->method('saveObject')
			->willThrowException(new RuntimeException('storage is down'));

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(
			Http::STATUS_INTERNAL_SERVER_ERROR,
			$response->getStatus(),
			'a failed grant write must not answer 200'
		);
		$this->assertArrayHasKey('error', $response->getData());
	}//end testResolveToolAccessRequestReportsAFailedWrite()

	/**
	 * A refusal is recorded without touching the agent's grants.
	 *
	 * The two decisions share one write path, and only one of them may widen a
	 * grant — so "refused" is asserted on what it did NOT write.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveToolAccessRequestRefusalGrantsNothing(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => ['hermiq.listFiles']], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'refused');

		$written = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$written): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$written[] = $args[0];
				return new ObjectEntity();
			}
		);

		$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('refused', $response->getData()['status']);

		foreach ($written as $payload) {
			$this->assertNotContains(
				'hermiq.sendMail',
				($payload['tools'] ?? []),
				'a refusal must never append the requested tool'
			);
		}
	}//end testResolveToolAccessRequestRefusalGrantsNothing()

	/**
	 * Answer the request's parameters for a decision on the tool the owner was
	 * shown, with a forged decider beside it.
	 *
	 * @param string $decision The decision posted.
	 * @param string $toolId   The tool the card showed.
	 *
	 * @return void
	 */
	private function decide(string $decision, string $toolId = 'hermiq.sendMail'): void {
		$params = ['decision' => $decision, 'toolId' => $toolId, 'userId' => 'mallory', 'decidedBy' => 'mallory'];
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default)
		);

	}//end decide()

	/**
	 * A request that is no longer pending is not decided again, and nothing is written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveRefusesARequestThatIsNoLongerPending(): void {
		foreach (['refused', 'granted', ''] as $status) {
			$this->setUp();
			$this->serveAgentAndRequest(
				$this->agent(['tools' => []], 'alice'),
				['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => $status]
			);
			$this->decide(decision: 'granted');
			$this->objectService->expects($this->never())->method('saveObject');

			$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

			$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), 'status ' . $status);
		}

	}//end testResolveRefusesARequestThatIsNoLongerPending()

	/**
	 * A decision about another tool than the one stored is refused: the requester
	 * may not swap the tool behind the card the owner was shown.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testResolveRefusesASwappedTool(): void {
		foreach (['hermiq.listFiles', '', 'HERMIQ.SENDMAIL', 'hermiq.SendMail', 'hermiq%2EsendMail', 'hermiq.sendMail '] as $shown) {
			$this->setUp();
			$this->serveAgentAndRequest(
				$this->agent(['tools' => []], 'alice'),
				['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
			);
			$this->decide(decision: 'granted', toolId: $shown);
			$this->objectService->expects($this->never())->method('saveObject');

			$response = $this->controller()->resolveToolAccessRequest('agent-1', 'req-1');

			$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), 'shown ' . $shown);
		}

	}//end testResolveRefusesASwappedTool()

	/**
	 * The decider is the session user, whatever userId or decidedBy the request sends.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testTheDeciderIsNeverTakenFromTheRequest(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'refused');
		$written = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$written): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$written[] = $args[0];
				return new ObjectEntity();
			}
		);

		$this->assertSame(Http::STATUS_OK, $this->controller()->resolveToolAccessRequest('agent-1', 'req-1')->getStatus());
		$this->assertSame('alice', $written[0]['decidedBy'] ?? null);

	}//end testTheDeciderIsNeverTakenFromTheRequest()

	/**
	 * The decision on a request is written on the system path: the owner-only
	 * update rule of the ToolAccessRequest schema would refuse an agent owner
	 * who did not raise the request, and the controller has already checked
	 * that the caller owns the agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testTheDecisionIsWrittenOnTheSystemPath(): void {
		$this->serveAgentAndRequest(
			$this->agent(['tools' => []], 'alice'),
			['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending']
		);
		$this->decide(decision: 'refused');

		$names = array_map(
			static fn ($parameter): string => $parameter->getName(),
			LegacyObjectArgs::parameters(ObjectService::class, 'saveObject')
		);
		$writes = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$writes, $names): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$named = [];
				foreach ($args as $position => $value) {
					$named[is_int($position) === true ? $names[$position] : $position] = $value;
				}

				$writes[] = $named;
				return new ObjectEntity();
			}
		);

		$this->assertSame(Http::STATUS_OK, $this->controller()->resolveToolAccessRequest('agent-1', 'req-1')->getStatus());
		$this->assertCount(1, $writes);
		$this->assertSame('toolAccessRequest', $writes[0]['schema']);
		$this->assertSame('refused', $writes[0]['object']['status']);
		$this->assertFalse($writes[0]['_rbac'] ?? true, 'the decision must be written with _rbac false');

	}//end testTheDecisionIsWrittenOnTheSystemPath()

	/**
	 * The arguments of an ObjectService call, by parameter name.
	 *
	 * @param string $method The ObjectService method.
	 * @param array<int, mixed> $args The arguments the double received.
	 *
	 * @return array<string, mixed>
	 */
	private function namedArguments(string $method, array $args): array {
		$named = [];
		foreach (LegacyObjectArgs::parameters(ObjectService::class, $method) as $index => $parameter) {
			$named[$parameter->getName()] = ($args[$index] ?? ($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null));
		}

		return $named;
	}//end namedArguments()

	/**
	 * The admin bypass asks about the acting user, not about a fixed account.
	 *
	 * @return void
	 */
	public function testTheAdminBypassAsksAboutTheActingUser(): void {
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturnCallback(
			static fn (string $uid): bool => ($uid === 'admin')
		);
		$this->objectService->method('find')->willReturn($this->agent(['tools' => [], 'isPrivate' => true], 'carol'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->toolCatalog('agent-1')->getStatus());
	}//end testTheAdminBypassAsksAboutTheActingUser()

	/**
	 * The agent lookup keeps OpenRegister's RBAC and tenant scope on.
	 *
	 * @return void
	 */
	public function testTheAgentLookupKeepsTheScopeOn(): void {
		$seen = [];
		$this->objectService->method('find')->willReturnCallback(
			function (...$args) use (&$seen): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$seen[] = $this->namedArguments('find', $args);
				return $this->agent(['tools' => []], 'alice');
			}
		);
		$this->toolRegistry->method('listTools')->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller()->toolCatalog('agent-1')->getStatus());

		$this->assertSame('agent-1', $seen[0]['id']);
		$this->assertTrue($seen[0]['_rbac']);
		$this->assertTrue($seen[0]['_multitenancy']);
	}//end testTheAgentLookupKeepsTheScopeOn()

	/**
	 * A grant write keeps OpenRegister's RBAC and tenant scope on.
	 *
	 * @return void
	 */
	public function testTheGrantWriteKeepsTheScopeOn(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn(['a.b']);
		$seen = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$seen): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$seen[] = $this->namedArguments('saveObject', $args);
				return new ObjectEntity();
			}
		);

		$this->assertSame(Http::STATUS_OK, $this->controller()->updateToolGrants('agent-1')->getStatus());

		$this->assertTrue($seen[0]['_rbac']);
		$this->assertTrue($seen[0]['_multitenancy']);
	}//end testTheGrantWriteKeepsTheScopeOn()

	/**
	 * A non-owner gets the same 404 for an invalid decision, and no request is looked up.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testTheOwnerCheckComesBeforeTheDecisionAndTheRequestLookup(): void {
		$looked = [];
		$this->objectService->method('find')->willReturnCallback(
			function (...$args) use (&$looked): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'find', args: $args);
				$looked[] = (string)$args[0];
				return $this->agent(['tools' => [], 'agentId' => 'agent-1'], 'carol');
			}
		);

		foreach (['nonsense', 'granted'] as $decision) {
			$params = ['decision' => $decision];
			$request = $this->createMock(IRequest::class);
			$request->method('getParam')->willReturnCallback(
				static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default)
			);
			$this->request = $request;

			$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->resolveToolAccessRequest('agent-1', 'req-1')->getStatus());
		}

		$this->assertSame(['agent-1', 'agent-1'], $looked);
	}//end testTheOwnerCheckComesBeforeTheDecisionAndTheRequestLookup()

	/**
	 * The agent is the one in the path: an `agentId` in the request body changes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/tool-discovery-and-access-requests/specs/tool-discovery-and-access-requests/spec.md#requirement-only-the-agents-owner-must-be-able-to-grant-a-request
	 */
	public function testTheAgentIsTheOneInThePath(): void {
		$this->objectService->method('find')->willReturnCallback(
			fn (...$args): ?ObjectEntity => match ((string)$args[0]) {
				'agent-1' => $this->agent(['tools' => []], 'carol'),
				'agent-own' => $this->agent(['tools' => []], 'alice'),
				'req-1' => $this->agent(['agentId' => 'agent-1', 'toolId' => 'hermiq.sendMail', 'status' => 'pending'], 'carol'),
				default => null,
			}
		);
		$params = ['decision' => 'granted', 'toolId' => 'hermiq.sendMail', 'agentId' => 'agent-own'];
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => ($params[$key] ?? $default)
		);
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->resolveToolAccessRequest('agent-1', 'req-1')->getStatus());
	}//end testTheAgentIsTheOneInThePath()

	/**
	 * An empty session uid cannot change the grants of an agent whose stored owner is empty too.
	 *
	 * @return void
	 */
	public function testUpdateToolGrantsRefusesAnEmptyUidOnAnUnownedAgent(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], ''));
		$this->request->method('getParam')->willReturn(['a.b']);
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->updateToolGrants('agent-1')->getStatus());
	}//end testUpdateToolGrantsRefusesAnEmptyUidOnAnUnownedAgent()

	/**
	 * What reaches the save is the grant list the schema declares, whatever the body held.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-the-written-shape-is-the-one-the-schema-declares
	 */
	public function testAStructuredBodyReachesTheSaveAsGrantStrings(): void {
		$this->objectService->method('find')->willReturn($this->agent(['tools' => []], 'alice'));
		$this->request->method('getParam')->with('grants')->willReturn(['hermiq' => ['file' => ['list' => 'hermiq.listFiles']], 'x' => 7]);
		$saved = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved): ObjectEntity {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$saved[] = $args[0];
				return new ObjectEntity();
			}
		);

		$this->controller()->updateToolGrants('agent-1');

		$this->assertSame(['hermiq.listFiles'], $saved[0]['tools']);
	}//end testAStructuredBodyReachesTheSaveAsGrantStrings()
}//end class
