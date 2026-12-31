<?php

/**
 * ScheduleDelivery reads the schedule's uuid, owner and delivery target, and
 * builds the Talk post for its output.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-06-talk-delivery/tasks.md#1-deliveryservice-core
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service;

use OCA\Hermiq\Service\ScheduleDelivery;
use OCA\Hermiq\Service\TalkPost;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScheduleDelivery::class)]
#[UsesClass(TalkPost::class)]
class ScheduleDeliveryTest extends TestCase {

	/**
	 * Build a schedule entity.
	 *
	 * @param array<string,mixed> $payload The schedule body.
	 * @param string|null         $owner   The owner UID.
	 *
	 * @return ObjectEntity
	 */
	private function schedule(array $payload, ?string $owner = 'alice'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('11111111-2222-3333-4444-555555555555');
		$entity->setOwner($owner);
		$entity->setObject($payload);
		return $entity;
	}//end schedule()

	public function testItExposesTheScheduleUuidAndOwner(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule([]), output: 'done');

		$this->assertSame('11111111-2222-3333-4444-555555555555', $delivery->uuid());
		$this->assertSame('alice', $delivery->owner());
	}//end testItExposesTheScheduleUuidAndOwner()

	public function testAMissingOwnerIsAnEmptyString(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule([], null), output: 'done');

		$this->assertSame('', $delivery->owner());
	}//end testAMissingOwnerIsAnEmptyString()

	public function testTheTargetIsTrimmed(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule(['deliverTarget' => "  room-1\n"]), output: 'done');

		$this->assertSame('room-1', $delivery->target());
	}//end testTheTargetIsTrimmed()

	public function testAScheduleWithoutATargetHasAnEmptyTarget(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule(['name' => 'Nightly']), output: 'done');

		$this->assertSame('', $delivery->target());
	}//end testAScheduleWithoutATargetHasAnEmptyTarget()

	public function testTheTalkPostCarriesTheOwnerAndTheOutput(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule([]), output: 'The run finished.');

		$post = $delivery->talkPost();

		$this->assertInstanceOf(TalkPost::class, $post);
		$this->assertSame('alice', $post->owner);
		$this->assertSame('The run finished.', $post->message);
	}//end testTheTalkPostCarriesTheOwnerAndTheOutput()

	public function testTheConversationUuidStartsUnset(): void {
		$delivery = new ScheduleDelivery(schedule: $this->schedule([]), output: 'done');

		$this->assertNull($delivery->conversationUuid);

		$delivery->conversationUuid = 'conv-1';
		$this->assertSame('conv-1', $delivery->conversationUuid);
	}//end testTheConversationUuidStartsUnset()
}//end class
