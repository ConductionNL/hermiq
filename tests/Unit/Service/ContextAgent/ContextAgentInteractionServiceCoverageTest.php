<?php

/**
 * ContextAgentInteractionService edge paths: an empty message, a failing engine
 * turn, a vanished approval, malformed tool lists and a failing audit write.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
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
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\TaskProcessing\Exception\ProcessingException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\ContextAgentInteractionService::class)]
#[UsesClass(\OCA\Hermiq\Service\ContextAgent\ConfirmationActor::class)]
#[UsesClass(\OCA\Hermiq\Service\TenantKillSwitch::class)]
#[UsesClass(\OCA\Hermiq\Service\Engine\EngineTurnRequest::class)]
final class ContextAgentInteractionServiceCoverageTest extends TestCase {

	private Engine&MockObject $engine;

	private ApprovalService&MockObject $approvals;

	private ApprovalInbox&MockObject $inbox;

	private AuditTrailMapper&MockObject $audit;

	private LoggerInterface&MockObject $logger;

	/**
	 * Warnings logged so far.
	 *
	 * @var list<string>
	 */
	private array $warnings = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->engine = $this->createMock(Engine::class);
		$this->approvals = $this->createMock(ApprovalService::class);
		$this->inbox = $this->createMock(ApprovalInbox::class);
		$this->audit = $this->createMock(AuditTrailMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('warning')->willReturnCallback(
			function (string $message): void {
				$this->warnings[] = $message;
			}
		);
	}//end setUp()

	/**
	 * The service serving the given agent.
	 *
	 * @param mixed $tools The agent's `tools` field.
	 *
	 * @return ContextAgentInteractionService
	 */
	private function service(mixed $tools=[]): ContextAgentInteractionService {
		$agent = new ObjectEntity();
		$agent->setUuid('agent-1');
		$agent->setOrganisation('org-1');
		$agent->setObject(['name' => 'Agent', 'active' => true, 'tools' => $tools]);
		$conversation = new ObjectEntity();
		$conversation->setUuid('conv-1');
		$conversation->setObject(['userId' => 'alice', 'agentId' => 'agent-1']);

		$objects = $this->createMock(ObjectService::class);
		$objects->method('setRegister')->willReturnSelf();
		$objects->method('setSchema')->willReturnSelf();
		$objects->method('find')->willReturnCallback(static fn (int|string $id): ?ObjectEntity => ($id === 'agent-1') ? $agent : null);
		$objects->method('saveObject')->willReturn($conversation);

		$controls = $this->createMock(ObjectService::class);
		$controls->method('setRegister')->willReturnSelf();
		$controls->method('setSchema')->willReturnSelf();
		$controls->method('findAll')->willReturn([]);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('agent-1');
		$redaction = $this->createMock(RedactionService::class);
		$redaction->method('redact')->willReturnArgument(0);

		return new ContextAgentInteractionService(
			$objects,
			$this->engine,
			$this->approvals,
			new TenantKillSwitch($controls, new NullLogger()),
			$this->audit,
			$redaction,
			$appConfig,
			$this->logger,
			$this->createMock(AgentVersionService::class),
			$this->createMock(AgentAccessService::class),
			$this->inbox
		);
	}//end service()

	/**
	 * A blank message is refused before anything runs.
	 *
	 * @return void
	 */
	public function testABlankMessageIsRefused(): void {
		$this->engine->expects($this->never())->method('processMessage');
		$this->expectException(ProcessingException::class);
		$this->expectExceptionMessage('non-empty message');

		$this->service()->interact('alice', "  \n", null, '');
	}//end testABlankMessageIsRefused()

	/**
	 * A failing engine turn is audited as an error, logged and surfaced as a processing failure.
	 *
	 * @return void
	 */
	public function testAFailingTurnIsAuditedAndSurfaced(): void {
		$this->engine->method('processMessage')->willThrowException(new RuntimeException('model down'));
		$statuses = [];
		$this->audit->method('recordObjectEvent')->willReturnCallback(
			static function ($event) use (&$statuses): AuditTrail {
				$statuses[] = $event->context['status'];
				return new AuditTrail();
			}
		);

		try {
			$this->service()->interact('alice', 'hoi', null, '');
			$this->fail('The turn should fail.');
		} catch (ProcessingException $e) {
			$this->assertSame('Hermiq ContextAgent turn failed: model down', $e->getMessage());
			$this->assertInstanceOf(RuntimeException::class, $e->getPrevious());
		}

		$this->assertSame(['error'], $statuses);
		$this->assertSame(['[ContextAgentInteractionService] Engine turn failed'], $this->warnings);
	}//end testAFailingTurnIsAuditedAndSurfaced()

	/**
	 * A pending approval that can no longer be loaded is no pending approval; a tool field
	 * that is not a list offers none, and a failing audit write is only logged.
	 *
	 * @return void
	 */
	public function testAVanishedApprovalAndAMalformedToolList(): void {
		$this->engine->method('processMessage')->willReturn(['message' => 'klaar']);
		$this->inbox->method('listPendingForReviewer')->willReturn([['id' => 'appr-1', 'agentId' => 'agent-1']]);
		$this->approvals->expects($this->once())->method('loadApproval')->with('appr-1')->willReturn(null);
		$this->approvals->expects($this->never())->method('approve');
		$summaries = [];
		$this->audit->method('recordObjectEvent')->willReturnCallback(
			static function ($event) use (&$summaries): AuditTrail {
				$summaries[] = $event->context['summary'];
				throw new RuntimeException('db gone');
			}
		);

		$result = $this->service(tools: 'not-a-list')->interact('alice', 'ja', 1, '');

		$this->assertSame(['confirmation:no-pending'], $summaries);

		$this->assertSame('klaar', $result['output']);
		$this->assertSame([], json_decode($result['actions'], true)['toolAllowlist']);
		$this->assertSame(['[ContextAgentInteractionService] Could not write interaction audit'], $this->warnings);
	}//end testAVanishedApprovalAndAMalformedToolList()

	/**
	 * A tool list that cannot be encoded answers an empty actions object.
	 *
	 * @return void
	 */
	public function testAnUnencodableToolListAnswersEmptyActions(): void {
		$this->engine->method('processMessage')->willReturn(['message' => 'klaar']);
		$this->audit->method('recordObjectEvent')->willReturn(new AuditTrail());

		$result = $this->service(tools: ["\xB1"])->interact('alice', 'hoi', null, '');

		$this->assertSame('{}', $result['actions']);
	}//end testAnUnencodableToolListAnswersEmptyActions()
}//end class
