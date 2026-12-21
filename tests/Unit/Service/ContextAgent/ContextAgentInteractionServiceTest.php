<?php

/**
 * Unit tests for ContextAgentInteractionService (contextagent-provider).
 *
 * Covers the governed single-turn interaction: user-context guard, kill-switch gate
 * (engine never runs), conversation create/reuse via conversation_token, the
 * confirmation→approval-gate mapping (approve on 1, deny on 0, no-op without a match),
 * the actions↔tool-allowlist disclosure, and the happy-path output shape.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\ContextAgent
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\ContextAgent;

use OCA\Hermiq\Service\AgentAccessService;
use OCA\Hermiq\Service\AgentVersionService;
use OCA\Hermiq\Service\Approval\ApprovalInbox;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\ContextAgentInteractionService;
use OCA\Hermiq\Service\Engine\Engine;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\TenantKillSwitch;
use OCA\OpenRegister\Db\AuditTrail;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\TaskProcessing\Exception\ProcessingException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\Hermiq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for ContextAgentInteractionService.
 *
 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-1
 */
class ContextAgentInteractionServiceTest extends TestCase {
	/**
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objectService;

	/**
	 * @var Engine&MockObject
	 */
	private Engine&MockObject $engine;

	/**
	 * @var ApprovalService&MockObject
	 */
	private ApprovalService&MockObject $approvalService;

	/**
	 * @var ApprovalInbox&MockObject
	 */
	private ApprovalInbox&MockObject $approvalInbox;

	/**
	 * The ObjectService mock the kill-switch reads TenantControl objects from.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $killSwitchControls;

	/**
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * @var AgentAccessService&MockObject
	 */
	private AgentAccessService&MockObject $agentAccess;

	/**
	 * Set up fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectService::class);
		$this->engine = $this->createMock(Engine::class);
		$this->approvalService = $this->createMock(ApprovalService::class);
		$this->approvalInbox = $this->createMock(ApprovalInbox::class);
		$this->killSwitchControls = $this->createMock(ObjectService::class);
		$this->killSwitchControls->method('setRegister')->willReturnSelf();
		$this->killSwitchControls->method('setSchema')->willReturnSelf();
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->agentAccess = $this->createMock(AgentAccessService::class);

		// ObjectService fluent setters return self by default on a mock only if wired.
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
	}//end setUp()

	/**
	 * Build the service under test.
	 *
	 * @param AuditTrailMapper|null $audit The audit mapper, or a silent mock.
	 *
	 * @return ContextAgentInteractionService
	 */
	private function service(?AuditTrailMapper $audit = null): ContextAgentInteractionService {
		$audit ??= $this->createMock(AuditTrailMapper::class);

		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnArgument(0);

		$agentVersionService = $this->createMock(AgentVersionService::class);
		$agentVersionService->method('currentVersionId')->willReturn('version-1');

		return new ContextAgentInteractionService(
			$this->objectService,
			$this->engine,
			$this->approvalService,
			new TenantKillSwitch($this->killSwitchControls, new NullLogger()),
			$audit,
			$redaction,
			$this->appConfig,
			new NullLogger(),
			$agentVersionService,
			$this->agentAccess,
			$this->approvalInbox
		);
	}//end service()

	/**
	 * Build an agent ObjectEntity with the given uuid/org/tools.
	 *
	 * @param string $uuid The agent uuid.
	 * @param string $org The organisation.
	 * @param array $tools The tool allowlist.
	 *
	 * @return ObjectEntity
	 */
	private function agent(string $uuid, string $org = 'org-1', array $tools = []): ObjectEntity {
		$agent = new ObjectEntity();
		$agent->setUuid($uuid);
		$agent->setOrganisation($org);
		$agent->setObject(['name' => 'Agent', 'active' => true, 'tools' => $tools]);
		return $agent;
	}//end agent()

	/**
	 * Build a conversation ObjectEntity owned by the given user.
	 *
	 * @param string $uuid The conversation uuid.
	 * @param string $userId The owner.
	 *
	 * @return ObjectEntity
	 */
	private function conversation(string $uuid, string $userId): ObjectEntity {
		$conversation = new ObjectEntity();
		$conversation->setUuid($uuid);
		$conversation->setObject(['userId' => $userId, 'agentId' => 'agent-1']);
		return $conversation;
	}//end conversation()

	/**
	 * Point resolveAgent() at a configured agent (found via find()).
	 *
	 * @param ObjectEntity $agent The agent to return.
	 *
	 * @return void
	 */
	private function withConfiguredAgent(ObjectEntity $agent): void {
		$this->appConfig->method('getValueString')->willReturn((string)$agent->getUuid());
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id) use ($agent): ?ObjectEntity {
				if ($id === $agent->getUuid()) {
					return $agent;
				}
				return null;
			}
		);
	}//end withConfiguredAgent()

	/**
	 * A null user context is a processing error.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testNullUserThrows(): void {
		$this->expectException(ProcessingException::class);
		$this->service()->interact(null, 'hi', null, '');
	}//end testNullUserThrows()

	/**
	 * An engaged kill-switch halts the interaction and never runs the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testKillSwitchHaltsBeforeEngine(): void {
		$this->withConfiguredAgent($this->agent('agent-1', 'org-engaged'));
		$control = new ObjectEntity();
		$control->setOrganisation('org-engaged');
		$control->setObject(['engaged' => true]);
		$this->killSwitchControls->method('findAll')->willReturn([$control]);
		$this->engine->expects($this->never())->method('processMessage');

		$this->expectException(ProcessingException::class);
		$this->service()->interact('alice', 'hi', null, '');
	}//end testKillSwitchHaltsBeforeEngine()

	/**
	 * A run the kill-switch halts is still audited, as skipped, against the agent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testAKillSwitchHaltIsAuditedAsSkipped(): void {
		$this->withConfiguredAgent($this->agent('agent-1', 'org-engaged'));
		$control = new ObjectEntity();
		$control->setOrganisation('org-engaged');
		$control->setObject(['engaged' => true]);
		$this->killSwitchControls->method('findAll')->willReturn([$control]);

		$audited = [];
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event) use (&$audited): AuditTrail {
				$audited[] = $event->context;
				return new AuditTrail();
			}
		);

		try {
			$this->service($audit)->interact('alice', 'hi', null, '');
			$this->fail('An engaged kill-switch must halt the interaction.');
		} catch (ProcessingException $e) {
			$this->assertCount(1, $audited);
			$this->assertSame('skipped_killswitch', $audited[0]['status']);
			$this->assertSame('agent-1', $audited[0]['agentId']);
		}
	}//end testAKillSwitchHaltIsAuditedAsSkipped()

	/**
	 * A first turn (empty token) creates a conversation and returns its uuid + the
	 * agent's tool allowlist in actions.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testFirstTurnCreatesConversationAndReturnsShape(): void {
		$this->withConfiguredAgent($this->agent('agent-1', 'org-1', ['openregister.searchObjects']));
		$this->killSwitchControls->method('findAll')->willReturn([]);

		$created = $this->conversation('conv-new', 'alice');
		$this->objectService->expects($this->once())->method('saveObject')->willReturn($created);

		$this->engine->method('processMessage')->willReturn(['message' => 'hello back', 'usage' => []]);

		$result = $this->service()->interact('alice', 'hi', null, '');

		$this->assertSame('hello back', $result['output']);
		$this->assertSame('conv-new', $result['conversation_token']);
		$actions = json_decode($result['actions'], true);
		$this->assertContains('openregister.searchObjects', $actions['toolAllowlist']);
	}//end testFirstTurnCreatesConversationAndReturnsShape()

	/**
	 * agent-versioning: the interaction's audit entry pins the serving agent's
	 * current version, resolved for the SAME agent id resolveAgent() picked.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/agent-versioning/specs/agent-versioning/spec.md#requirement-a-runs-audit-entry-pins-the-exact-agent-version-that-executed-it
	 */
	public function testAgentVersionIsPinnedOnInteractionAudit(): void {
		$this->withConfiguredAgent($this->agent('agent-1', 'org-1'));
		$this->killSwitchControls->method('findAll')->willReturn([]);

		$created = $this->conversation('conv-new', 'alice');
		$this->objectService->method('saveObject')->willReturn($created);
		$this->engine->method('processMessage')->willReturn(['message' => 'hello back', 'usage' => []]);

		$auditCalls = [];
		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event) use (&$auditCalls): AuditTrail {
				$auditCalls[] = $event->context;
				$entry = new AuditTrail();
				$entry->setAction($event->action);
				$entry->setChanged($event->context);
				return $entry;
			}
		);

		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnArgument(0);

		$agentVersionService = $this->createMock(AgentVersionService::class);
		$agentVersionService->method('currentVersionId')->with('agent-1')->willReturn('version-uuid-1');

		$service = new ContextAgentInteractionService(
			$this->objectService,
			$this->engine,
			$this->approvalService,
			new TenantKillSwitch($this->killSwitchControls, new NullLogger()),
			$audit,
			$redaction,
			$this->appConfig,
			new NullLogger(),
			$agentVersionService,
			$this->agentAccess,
			$this->approvalInbox
		);

		$service->interact('alice', 'hi', null, '');

		$this->assertNotEmpty($auditCalls);
		$this->assertSame('version-uuid-1', $auditCalls[0]['agentVersion']);
	}//end testAgentVersionIsPinnedOnInteractionAudit()

	/**
	 * A resolvable, user-owned conversation_token is reused (no new conversation).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testExistingTokenIsReused(): void {
		$agent = $this->agent('agent-1');
		$existing = $this->conversation('conv-1', 'alice');

		$this->appConfig->method('getValueString')->willReturn('agent-1');
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id) use ($agent, $existing): ?ObjectEntity {
				if ($id === 'agent-1') {
					return $agent;
				}
				if ($id === 'conv-1') {
					return $existing;
				}
				return null;
			}
		);
		$this->killSwitchControls->method('findAll')->willReturn([]);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->engine->method('processMessage')->willReturn(['message' => 'reply']);

		$result = $this->service()->interact('alice', 'continue', null, 'conv-1');

		$this->assertSame('conv-1', $result['conversation_token']);
	}//end testExistingTokenIsReused()

	/**
	 * Nextcloud Assistant's first turn sends `{}` as the token, and a stale token makes
	 * OpenRegister's find() throw. Both start a fresh conversation instead of failing the
	 * task with "Object not found in magic table" (seen live on :8099, task 17).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-6-2
	 */
	public function testAnEmptyObjectOrUnknownTokenStartsAConversation(): void {
		$agent = $this->agent('agent-1');
		$this->appConfig->method('getValueString')->willReturn('agent-1');
		$this->objectService->method('find')->willReturnCallback(
			function (int|string $id) use ($agent): ObjectEntity {
				if ($id === 'agent-1') {
					return $agent;
				}
				throw new \OCP\AppFramework\Db\DoesNotExistException('Object not found in magic table');
			}
		);
		$this->killSwitchControls->method('findAll')->willReturn([]);
		$this->objectService->expects($this->exactly(2))->method('saveObject')->willReturn($this->conversation('conv-new', 'alice'));
		$this->engine->method('processMessage')->willReturn(['message' => 'hello']);

		$this->assertSame('conv-new', $this->service()->interact('alice', 'hi', null, '{}')['conversation_token']);
		$this->assertSame('conv-new', $this->service()->interact('alice', 'hi', null, 'gone-uuid')['conversation_token']);
	}//end testAnEmptyObjectOrUnknownTokenStartsAConversation()

	/**
	 * confirmation=1 approves the user's matching pending Approval.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testConfirmationApprovesPendingApproval(): void {
		$this->withConfiguredAgent($this->agent('agent-1'));
		$this->killSwitchControls->method('findAll')->willReturn([]);
		$this->objectService->method('saveObject')->willReturn($this->conversation('conv-x', 'alice'));
		$this->engine->method('processMessage')->willReturn(['message' => 'ok']);

		$approval = new ObjectEntity();
		$approval->setUuid('appr-1');
		// Another agent's pending approval comes first and must not be decided.
		$this->approvalInbox->method('listPendingForReviewer')->with('alice')->willReturn(
			[['id' => 'appr-0', 'agentId' => 'agent-other'], ['id' => 'appr-1', 'agentId' => 'agent-1']]
		);
		$this->approvalService->method('loadApproval')->with('appr-1')->willReturn($approval);
		$this->approvalService->expects($this->once())->method('approve')->with($approval, 'alice');
		$this->approvalService->expects($this->never())->method('deny');

		$this->service()->interact('alice', 'go', 1, '');
	}//end testConfirmationApprovesPendingApproval()

	/**
	 * confirmation=0 denies the user's matching pending Approval.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testConfirmationDeniesPendingApproval(): void {
		$this->withConfiguredAgent($this->agent('agent-1'));
		$this->killSwitchControls->method('findAll')->willReturn([]);
		$this->objectService->method('saveObject')->willReturn($this->conversation('conv-x', 'alice'));
		$this->engine->method('processMessage')->willReturn(['message' => 'ok']);

		$approval = new ObjectEntity();
		$approval->setUuid('appr-1');
		$this->approvalInbox->method('listPendingForReviewer')->willReturn(
			[['id' => 'appr-1', 'agentId' => 'agent-1']]
		);
		$this->approvalService->method('loadApproval')->willReturn($approval);
		$this->approvalService->expects($this->once())->method('deny')->with($approval, 'alice', $this->anything());
		$this->approvalService->expects($this->never())->method('approve');

		$this->service()->interact('alice', 'no', 0, '');
	}//end testConfirmationDeniesPendingApproval()

	/**
	 * confirmation with no matching pending approval is a no-op (no approve/deny).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testConfirmationNoPendingIsNoop(): void {
		$this->withConfiguredAgent($this->agent('agent-1'));
		$this->killSwitchControls->method('findAll')->willReturn([]);
		$this->objectService->method('saveObject')->willReturn($this->conversation('conv-x', 'alice'));
		$this->engine->method('processMessage')->willReturn(['message' => 'ok']);
		$this->approvalInbox->method('listPendingForReviewer')->willReturn([]);
		$this->approvalService->expects($this->never())->method('approve');
		$this->approvalService->expects($this->never())->method('deny');

		$result = $this->service()->interact('alice', 'hi', 1, '');
		$this->assertSame('ok', $result['output']);
	}//end testConfirmationNoPendingIsNoop()

	/**
	 * No available agent is a processing error.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-contextagent-provider/tasks.md#task-2-2
	 */
	public function testNoAgentThrows(): void {
		$this->appConfig->method('getValueString')->willReturn('');
		$this->objectService->method('findAll')->willReturn([]);

		$this->expectException(ProcessingException::class);
		$this->service()->interact('alice', 'hi', null, '');
	}//end testNoAgentThrows()

	/**
	 * A user who is not an admin gets their first-turn session (hermiq#1088).
	 *
	 * The Session schema lists no `create`, on purpose (hermiq#319,
	 * PrivateSchemaReadRulesTest::testWriteActionsStayOmitted), so the default
	 * `_rbac: true` save refuses every non-admin, and refuses everyone when the
	 * task runs in the background without a user session. The service is the
	 * guard: the task has a user, and the agent is the one an administrator named
	 * for every user (`contextagent_agent`, design.md). So the session is saved
	 * with `_rbac: false`, and it is always the task user's.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/contextagent-provider/spec.md#requirement-an-interaction-runs-one-governed-turn-and-returns-the-contextagent-shape
	 */
	public function testANonAdminsFirstTurnSessionIsSavedForThemPastTheObjectApiCreateCheck(): void {
		$this->withConfiguredAgent($this->agent('agent-1'));
		$this->killSwitchControls->method('findAll')->willReturn([]);

		$args = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$args): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$args = $passed;
				return $this->conversation('conv-new', 'bob');
			}
		);
		$this->engine->method('processMessage')->willReturn(['message' => 'hello back']);

		$result = $this->service()->interact('bob', 'hi', null, '');

		$this->assertSame('conv-new', $result['conversation_token']);
		$this->assertSame('bob', $args[0]['userId'], 'The session belongs to the task user.');
		$this->assertSame('agent-1', $args[0]['agentId']);
		$this->assertSame('agentsession', $args[3]);
		$this->assertFalse($args[5], 'The create must not depend on an object-API create grant the schema does not give (_rbac).');
		$this->assertTrue($args[6] ?? true, 'Multitenancy stays on.');
	}//end testANonAdminsFirstTurnSessionIsSavedForThemPastTheObjectApiCreateCheck()

	/**
	 * Without a configured agent, a fallback agent the task user may not use is
	 * never bound to their session (REQ-AGSHARE-002).
	 *
	 * The fallback list used to rely on the caller's read rule, but a background
	 * task has no user session to apply it to. AgentAccessService decides instead,
	 * and a user with no usable agent gets a clear ProcessingException.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-group-sharing-is-enforced-wherever-an-agent-is-read-or-run-req-agshare-002
	 */
	public function testAFallbackAgentTheUserMayNotUseIsNeverBound(): void {
		$this->appConfig->method('getValueString')->willReturn('');
		$this->objectService->method('findAll')->willReturn([$this->agent('private-of-carol')]);
		$this->agentAccess->method('canUserAccessAgent')->willReturn(false);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->engine->expects($this->never())->method('processMessage');

		$this->expectException(ProcessingException::class);
		$this->service()->interact('bob', 'hi', null, '');
	}//end testAFallbackAgentTheUserMayNotUseIsNeverBound()

	/**
	 * The fallback takes the first active agent the task user may use.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-group-sharing-is-enforced-wherever-an-agent-is-read-or-run-req-agshare-002
	 */
	public function testTheFallbackTakesTheFirstAgentTheUserMayUse(): void {
		$this->appConfig->method('getValueString')->willReturn('');
		// Without a configured agent there is no read that skips the read rule.
		$this->objectService->expects($this->never())->method('find');
		$this->objectService->method('findAll')->willReturn([$this->agent('private-of-carol'), $this->agent('shared-1')]);
		$this->agentAccess->method('canUserAccessAgent')->willReturnCallback(
			static fn (ObjectEntity $agent, string $userId): bool => $agent->getUuid() === 'shared-1' && $userId === 'bob'
		);
		$this->killSwitchControls->method('findAll')->willReturn([]);

		$args = null;
		$this->objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function (mixed ...$passed) use (&$args): ObjectEntity {
				$passed = LegacyObjectArgs::positional(method: 'saveObject', args: $passed);
				$args = $passed;
				return $this->conversation('conv-new', 'bob');
			}
		);
		$this->engine->method('processMessage')->willReturn(['message' => 'ok']);

		$this->service()->interact('bob', 'hi', null, '');

		$this->assertSame('shared-1', $args[0]['agentId']);
	}//end testTheFallbackTakesTheFirstAgentTheUserMayUse()
}//end class
