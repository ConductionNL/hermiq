<?php

/**
 * Unit tests for ApprovalService's approval lookups (a tool call and a tool
 * invocation only match their own rows), the reason a denial stores, the
 * audit context a decision writes and the skill-draft reconciliation on denial.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/human-approval-gate/spec.md#requirement-human-notified-via-talknotifications
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\Approval\ApprovalTaskBridge;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\RedactionService;
use OCA\Hermiq\Service\SkillConsolidationService;
use OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Hermiq\Service\ApprovalService::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\ApprovalTarget::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\ApprovalDecision::class)]
final class ApprovalServiceLookupAndAuditTest extends TestCase {

	/**
	 * What the register returns for every findAll().
	 *
	 * @var array<int, mixed>
	 */
	private array $found = [];

	/**
	 * Payloads handed to saveObject().
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * Audit events handed to the audit trail.
	 *
	 * @var list<ObjectAuditEvent>
	 */
	private array $events = [];

	/**
	 * The container the service resolves collaborators from.
	 *
	 * @var ContainerInterface
	 */
	private ContainerInterface $container;

	/**
	 * Build the service with a register that records what it saves and an audit trail that records its events.
	 *
	 * @return ApprovalService
	 */
	private function service(): ApprovalService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('findAll')->willReturnCallback(fn (): array => $this->found);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object): ObjectEntity {
				$this->saved[] = $object;
				return $this->entity(uuid: 'appr-new', data: $object);
			}
		);

		$audit = $this->createMock(AuditTrailMapper::class);
		$audit->method('recordObjectEvent')->willReturnCallback(
			function (ObjectAuditEvent $event): void {
				$this->events[] = $event;
			}
		);

		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnCallback(static fn (string $text): string => 'redacted:' . $text);
		$this->container = $this->createMock(ContainerInterface::class);

		$bridge = $this->createMock(ApprovalTaskBridge::class);
		$bridge->method('ensureTaskFor')->willReturn(null);

		return new ApprovalService(
			$objects,
			$this->createMock(IUserSession::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(DeliveryService::class),
			$audit,
			$redaction,
			$this->container,
			$this->createMock(LoggerInterface::class),
			$bridge,
		);
	}//end service()

	/**
	 * An entity.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setOwner('');
		$entity->setObject($data);
		return $entity;
	}//end entity()

	/**
	 * A pending toolcall row only matches its own correlation id and source type.
	 *
	 * @return void
	 */
	public function testAToolCallLookupOnlyMatchesItsOwnCorrelationIdAndSourceType(): void {
		$this->found = [
			$this->entity(uuid: 'other-id', data: ['status' => 'pending', 'sourceType' => 'toolcall', 'correlationId' => 'zzz']),
			$this->entity(uuid: 'other-type', data: ['status' => 'pending', 'sourceType' => 'tool', 'correlationId' => 'c1']),
		];
		$this->assertNull($this->service()->findPendingApprovalForToolCall(correlationId: 'c1'));

		$own = $this->entity(uuid: 'own', data: ['status' => 'pending', 'sourceType' => 'toolcall', 'correlationId' => 'c1']);
		$this->found[] = $own;
		$this->assertSame($own, $this->service()->findPendingApprovalForToolCall(correlationId: 'c1'));
	}//end testAToolCallLookupOnlyMatchesItsOwnCorrelationIdAndSourceType()

	/**
	 * A pending tool-invocation row only matches its own agent, tool and source type.
	 *
	 * @return void
	 */
	public function testAToolInvocationLookupOnlyMatchesItsOwnAgentToolAndSourceType(): void {
		$this->found = [
			$this->entity(uuid: 'other-agent', data: ['status' => 'pending', 'sourceType' => 'tool', 'agentId' => 'a2', 'toolId' => 't1']),
			$this->entity(uuid: 'other-tool', data: ['status' => 'pending', 'sourceType' => 'tool', 'agentId' => 'a1', 'toolId' => 't2']),
			$this->entity(uuid: 'other-type', data: ['status' => 'pending', 'sourceType' => 'toolcall', 'agentId' => 'a1', 'toolId' => 't1']),
		];

		$created = $this->service()->ensurePendingApprovalForToolInvocation(agentId: 'a1', toolId: 't1', arguments: []);

		$this->assertSame('appr-new', $created->getUuid());
		$this->assertCount(1, $this->saved);
	}//end testAToolInvocationLookupOnlyMatchesItsOwnAgentToolAndSourceType()

	/**
	 * A denial without a reason stores a null reason; one with a reason stores it, redacted in the audit trail only.
	 *
	 * @return void
	 */
	public function testADenialStoresTheReasonAndAuditsItRedacted(): void {
		$service = $this->service();
		$service->applyDenial(approval: $this->entity(uuid: 'a1', data: ['status' => 'pending']), deciderUid: 'bob', reason: '');
		$service->applyDenial(approval: $this->entity(uuid: 'a2', data: ['status' => 'pending']), deciderUid: 'bob', reason: 'too risky');

		$this->assertNull($this->saved[0]['reason']);
		$this->assertSame('too risky', $this->saved[1]['reason']);
		$this->assertSame('denied', $this->saved[1]['status']);
		$this->assertSame('deny', $this->events[0]->action);
		$this->assertSame('denied', $this->events[0]->context['status']);
		$this->assertArrayNotHasKey('reason', $this->events[0]->context);
		$this->assertSame('redacted:too risky', $this->events[1]->context['reason']);
	}//end testADenialStoresTheReasonAndAuditsItRedacted()

	/**
	 * Denying a skill-draft approval rejects the draft; denying any other kind leaves skills alone.
	 *
	 * @return void
	 */
	public function testDenyingASkillDraftApprovalRejectsTheDraftOnly(): void {
		$consolidation = $this->createMock(SkillConsolidationService::class);
		$consolidation->expects($this->once())->method('rejectDraftByDecision')->with('draft-1', 'bob', 'nope');

		$service = $this->service();
		$this->container->method('get')->willReturnMap([[SkillConsolidationService::class, $consolidation]]);

		$service->applyDenial(
			approval: $this->entity(uuid: 'a1', data: ['status' => 'pending', 'sourceType' => 'skill-draft', 'draftId' => 'draft-1']),
			deciderUid: 'bob',
			reason: 'nope'
		);
		$service->applyDenial(approval: $this->entity(uuid: 'a2', data: ['status' => 'pending', 'sourceType' => 'tool']), deciderUid: 'bob', reason: 'nope');
	}//end testDenyingASkillDraftApprovalRejectsTheDraftOnly()

	/**
	 * Approving writes an `approved` audit entry without a reason.
	 *
	 * @return void
	 */
	public function testAnApprovalIsAuditedAsApproved(): void {
		$this->container = $this->createMock(ContainerInterface::class);
		$service = $this->service();
		$this->container->method('get')->willThrowException(new \RuntimeException('absent'));

		$service->approve(
			approval: $this->entity(uuid: 'a1', data: ['status' => 'pending', 'sourceType' => 'tool']),
			deciderUid: 'bob'
		);

		$this->assertSame('approve', $this->events[0]->action);
		$this->assertSame('approved', $this->events[0]->context['status']);
		$this->assertArrayNotHasKey('reason', $this->events[0]->context);
	}//end testAnApprovalIsAuditedAsApproved()
}//end class
