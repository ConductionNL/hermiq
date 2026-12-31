<?php

/**
 * Hermiq chat feedback store: the reads and the cache forget around a thumbs rating.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/agent-engine-port/spec.md#requirement-a-person-rates-an-answer-up-or-down-with-an-optional-comment-req-chfb-001
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\AnswerCache\AnswerCacheService;
use OCA\Hermiq\Service\Chat\ChatFeedbackStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the chat feedback store.
 */
#[CoversClass(ChatFeedbackStore::class)]
class ChatFeedbackStoreTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(type: ObjectService::class);
	}//end setUp()

	/**
	 * An object entity whose stored object is the given map.
	 *
	 * @param array<string, mixed> $object The stored object.
	 *
	 * @return ObjectEntity
	 */
	private function entityOf(array $object): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($object);

		return $entity;
	}//end entityOf()

	/**
	 * A message of the same conversation is returned.
	 *
	 * @return void
	 */
	public function testAMessageOfTheConversationIsReturned(): void {
		$message = $this->entityOf(object: ['sessionId' => 'conv-1']);
		$this->objects->method('find')->willReturn($message);

		$store = new ChatFeedbackStore(objectService: $this->objects);

		$this->assertSame(expected: $message, actual: $store->messageOf(messageId: 'm-1', conversationUuid: 'conv-1'));
	}//end testAMessageOfTheConversationIsReturned()

	/**
	 * A message of another conversation, or none at all, is refused with null.
	 *
	 * @return void
	 */
	public function testAMessageOfAnotherConversationOrNoneIsNull(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entityOf(object: ['sessionId' => 'conv-2']),
			null
		);

		$store = new ChatFeedbackStore(objectService: $this->objects);

		$this->assertNull(actual: $store->messageOf(messageId: 'm-1', conversationUuid: 'conv-1'));
		$this->assertNull(actual: $store->messageOf(messageId: 'm-2', conversationUuid: 'conv-1'));
	}//end testAMessageOfAnotherConversationOrNoneIsNull()

	/**
	 * The existing feedback is looked up by message and user, limited to one.
	 *
	 * @return void
	 */
	public function testTheExistingFeedbackIsLookedUpByMessageAndUser(): void {
		$found = $this->entityOf(object: ['messageId' => 'm-1']);
		$this->objects->method('setRegister')->with('hermiq')->willReturnSelf();
		$this->objects->method('setSchema')->with('feedback')->willReturnSelf();
		$this->objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['messageId' => 'm-1', 'userId' => 'alice'], 'limit' => 1])
			->willReturn(['not an entity', $found]);

		$store = new ChatFeedbackStore(objectService: $this->objects);

		$this->assertSame(expected: $found, actual: $store->existing(messageId: 'm-1', userId: 'alice'));
	}//end testTheExistingFeedbackIsLookedUpByMessageAndUser()

	/**
	 * No stored feedback answers null.
	 *
	 * @return void
	 */
	public function testNoStoredFeedbackIsNull(): void {
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->objects->method('findAll')->willReturn([]);

		$store = new ChatFeedbackStore(objectService: $this->objects);

		$this->assertNull(actual: $store->existing(messageId: 'm-1', userId: 'alice'));
	}//end testNoStoredFeedbackIsNull()

	/**
	 * A thumbs down removes the cache entry that served the answer.
	 *
	 * @return void
	 */
	public function testAThumbsDownRemovesTheCacheEntryThatServedTheAnswer(): void {
		$cache = $this->createMock(type: AnswerCacheService::class);
		$cache->expects($this->once())->method('remove')->with('entry-7');

		$store   = new ChatFeedbackStore(objectService: $this->objects, answerCache: $cache);
		$message = $this->entityOf(object: ['answerCache' => ['entryId' => 'entry-7']]);

		$store->forgetCachedAnswer(type: 'negative', message: $message);
	}//end testAThumbsDownRemovesTheCacheEntryThatServedTheAnswer()

	/**
	 * Nothing is removed for a thumbs up, a message that was not served from the cache, or an empty entry id.
	 *
	 * @return void
	 */
	public function testNothingIsRemovedWhenNoCachedAnswerServedTheMessage(): void {
		$cache = $this->createMock(type: AnswerCacheService::class);
		$cache->expects($this->never())->method('remove');

		$store = new ChatFeedbackStore(objectService: $this->objects, answerCache: $cache);

		$store->forgetCachedAnswer(type: 'positive', message: $this->entityOf(object: ['answerCache' => ['entryId' => 'entry-7']]));
		$store->forgetCachedAnswer(type: 'negative', message: $this->entityOf(object: []));
		$store->forgetCachedAnswer(type: 'negative', message: $this->entityOf(object: ['answerCache' => 'x']));
		$store->forgetCachedAnswer(type: 'negative', message: $this->entityOf(object: ['answerCache' => ['entryId' => '']]));
	}//end testNothingIsRemovedWhenNoCachedAnswerServedTheMessage()

	/**
	 * Without an answer cache a thumbs down changes nothing and does not fail.
	 *
	 * @return void
	 */
	public function testAThumbsDownWithoutAnAnswerCacheDoesNothing(): void {
		$store = new ChatFeedbackStore(objectService: $this->objects);

		$store->forgetCachedAnswer(type: 'negative', message: $this->entityOf(object: ['answerCache' => ['entryId' => 'entry-7']]));

		$this->addToAssertionCount(count: 1);
	}//end testAThumbsDownWithoutAnAnswerCacheDoesNothing()
}//end class
