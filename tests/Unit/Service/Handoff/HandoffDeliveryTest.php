<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category  Test
 * @package   OCA\Hermiq\Tests\Unit\Service\Handoff
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 * @link      https://github.com/ConductionNL/hermiq
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/agent-handoffs/spec.md#requirement-a-finished-handoff-returns-its-result-as-a-new-turn-in-the-same-conversation-req-handoff-002
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Handoff;

use OCA\Hermiq\BackgroundJob\HandoffResultJob;
use OCA\Hermiq\Kernel\Contracts\MessageHistoryHandlerInterface;
use OCA\Hermiq\Service\Handoff\HandoffDelivery;
use OCA\Hermiq\Service\ScheduleService;
use OCA\Hermiq\Tests\Support\OwnerRunArgs;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A closed handoff comes back as one governed turn, or is kept when a gate holds the agent.
 */
#[CoversClass(\OCA\Hermiq\Service\Handoff\HandoffDelivery::class)]
#[CoversClass(\OCA\Hermiq\BackgroundJob\HandoffResultJob::class)]
#[UsesClass(\OCA\Hermiq\Service\Schedule\OwnerRunRequest::class)]
class HandoffDeliveryTest extends TestCase {

	/**
	 * Stored objects by uuid.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * OpenRegister's object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService&MockObject $objects;

	/**
	 * The governed run path and its gates.
	 *
	 * @var ScheduleService&MockObject
	 */
	private ScheduleService&MockObject $schedules;

	/**
	 * The conversation's message store.
	 *
	 * @var MessageHistoryHandlerInterface&MockObject
	 */
	private MessageHistoryHandlerInterface&MockObject $messages;

	/**
	 * The notification manager.
	 *
	 * @var INotificationManager&MockObject
	 */
	private INotificationManager&MockObject $notifications;

	/**
	 * The subjects of the notifications sent.
	 *
	 * @var array<int, array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	private array $sent = [];

	/**
	 * The service under test.
	 *
	 * @var HandoffDelivery
	 */
	private HandoffDelivery $delivery;

	/**
	 * Build the delivery over an in-memory store with a conversation of organisation org-1.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('find')->willReturnCallback(function (string $id): ?ObjectEntity {
			if ($id === 'deleted') {
				// OpenRegister throws for an object that was deleted.
				throw new DoesNotExistException('Object with identifier \'deleted\' not found in any magic table');
			}

			if (isset($this->store[$id]) === false) {
				return null;
			}

			$entity = $this->createMock(ObjectEntity::class);
			$entity->method('getObject')->willReturn($this->store[$id]);
			$entity->method('getOrganisation')->willReturn(($id === 'conv-1') ? 'org-1' : null);

			return $entity;
		});
		$this->store['conv-1'] = ['userId' => 'anne'];

		$this->schedules = $this->createMock(ScheduleService::class);
		$this->messages = $this->createMock(MessageHistoryHandlerInterface::class);

		$this->notifications = $this->createMock(INotificationManager::class);
		$this->notifications->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setObject')->willReturnSelf();
			$user = '';
			$notification->method('setUser')->willReturnCallback(function (string $uid) use (&$user, $notification) {
				$user = $uid;
				return $notification;
			});
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use (&$user, $notification) {
				$this->sent[] = [$user, $subject, $parameters];
				return $notification;
			});

			return $notification;
		});

		$this->delivery = new HandoffDelivery(
			objectService: $this->objects,
			schedules: $this->schedules,
			messages: $this->messages,
			notifications: $this->notifications,
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * A handoff in the given state.
	 *
	 * @param string               $status The status.
	 * @param array<string, mixed> $extra  Fields to override.
	 *
	 * @return array<string, mixed>
	 */
	private function handoff(string $status, array $extra = []): array {
		return $extra + [
			'kind'           => 'flow',
			'agentId'        => 'agent-1',
			'conversationId' => 'conv-1',
			'requestedBy'    => 'anne',
			'label'          => 'Vergunningcheck',
			'target'         => 'flow-vergunningcheck',
			'externalRef'    => 'run-42',
			'status'         => $status,
			'result'         => ['vergunningVereist' => true],
			'requestedAt'    => '2026-11-13T14:02:00+00:00',
			'deadline'       => '2026-11-14T14:02:00+00:00',
			'closedAt'       => '2026-11-13T15:10:00+00:00',
		];
	}//end handoff()

	/**
	 * A done handoff runs one governed turn as its owner in its conversation, with the result delimited, and notifies the owner.
	 *
	 * @return void
	 */
	public function testADoneHandoffRunsOneTurnAndNotifiesTheOwner(): void {
		$this->store['h-1'] = $this->handoff(status: 'done');
		$this->schedules->expects($this->once())->method('gateFor')->with('org-1', 'agent-1')->willReturn(null);
		$this->schedules->expects($this->once())->method('runAgentAsOwner')
			->with(OwnerRunArgs::matches(
				'anne',
				'agent-1',
				"Result of 'Vergunningcheck', started 14:02:\n" . HandoffDelivery::UNTRUSTED_BEGIN . "\n{\n    \"vergunningVereist\": true\n}\n" . HandoffDelivery::UNTRUSTED_END,
				'org-1',
				false,
				false,
				null,
				null,
				[],
				'conv-1'
			))
			->willReturn('Er is een vergunning nodig.');
		$this->messages->expects($this->never())->method('storeMessage');

		$this->assertSame('delivered', $this->delivery->deliver(handoffId: 'h-1'));
		$this->assertSame([['anne', 'handoff_result', ['name' => 'Vergunningcheck', 'sessionId' => 'conv-1']]], $this->sent);
	}//end testADoneHandoffRunsOneTurnAndNotifiesTheOwner()

	/**
	 * A failed handoff still comes back, worded as work that could not be carried out.
	 *
	 * @return void
	 */
	public function testAFailedHandoffSaysTheWorkCouldNotBeCarriedOut(): void {
		$failed = $this->handoff(status: 'failed', extra: ['result' => ['error' => 'Flow stopped']]);

		$prompt = $this->delivery->prompt(handoff: $failed);

		$this->assertStringStartsWith("'Vergunningcheck', started 14:02, could not be carried out:\n" . HandoffDelivery::UNTRUSTED_BEGIN, $prompt);
		$this->assertStringContainsString('"error": "Flow stopped"', $prompt);
		$this->assertStringEndsWith(HandoffDelivery::UNTRUSTED_END, $prompt);
	}//end testAFailedHandoffSaysTheWorkCouldNotBeCarriedOut()

	/**
	 * A switched-off agent, an engaged kill switch or a reached budget keeps the result and runs nothing.
	 *
	 * @return void
	 */
	#[DataProvider('gates')]
	public function testAGateKeepsTheResultAndRunsNoTurn(string $gate): void {
		$this->store['h-1'] = $this->handoff(status: 'done');
		$this->schedules->method('gateFor')->willReturn($gate);
		$this->schedules->expects($this->never())->method('runAgentAsOwner');
		$this->objects->expects($this->never())->method('saveObject');

		$this->assertSame($gate, $this->delivery->deliver(handoffId: 'h-1'));
		$this->assertSame([], $this->sent);
	}//end testAGateKeepsTheResultAndRunsNoTurn()

	/**
	 * The gates a scheduled run passes.
	 *
	 * @return array<string, array{string}>
	 */
	public static function gates(): array {
		return [
			'agent switched off' => ['skipped_agent_off'],
			'kill switch'        => ['skipped_killswitch'],
			'budget cap'         => ['skipped_budget'],
		];
	}//end gates()

	/**
	 * A turn that fails is reported, and nobody is told a result arrived.
	 *
	 * @return void
	 */
	public function testAFailingTurnSendsNoNotification(): void {
		$this->store['h-1'] = $this->handoff(status: 'done');
		$this->schedules->method('gateFor')->willReturn(null);
		$this->schedules->method('runAgentAsOwner')->willThrowException(new RuntimeException('Run-as user does not exist'));

		$this->assertSame('failed', $this->delivery->deliver(handoffId: 'h-1'));
		$this->assertSame([], $this->sent);
	}//end testAFailingTurnSendsNoNotification()

	/**
	 * An expired handoff posts one system note with the hours it waited, and runs no turn.
	 *
	 * @return void
	 */
	public function testAnExpiredHandoffPostsANote(): void {
		$this->store['h-1'] = $this->handoff(status: 'expired', extra: ['label' => 'Subsidieaanvraag beoordelen', 'result' => null]);
		$this->schedules->expects($this->never())->method('gateFor');
		$this->schedules->expects($this->never())->method('runAgentAsOwner');
		$this->messages->expects($this->once())->method('storeMessage')
			->with('conv-1', 'system', "No result from 'Subsidieaanvraag beoordelen' within 24 hours.");

		$this->assertSame('noted_expired', $this->delivery->deliver(handoffId: 'h-1'));
	}//end testAnExpiredHandoffPostsANote()

	/**
	 * A handoff that is gone or still waiting is skipped.
	 *
	 * @return void
	 */
	public function testAMissingOrWaitingHandoffIsSkipped(): void {
		$this->store['h-2'] = $this->handoff(status: 'waiting');
		$this->schedules->expects($this->never())->method('runAgentAsOwner');
		$this->messages->expects($this->never())->method('storeMessage');

		$this->assertSame('skipped', $this->delivery->deliver(handoffId: 'gone'));
		$this->assertSame('skipped', $this->delivery->deliver(handoffId: 'h-2'));
		$this->assertSame('skipped', $this->delivery->deliver(handoffId: ''));
		// Deleted after its result job was queued (seen live: the job failed with "not found").
		$this->assertSame(expected: 'skipped', actual: $this->delivery->deliver(handoffId: 'deleted'));
	}//end testAMissingOrWaitingHandoffIsSkipped()

	/**
	 * A closed research run posted its own plan and report, so no follow-up turn runs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/deep-research/spec.md#requirement-the-report-is-saved-in-the-users-files-and-marked-as-agent-authored-req-research-004
	 */
	public function testAClosedResearchRunRunsNoFollowUpTurn(): void {
		$this->store['r-1'] = $this->handoff(status: 'done', extra: ['kind' => 'research']);
		$this->store['r-2'] = $this->handoff(status: 'failed', extra: ['kind' => 'research']);
		$this->schedules->expects($this->never())->method('runAgentAsOwner');
		$this->messages->expects($this->never())->method('storeMessage');

		$this->assertSame(expected: 'skipped', actual: $this->delivery->deliver(handoffId: 'r-1'));
		$this->assertSame(expected: 'skipped', actual: $this->delivery->deliver(handoffId: 'r-2'));
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testAClosedResearchRunRunsNoFollowUpTurn()

	/**
	 * The job hands its handoff id to the delivery, and an argument without one delivers nothing.
	 *
	 * @return void
	 */
	public function testTheJobDeliversTheHandoffItNames(): void {
		$delivery = $this->createMock(HandoffDelivery::class);
		$delivery->expects($this->exactly(2))->method('deliver')
			->willReturnCallback(function (string $handoffId): string {
				static $calls = 0;
				$calls++;
				$this->assertSame(($calls === 1) ? 'h-1' : '', $handoffId);
				return 'skipped';
			});
		$job = new HandoffResultJob(time: $this->createMock(ITimeFactory::class), delivery: $delivery);

		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, ['handoffId' => 'h-1']);
		$run->invoke($job, 'not-an-array');
	}//end testTheJobDeliversTheHandoffItNames()

	/**
	 * An expired handoff without a conversation has nowhere to post a note.
	 *
	 * @return void
	 */
	public function testAnExpiredHandoffWithoutAConversationIsSkipped(): void {
		$this->store['h-1'] = $this->handoff(status: 'expired', extra: ['conversationId' => '']);
		$this->messages->expects($this->never())->method('storeMessage');

		$this->assertSame('skipped', $this->delivery->deliver(handoffId: 'h-1'));
	}//end testAnExpiredHandoffWithoutAConversationIsSkipped()

	/**
	 * An expiry note that cannot be stored fails the delivery.
	 *
	 * @return void
	 */
	public function testAnExpiryNoteThatCannotBeStoredFails(): void {
		$this->store['h-1'] = $this->handoff(status: 'expired');
		$this->messages->method('storeMessage')->willThrowException(new RuntimeException('db down'));

		$this->assertSame('failed', $this->delivery->deliver(handoffId: 'h-1'));
	}//end testAnExpiryNoteThatCannotBeStoredFails()

	/**
	 * Unreadable dates, or a deadline before the start, state the default wait.
	 *
	 * @param array<string, string> $dates The requestedAt and deadline.
	 *
	 * @return void
	 */
	#[DataProvider('unusableWaits')]
	public function testAnUnusableWaitStatesTheDefaultHours(array $dates): void {
		$this->store['h-1'] = $this->handoff(status: 'expired', extra: $dates + ['label' => 'L']);
		$this->messages->expects($this->once())->method('storeMessage')
			->with('conv-1', 'system', sprintf("No result from 'L' within %d hours.", \OCA\Hermiq\Service\Handoff\HandoffService::DEFAULT_DEADLINE_HOURS));

		$this->assertSame('noted_expired', $this->delivery->deliver(handoffId: 'h-1'));
	}//end testAnUnusableWaitStatesTheDefaultHours()

	/**
	 * Waits that cannot be measured.
	 *
	 * @return array<string, array{0: array<string, string>}>
	 */
	public static function unusableWaits(): array {
		return [
			'unreadable date' => [['requestedAt' => 'not a date']],
			'deadline before start' => [['requestedAt' => '2026-11-14T14:02:00+00:00', 'deadline' => '2026-11-13T14:02:00+00:00']],
		];
	}//end unusableWaits()

	/**
	 * An unreadable start time is quoted as stored in the prompt.
	 *
	 * @return void
	 */
	public function testAnUnreadableStartTimeIsQuotedAsStored(): void {
		$prompt = $this->delivery->prompt(handoff: $this->handoff(status: 'done', extra: ['requestedAt' => 'yesterday-ish', 'label' => 'L']));

		$this->assertStringStartsWith("Result of 'L', started yesterday-ish:", $prompt);
	}//end testAnUnreadableStartTimeIsQuotedAsStored()

	/**
	 * A failing notification never fails a delivered turn; without a conversation the turn runs with no organisation.
	 *
	 * @return void
	 */
	public function testAFailingNotificationStillDelivers(): void {
		$this->store['h-1'] = $this->handoff(status: 'done', extra: ['conversationId' => '']);
		$this->schedules->expects($this->once())->method('gateFor')->with('', 'agent-1')->willReturn(null);
		$this->schedules->expects($this->once())->method('runAgentAsOwner');
		$notifications = $this->createMock(INotificationManager::class);
		$notifications->expects($this->once())->method('createNotification')->willThrowException(new RuntimeException('notify down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[HandoffDelivery] The notification failed: notify down');
		$delivery = new HandoffDelivery(
			objectService: $this->objects,
			schedules: $this->schedules,
			messages: $this->messages,
			notifications: $notifications,
			logger: $logger
		);

		$this->assertSame('delivered', $delivery->deliver(handoffId: 'h-1'));
	}//end testAFailingNotificationStillDelivers()

	/**
	 * A conversation that no longer exists gives the turn no organisation.
	 *
	 * @return void
	 */
	public function testAMissingConversationGivesNoOrganisation(): void {
		$this->store['h-1'] = $this->handoff(status: 'done', extra: ['conversationId' => 'conv-gone']);
		$this->schedules->expects($this->once())->method('gateFor')->with('', 'agent-1')->willReturn('skipped_killswitch');

		$this->assertSame('skipped_killswitch', $this->delivery->deliver(handoffId: 'h-1'));
	}//end testAMissingConversationGivesNoOrganisation()
}//end class
