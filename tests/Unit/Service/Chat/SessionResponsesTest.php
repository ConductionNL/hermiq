<?php

/**
 * Hermiq SessionResponses unit tests (the JSON answers of the chat session endpoints).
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
 * @spec exclude Response builder of the session controller, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use Exception;
use OCA\Hermiq\Service\Chat\SessionResponses;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for SessionResponses.
 */
class SessionResponsesTest extends TestCase {

	/**
	 * A missing conversation is a 404 that says so.
	 *
	 * @return void
	 */
	public function testNotFoundIs404(): void {
		$response = (new SessionResponses())->notFoundResponse();

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('Conversation not found', $response->getData()['error']);
	}//end testNotFoundIs404()

	/**
	 * Plain access gets the short refusal, any other action is named in the message.
	 *
	 * @return void
	 */
	public function testAccessDeniedNamesTheAction(): void {
		$responses = new SessionResponses();

		$plain = $responses->accessDeniedResponse('access');
		$this->assertSame(403, $plain->getStatus());
		$this->assertSame('You do not have access to this conversation', $plain->getData()['message']);

		$delete = $responses->accessDeniedResponse('delete');
		$this->assertSame('You do not have permission to delete this conversation', $delete->getData()['message']);
	}//end testAccessDeniedNamesTheAction()

	/**
	 * A failure is logged with the uuid and answered as a 500 carrying the error message.
	 *
	 * @return void
	 */
	public function testFailureLogsAndAnswers500(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[SessionController] Failed to rename',
			$this->callback(static fn (array $context): bool => ($context['uuid'] === 'u-1' && $context['error'] === 'boom'))
		);

		$response = (new SessionResponses($logger))->failure('rename', 'u-1', new Exception('boom'));

		$this->assertSame(500, $response->getStatus());
		$this->assertSame(['error' => 'Failed to rename', 'message' => 'boom'], $response->getData());
	}//end testFailureLogsAndAnswers500()

	/**
	 * Without a logger a failure still answers.
	 *
	 * @return void
	 */
	public function testFailureWorksWithoutLogger(): void {
		$this->assertSame(500, (new SessionResponses())->failure('x', 'u', new Exception('e'))->getStatus());
	}//end testFailureWorksWithoutLogger()

	/**
	 * Only a client error code of the exception is kept as the status; anything else becomes 500.
	 *
	 * @return void
	 */
	public function testFailureStatusKeepsOnlyClientErrors(): void {
		$responses = new SessionResponses();

		$this->assertSame(404, $responses->failureStatus(new Exception('x', 404)));
		$this->assertSame(400, $responses->failureStatus(new Exception('x', 400)));
		$this->assertSame(500, $responses->failureStatus(new Exception('x', 500)));
		$this->assertSame(500, $responses->failureStatus(new Exception('x', 399)));
		$this->assertSame(500, $responses->failureStatus(new Exception('x')));
	}//end testFailureStatusKeepsOnlyClientErrors()

	/**
	 * A link removal is refused when the link is not named, or when links are not available, and allowed otherwise.
	 *
	 * @return void
	 */
	public function testLinkRemovalRefusals(): void {
		$responses = new SessionResponses();

		$this->assertSame(400, $responses->linkRemovalRefusal(['type' => '', 'id' => '1'], true)->getStatus());
		$this->assertSame(400, $responses->linkRemovalRefusal(['type' => 'file', 'id' => ''], true)->getStatus());
		$this->assertSame(503, $responses->linkRemovalRefusal(['type' => 'file', 'id' => '1'], false)->getStatus());
		$this->assertNull($responses->linkRemovalRefusal(['type' => 'file', 'id' => '1'], true));
	}//end testLinkRemovalRefusals()

	/**
	 * The generic error carries the given error, message and status.
	 *
	 * @return void
	 */
	public function testErrorCarriesGivenValues(): void {
		$response = (new SessionResponses())->error('Bad', 'nope', 422);

		$this->assertSame(422, $response->getStatus());
		$this->assertSame(['error' => 'Bad', 'message' => 'nope'], $response->getData());
	}//end testErrorCarriesGivenValues()
}//end class
