<?php

/**
 * ApprovalService: the defensive branches of the gate (non-entity rows, failed
 * notices, empty contexts, missing schedules and owners, non-pending approvals).
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service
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

namespace OCA\Hermiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Hermiq\Service\Approval\ApprovalTaskBridge;
use OCA\Hermiq\Service\Approval\DraftRelease;
use OCA\Hermiq\Service\Approval\MirrorTaskCompletion;
use OCA\Hermiq\Service\ApprovalService;
use OCA\Hermiq\Service\DeliveryService;
use OCA\Hermiq\Service\RedactionService;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Hermiq\Service\ApprovalService::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\ApprovalTarget::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\ApprovalDecision::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\DraftRelease::class)]
#[UsesClass(\OCA\Hermiq\Service\Approval\QuestionAnswer::class)]
final class ApprovalServiceCoverageTest extends TestCase {

	/**
	 * What findAll() returns.
	 *
	 * @var array<int, mixed>
	 */
	private array $found = [];

	/**
	 * What find() returns.
	 *
	 * @var mixed
	 */
	private mixed $foundOne = null;

	/**
	 * The payloads saveObject() received.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * Mock ObjectService.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Mock DeliveryService.
	 *
	 * @var DeliveryService&MockObject
	 */
	private DeliveryService $delivery;

	/**
	 * Mock RedactionService.
	 *
	 * @var RedactionService&MockObject
	 */
	private RedactionService $redaction;

	/**
	 * Mock container.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface $container;

	/**
	 * Mock logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Mock group manager.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager $groupManager;

	/**
	 * Wire fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectService::class);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->method('findAll')->willReturnCallback(fn (): array => $this->found);
		$this->objectService->method('find')->willReturnCallback(fn (): mixed => $this->foundOne);
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object): ObjectEntity {
				$this->saved[] = $object;
				return $this->entity(uuid: 'appr-new', data: $object);
			}
		);
		$this->delivery = $this->createMock(DeliveryService::class);
		$this->redaction = $this->createMock(RedactionService::class);
		$this->redaction->method('redact')->willReturnArgument(0);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return ApprovalService
	 */
	private function service(): ApprovalService {
		$bridge = $this->createMock(ApprovalTaskBridge::class);
		$bridge->method('ensureTaskFor')->willReturn(null);

		return new ApprovalService(
			$this->objectService,
			$this->createMock(IUserSession::class),
			$this->createMock(IUserManager::class),
			$this->groupManager,
			$this->delivery,
			$this->createMock(AuditTrailMapper::class),
			$this->redaction,
			$this->container,
			$this->logger,
			$bridge,
		);
	}//end service()

	/**
	 * An entity.
	 *
	 * @param string               $uuid  The uuid.
	 * @param array<string, mixed> $data  The object data.
	 * @param string               $owner The owner.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data, string $owner = ''): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setOwner($owner);
		$entity->setObject($data);
		return $entity;
	}//end entity()

	/**
	 * A complete skill-draft payload.
	 *
	 * @return array<string, mixed>
	 */
	private static function skillDraftPayload(): array {
		return ['deepLink' => '/skills/1', 'scanVerdict' => 'clean', 'noEvalEvidence' => true, 'learningsSummary' => 'learned'];
	}//end skillDraftPayload()

	/**
	 * An existing pending skill-draft approval is returned; non-entity rows and other drafts are skipped.
	 *
	 * @return void
	 */
	public function testAPendingSkillDraftApprovalIsReturnedAsIs(): void {
		$pending = $this->entity(uuid: 'appr-1', data: ['draftId' => 'd1', 'status' => 'pending']);
		$this->found = ['junk', $this->entity(uuid: 'appr-0', data: ['draftId' => 'd2', 'status' => 'pending']), $pending];
		$this->delivery->expects($this->never())->method('deliverApprovalRequestForSkillDraft');

		$result = $this->service()->ensurePendingApprovalForSkillDraft(
			draft: $this->entity(uuid: 'd1', data: []),
			skill: $this->entity(uuid: 's1', data: []),
			draftPayload: self::skillDraftPayload()
		);

		$this->assertSame($pending, $result);
		$this->assertSame([], $this->saved);
	}//end testAPendingSkillDraftApprovalIsReturnedAsIs()

	/**
	 * An empty draft id never has a pending approval.
	 *
	 * @return void
	 */
	public function testAnEmptyDraftIdHasNoPendingApproval(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$this->assertNull($this->service()->findPendingApprovalForSkillDraft(draftId: ''));
	}//end testAnEmptyDraftIdHasNoPendingApproval()

	/**
	 * A failed skill-draft notice is logged and the approval still returned.
	 *
	 * @return void
	 */
	public function testAFailedSkillDraftNoticeIsLogged(): void {
		$this->delivery->method('deliverApprovalRequestForSkillDraft')->willThrowException(new RuntimeException('talk down'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not notify reviewer for skill-draft approval appr-new: talk down')
		);

		$result = $this->service()->ensurePendingApprovalForSkillDraft(
			draft: $this->entity(uuid: 'd1', data: ['skillId' => 's1']),
			skill: $this->entity(uuid: 's1', data: ['name' => 'Skill']),
			draftPayload: self::skillDraftPayload()
		);

		$this->assertSame('appr-new', $result->getUuid());
		$this->assertSame('skill-draft', $this->saved[0]['sourceType']);
		$this->assertSame('admin', $this->saved[0]['reviewer']);
	}//end testAFailedSkillDraftNoticeIsLogged()

	/**
	 * A workspace-run approval in an unknown status is not a pre-authorisation.
	 *
	 * @return void
	 */
	public function testARunPreAuthorisationInAnUnknownStatusIsIgnored(): void {
		$key = hash('sha256', 'workspace-run|agent-1|run-1');
		$this->found = [$this->entity(uuid: 'a', data: ['correlationId' => $key, 'sourceType' => 'workspace-run', 'status' => 'expired'])];

		$this->assertNull($this->service()->runPreAuthorisation(agentId: 'agent-1', runId: 'run-1'));
	}//end testARunPreAuthorisationInAnUnknownStatusIsIgnored()

	/**
	 * Arguments that cannot be JSON-encoded are stored as an empty object; non-entity rows are skipped.
	 *
	 * @return void
	 */
	public function testUnencodableToolCallArgumentsAreStoredEmpty(): void {
		$this->found = ['junk'];
		$this->service()->ensurePendingApprovalForToolCall(agentId: '', toolId: 't', arguments: ['q' => "\xB1"], correlationId: 'c1');

		$this->assertSame([], $this->saved[0]['toolArguments']);
		$this->assertSame('arguments: q', $this->saved[0]['prompt']);
	}//end testUnencodableToolCallArgumentsAreStoredEmpty()

	/**
	 * Redaction that breaks the JSON keeps the redacted text under `_redacted`.
	 *
	 * @return void
	 */
	public function testRedactionThatBreaksTheJsonIsKeptAsText(): void {
		$this->redaction = $this->createMock(RedactionService::class);
		$this->redaction->method('redact')->willReturn('[REDACTED');
		$this->service()->ensurePendingApprovalForToolCall(agentId: '', toolId: 't', arguments: ['q' => 'secret'], correlationId: 'c1');

		$this->assertSame(['_redacted' => '[REDACTED'], $this->saved[0]['toolArguments']);
	}//end testRedactionThatBreaksTheJsonIsKeptAsText()

	/**
	 * Non-entity rows are skipped when looking for a decided tool approval.
	 *
	 * @return void
	 */
	public function testDecidedToolInvocationSkipsNonEntities(): void {
		$approved = $this->entity(uuid: 'a', data: ['agentId' => 'ag', 'toolId' => 't', 'sourceType' => 'tool', 'status' => 'approved']);
		$this->found = ['junk', $approved];

		$this->assertSame($approved, $this->service()->findDecidedApprovalForToolInvocation(agentId: 'ag', toolId: 't'));
	}//end testDecidedToolInvocationSkipsNonEntities()

	/**
	 * listForAgent keeps only the agent's own entities.
	 *
	 * @return void
	 */
	public function testListForAgentSkipsNonEntitiesAndOtherAgents(): void {
		$mine = $this->entity(uuid: 'a', data: ['agentId' => 'ag']);
		$this->found = ['junk', $mine, $this->entity(uuid: 'b', data: ['agentId' => 'other'])];

		$this->assertSame([$mine], $this->service()->listForAgent(agentId: 'ag'));
	}//end testListForAgentSkipsNonEntitiesAndOtherAgents()

	/**
	 * Applying a decided approval reports its status and changes nothing.
	 *
	 * @return void
	 */
	public function testApplyingADecidedApprovalIsANoOp(): void {
		$this->objectService->expects($this->never())->method('saveObject');
		$result = $this->service()->applyApproval(approval: $this->entity(uuid: 'a', data: ['status' => 'denied']), deciderUid: 'bob');

		$this->assertSame(['status' => 'denied', 'ran' => false], $result);
	}//end testApplyingADecidedApprovalIsANoOp()

	/**
	 * A webhook approval with no usable context does not run and logs why.
	 *
	 * @return void
	 */
	public function testAWebhookApprovalWithoutContextDoesNotRun(): void {
		$this->container->expects($this->never())->method('get');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('no stored webhookContext'));

		$result = $this->service()->applyApproval(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'webhook', 'webhookContext' => 'broken']),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
		$this->assertSame('approved', $this->saved[0]['status']);
	}//end testAWebhookApprovalWithoutContextDoesNotRun()

	/**
	 * A flow approval with no usable context does not run and logs why.
	 *
	 * @return void
	 */
	public function testAFlowApprovalWithoutContextDoesNotRun(): void {
		$this->container->expects($this->never())->method('get');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('no stored flowContext'));

		$result = $this->service()->applyApproval(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'flow', 'flowContext' => 'broken']),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
	}//end testAFlowApprovalWithoutContextDoesNotRun()

	/**
	 * A schedule approval without a schedule id does not run.
	 *
	 * @return void
	 */
	public function testAScheduleApprovalWithoutAScheduleIdDoesNotRun(): void {
		$this->objectService->expects($this->never())->method('find');
		$this->container->expects($this->never())->method('get');

		$result = $this->service()->applyApproval(approval: $this->entity(uuid: 'a', data: ['status' => 'pending']), deciderUid: 'bob');

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
	}//end testAScheduleApprovalWithoutAScheduleIdDoesNotRun()

	/**
	 * A schedule approval whose schedule is gone does not run and logs why.
	 *
	 * @return void
	 */
	public function testAScheduleApprovalWithAMissingScheduleDoesNotRun(): void {
		$this->container->expects($this->never())->method('get');
		$this->logger->expects($this->once())->method('warning')->with('Hermiq approved schedule s1 could not be loaded to run.');

		$result = $this->service()->applyApproval(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'schedule', 'scheduleId' => 's1']),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
	}//end testAScheduleApprovalWithAMissingScheduleDoesNotRun()

	/**
	 * Denying a decided approval writes nothing.
	 *
	 * @return void
	 */
	public function testDenyingADecidedApprovalIsANoOp(): void {
		$this->objectService->expects($this->never())->method('saveObject');
		$this->service()->applyDenial(approval: $this->entity(uuid: 'a', data: ['status' => 'approved']), deciderUid: 'bob', reason: 'no');
	}//end testDenyingADecidedApprovalIsANoOp()

	/**
	 * When the mirror completion service cannot be resolved, approve() decides on its own path.
	 *
	 * @return void
	 */
	public function testApproveFallsBackWhenTheMirrorCompletionIsUnavailable(): void {
		$this->container->method('get')->willReturnCallback(
			static function (string $id): never {
				throw new RuntimeException('no ' . $id);
			}
		);
		$this->logger->expects($this->once())->method('info')->with(
			'Hermiq decides approvals on its own path: no ' . MirrorTaskCompletion::class
		);

		$result = $this->service()->approve(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'tool', 'taskUuid' => 'task-1']),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
		$this->assertSame('approved', $this->saved[0]['status']);
	}//end testApproveFallsBackWhenTheMirrorCompletionIsUnavailable()

	/**
	 * A tool draft of an agent without an owner notifies no one; a failed notice is logged.
	 *
	 * @return void
	 */
	public function testAFailedToolDraftNoticeIsLogged(): void {
		$this->delivery->expects($this->once())->method('deliverApprovalRequestForToolInvocation')
			->with($this->anything(), [])
			->willThrowException(new RuntimeException('mail down'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not notify the reviewer of draft appr-new: mail down')
		);

		$result = $this->service()->ensurePendingToolDraft(agentId: 'ag', toolId: 'hermiq.sendMail', arguments: ['body' => 'hi']);

		$this->assertSame('appr-new', $result->getUuid());
		$this->assertSame('', $this->saved[0]['reviewer']);
	}//end testAFailedToolDraftNoticeIsLogged()

	/**
	 * releaseDraft refuses an approval that is not a pending draft.
	 *
	 * @return void
	 */
	public function testReleasingANonDraftIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('This approval is not a draft waiting for review.');
		$this->service()->releaseDraft(approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'tool']), deciderUid: 'bob');
	}//end testReleasingANonDraftIsRefused()

	/**
	 * A released delivery draft without a schedule is recorded but not sent.
	 *
	 * @return void
	 */
	public function testAReleasedDeliveryDraftWithoutAScheduleIsNotSent(): void {
		$this->delivery->expects($this->never())->method('deliver');
		$draft = ['kind' => DraftRelease::KIND_DELIVERY, 'channel' => 'talk', 'output' => 'hi'];

		$result = $this->service()->releaseDraft(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'draft', 'draftPayload' => $draft]),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
		$this->assertSame('approved', $this->saved[0]['status']);
	}//end testAReleasedDeliveryDraftWithoutAScheduleIsNotSent()

	/**
	 * A released delivery draft whose schedule cannot be loaded is not sent and logged.
	 *
	 * @return void
	 */
	public function testAReleasedDeliveryDraftWithAMissingScheduleIsNotSent(): void {
		$this->delivery->expects($this->never())->method('deliver');
		$this->logger->expects($this->once())->method('warning')->with('Hermiq schedule s1 could not be loaded.');
		$draft = ['kind' => DraftRelease::KIND_DELIVERY, 'channel' => 'talk', 'output' => 'hi'];

		$result = $this->service()->releaseDraft(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'draft', 'scheduleId' => 's1', 'draftPayload' => $draft]),
			deciderUid: 'bob'
		);

		$this->assertFalse($result['ran']);
	}//end testAReleasedDeliveryDraftWithAMissingScheduleIsNotSent()

	/**
	 * A released tool draft whose owner does not exist is not run.
	 *
	 * @return void
	 */
	public function testAReleasedToolDraftWithoutAnOwnerIsNotRun(): void {
		$this->container->expects($this->never())->method('get');
		$this->logger->expects($this->once())->method('warning')->with('Hermiq could not send a released draft: its owner does not exist.');
		$draft = ['kind' => DraftRelease::KIND_TOOL, 'toolId' => 'hermiq.sendMail', 'arguments' => ['body' => 'hi'], 'editable' => ['body']];

		$result = $this->service()->releaseDraft(
			approval: $this->entity(uuid: 'a', data: ['status' => 'pending', 'sourceType' => 'draft', 'draftPayload' => $draft]),
			deciderUid: 'bob'
		);

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
	}//end testAReleasedToolDraftWithoutAnOwnerIsNotRun()

	/**
	 * A failed notice for a held delivery draft is logged and the approval returned.
	 *
	 * @return void
	 */
	public function testAFailedHeldDraftNoticeIsLogged(): void {
		$this->delivery->method('deliverApprovalRequest')->willThrowException(new RuntimeException('down'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not notify the reviewer of approval appr-new: down')
		);

		$result = $this->service()->ensurePendingDraft(
			schedule: $this->entity(uuid: 's1', data: ['agentId' => 'ag'], owner: 'alice'),
			channel: 'talk',
			output: 'hi'
		);

		$this->assertSame('appr-new', $result->getUuid());
		$this->assertSame('draft', $this->saved[0]['sourceType']);
		$this->assertSame('alice', $this->saved[0]['reviewer']);
	}//end testAFailedHeldDraftNoticeIsLogged()

	/**
	 * A schedule without a uuid has no open question, so a new one is raised.
	 *
	 * @return void
	 */
	public function testAScheduleWithoutAUuidAlwaysRaisesANewQuestion(): void {
		$schedule = new ObjectEntity();
		$schedule->setOwner('alice');
		$schedule->setObject(['prompt' => 'Do it']);
		$this->objectService->expects($this->never())->method('findAll');

		$result = $this->service()->ensurePendingQuestion(schedule: $schedule, question: ['text' => 'Which?', 'options' => []]);

		$this->assertSame('appr-new', $result->getUuid());
		$this->assertSame('question', $this->saved[0]['sourceType']);
		$this->assertSame('Do it', $this->saved[0]['prompt']);
	}//end testAScheduleWithoutAUuidAlwaysRaisesANewQuestion()

	/**
	 * Answering a question without a schedule records the answer but runs nothing.
	 *
	 * @return void
	 */
	public function testAnsweringAQuestionWithoutAScheduleRunsNothing(): void {
		$this->container->expects($this->never())->method('get');
		$approval = $this->entity(
			uuid: 'q1',
			data: ['status' => 'pending', 'sourceType' => 'question', 'draftPayload' => ['question' => ['text' => 'Which?', 'options' => []]]]
		);

		$result = $this->service()->answerQuestion(approval: $approval, deciderUid: 'bob', answer: 'This one');

		$this->assertSame(['status' => 'approved', 'ran' => false], $result);
		$this->assertCount(1, $this->saved);
		$this->assertSame('This one', $this->saved[0]['draftPayload']['answer']);
	}//end testAnsweringAQuestionWithoutAScheduleRunsNothing()
}//end class
