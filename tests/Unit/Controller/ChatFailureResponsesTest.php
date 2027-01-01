<?php

/**
 * ChatFailureResponses: the status, the sentence and the shapes of a failed chat turn.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/agent-engine-port/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Controller;

use DateTime;
use Exception;
use OCA\Hermiq\Controller\ChatFailureResponses;
use OCA\Hermiq\Service\Agent\AgentSwitchedOffException;
use OCA\Hermiq\Service\AiFeature\DataUseViolationException;
use OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException;
use OCA\Hermiq\Service\Literacy\LiteracyRequiredException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The failure sentences and message shapes split out of ChatController.
 */
#[CoversClass(\OCA\Hermiq\Controller\ChatFailureResponses::class)]
#[UsesClass(\OCA\Hermiq\Service\Agent\AgentSwitchedOffException::class)]
#[UsesClass(\OCA\Hermiq\Service\AiFeature\DataUseViolationException::class)]
#[UsesClass(\OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException::class)]
#[UsesClass(\OCA\Hermiq\Service\Literacy\LiteracyRequiredException::class)]
final class ChatFailureResponsesTest extends TestCase {

	/**
	 * The class under test, with a translator that returns the English sentence.
	 *
	 * @var ChatFailureResponses
	 */
	private ChatFailureResponses $responses;

	/**
	 * Build it over a pass-through translator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$l10n = $this->createMock(type: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$this->responses = new ChatFailureResponses(l10n: $l10n);
	}//end setUp()

	/**
	 * Codes of an HTTP error status and codes that are no status.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function statusCodes(): array {
		return [
			'a client error stays' => [404, 404],
			'the lowest error status stays' => [400, 400],
			'the highest status stays' => [599, 599],
			'zero is no status' => [0, 500],
			'a library code is no status' => [23, 500],
			'a success code is no status' => [200, 500],
			'600 is out of range' => [600, 500],
		];
	}//end statusCodes()

	/**
	 * Only an exception code in 400..599 becomes the response status.
	 *
	 * @param int $code     The exception code.
	 * @param int $expected The status of the response.
	 *
	 * @return void
	 */
	#[DataProvider('statusCodes')]
	public function testOnlyAnHttpErrorCodeBecomesTheStatus(int $code, int $expected): void {
		self::assertSame($expected, $this->responses->failureStatusCode(exception: new Exception('x', $code)));
	}//end testOnlyAnHttpErrorCodeBecomesTheStatus()

	/**
	 * Each known status has its own sentence, every other status the general one.
	 *
	 * @return void
	 */
	public function testEachKnownStatusHasItsOwnSentence(): void {
		$expected = [
			400 => 'Missing conversation or agentUuid',
			401 => 'Authentication required',
			403 => 'Access denied',
			404 => 'Conversation not found',
			409 => 'This agent is switched off.',
			422 => 'Message blocked by the organisation\'s guardrail policy',
			503 => 'AI service not configured',
			500 => 'Failed to process message',
			418 => 'Failed to process message',
		];

		foreach ($expected as $status => $sentence) {
			self::assertSame($sentence, $this->responses->failureError(statusCode: $status), 'status '.$status);
		}
	}//end testEachKnownStatusHasItsOwnSentence()

	/**
	 * The four known refusals each map to their stable code; any other exception to null.
	 *
	 * @return void
	 */
	public function testAKnownRefusalHasAStableCode(): void {
		self::assertSame('pinned_credential_refused', $this->responses->refusalCode(cause: new PinnedCredentialRefusedException(provider: 'openai')));
		self::assertSame('agent_switched_off', $this->responses->refusalCode(cause: new AgentSwitchedOffException()));
		self::assertSame('ai_literacy_required', $this->responses->refusalCode(cause: new LiteracyRequiredException()));
		self::assertSame('data_use_refused', $this->responses->refusalCode(cause: new DataUseViolationException('org-1', 'openai', 'may-train')));
		self::assertNull($this->responses->refusalCode(cause: new RuntimeException('boom')));
	}//end testAKnownRefusalHasAStableCode()

	/**
	 * The messages are keyed by every refusal code.
	 *
	 * @return void
	 */
	public function testEveryRefusalCodeHasAMessage(): void {
		$messages = $this->responses->refusalMessages();

		self::assertSame(
			['pinned_credential_refused', 'agent_switched_off', 'ai_literacy_required', 'data_use_refused'],
			array_keys($messages)
		);
		self::assertSame('Finish the short course Working with AI first.', $messages['ai_literacy_required']);
		self::assertStringContainsString('never train on its data', $messages['data_use_refused']);
	}//end testEveryRefusalCodeHasAMessage()

	/**
	 * Only the literacy refusal carries the course link.
	 *
	 * @return void
	 */
	public function testOnlyTheLiteracyRefusalCarriesTheCourseLink(): void {
		$literacy = $this->responses->refusalSentence(cause: new LiteracyRequiredException());
		$switchedOff = $this->responses->refusalSentence(cause: new AgentSwitchedOffException());

		self::assertSame(
			['message' => 'Finish the short course Working with AI first.', 'errorCode' => 'ai_literacy_required', 'courseUrl' => '/apps/hermiq/ai-literacy'],
			$literacy
		);
		self::assertSame(['message' => 'This agent is switched off.', 'errorCode' => 'agent_switched_off'], $switchedOff);
		self::assertNull($this->responses->refusalSentence(cause: new Exception('other')));
	}//end testOnlyTheLiteracyRefusalCarriesTheCourseLink()

	/**
	 * A refusal anywhere in the cause chain replaces the message and code; the rest of the data stays.
	 *
	 * @return void
	 */
	public function testARefusalInTheCauseChainReplacesTheWrappedText(): void {
		$data = ['error' => 'Failed to process message', 'message' => 'wrapped engine text'];
		$wrapped = new Exception('engine failed', 500, new Exception('middle', 0, new AgentSwitchedOffException()));

		$result = $this->responses->withRefusalSentence(data: $data, exception: $wrapped);

		self::assertSame('This agent is switched off.', $result['message']);
		self::assertSame('agent_switched_off', $result['errorCode']);
		self::assertSame('Failed to process message', $result['error']);
		self::assertSame($data, $this->responses->withRefusalSentence(data: $data, exception: new Exception('no known cause')));
	}//end testARefusalInTheCauseChainReplacesTheWrappedText()

	/**
	 * A message is serialised with the session under both names, and a turn written before the rename still maps.
	 *
	 * @return void
	 */
	public function testAMessageKeepsBothSessionNamesAndTheOldFieldStillMaps(): void {
		$message = new ObjectEntity();
		$message->setUuid('msg-1');
		$message->setObject(['sessionId' => 's-1', 'role' => 'user', 'content' => 'hello']);
		$message->setCreated(new DateTime('2026-12-01T10:00:00+00:00'));

		$shape = $this->responses->serializeMessage(message: $message);

		self::assertSame('msg-1', $shape['id']);
		self::assertSame('s-1', $shape['sessionId']);
		self::assertSame('s-1', $shape['conversationId']);
		self::assertSame([], $shape['sources']);
		self::assertSame('2026-12-01T10:00:00+00:00', $shape['created']);

		$old = new ObjectEntity();
		$old->setUuid('msg-2');
		$old->setObject(['conversationId' => 'c-9']);

		$oldShape = $this->responses->serializeMessage(message: $old);
		self::assertSame('c-9', $oldShape['sessionId']);
		self::assertNull($oldShape['role']);
		self::assertNull($oldShape['created']);
	}//end testAMessageKeepsBothSessionNamesAndTheOldFieldStillMaps()

	/**
	 * A feedback is serialised field by field, with null for a field it lacks.
	 *
	 * @return void
	 */
	public function testAFeedbackIsSerialisedFieldByField(): void {
		$feedback = new ObjectEntity();
		$feedback->setUuid('fb-1');
		$feedback->setObject(['messageId' => 'm-1', 'agentId' => 'a-1', 'type' => 'up', 'comment' => 'good']);

		$shape = $this->responses->serializeFeedback(feedback: $feedback);

		self::assertSame('fb-1', $shape['uuid']);
		self::assertSame('m-1', $shape['messageId']);
		self::assertSame('up', $shape['type']);
		self::assertSame('good', $shape['comment']);
		self::assertNull($shape['conversationId']);
		self::assertNull($shape['userId']);
	}//end testAFeedbackIsSerialisedFieldByField()

	/**
	 * A new feedback is saved as given; an earlier one keeps its fields and takes only the new type and comment.
	 *
	 * @return void
	 */
	public function testAnEarlierFeedbackTakesOnlyTheNewTypeAndComment(): void {
		$fresh = ['messageId' => 'm-1', 'type' => 'down', 'comment' => 'wrong'];
		$existing = new ObjectEntity();
		$existing->setObject(['messageId' => 'm-1', 'userId' => 'u-1', 'type' => 'up', 'comment' => 'good']);

		self::assertSame($fresh, $this->responses->feedbackPayload(fresh: $fresh, existing: null));
		$payload = $this->responses->feedbackPayload(fresh: $fresh, existing: $existing);

		self::assertSame('u-1', $payload['userId']);
		self::assertSame('m-1', $payload['messageId']);
		self::assertSame('down', $payload['type']);
		self::assertSame('wrong', $payload['comment']);
	}//end testAnEarlierFeedbackTakesOnlyTheNewTypeAndComment()
}//end class
