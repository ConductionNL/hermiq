<?php

/**
 * Unit tests for SessionResponses.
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
 * @spec openspec/specs/sub-agent-delegation/spec.md#requirement-delegation-is-refused-when-gated-by-kill-switch-budget-or-a-target-requiring-approval
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use Exception;
use OCA\Hermiq\Service\Chat\SessionResponses;
use PHPUnit\Framework\TestCase;

/**
 * Covers the response and refusal helpers of the session controller.
 */
class SessionResponsesTest extends TestCase {

	private SessionResponses $responses;

	protected function setUp(): void {
		$this->responses = new SessionResponses();
	}//end setUp()

	public function testNotFoundIs404(): void {
		$response = $this->responses->notFound();

		self::assertSame(404, $response->getStatus());
		self::assertSame('Conversation not found', $response->getData()['error']);
	}//end testNotFoundIs404()

	public function testAccessDeniedNamesTheAction(): void {
		$plain = $this->responses->accessDenied(action: 'access');
		$named = $this->responses->accessDenied(action: 'delete');

		self::assertSame(403, $plain->getStatus());
		self::assertSame('You do not have access to this conversation', $plain->getData()['message']);
		self::assertSame('You do not have permission to delete this conversation', $named->getData()['message']);
	}//end testAccessDeniedNamesTheAction()

	public function testFailureStatusKeepsA4xxAndMapsTheRestTo500(): void {
		self::assertSame(403, $this->responses->failureStatus(error: new Exception('no', 403)));
		self::assertSame(422, $this->responses->failureStatus(error: new Exception('bad', 422)));
		self::assertSame(500, $this->responses->failureStatus(error: new Exception('boom', 0)));
		self::assertSame(500, $this->responses->failureStatus(error: new Exception('gateway', 502)));
	}//end testFailureStatusKeepsA4xxAndMapsTheRestTo500()

	public function testBulkRefusalRejectsAnUnknownAction(): void {
		self::assertStringStartsWith('action must be one of', (string)$this->responses->bulkRefusal(action: 'purge', uuids: ['a']));
	}//end testBulkRefusalRejectsAnUnknownAction()

	public function testBulkRefusalRejectsBadUuidLists(): void {
		self::assertStringStartsWith('uuids must name 1 to', (string)$this->responses->bulkRefusal(action: 'archive', uuids: 'a'));
		self::assertStringStartsWith('uuids must name 1 to', (string)$this->responses->bulkRefusal(action: 'archive', uuids: []));
		self::assertStringStartsWith('uuids must name 1 to', (string)$this->responses->bulkRefusal(action: 'archive', uuids: array_fill(0, 101, 'x')));
		self::assertSame('uuids must be non-empty strings', $this->responses->bulkRefusal(action: 'restore', uuids: ['a', ' ']));
		self::assertSame('uuids must be non-empty strings', $this->responses->bulkRefusal(action: 'delete', uuids: ['a', 5]));
	}//end testBulkRefusalRejectsBadUuidLists()

	public function testBulkRefusalAcceptsAValidRequest(): void {
		self::assertNull($this->responses->bulkRefusal(action: 'delete', uuids: ['a', 'b']));
	}//end testBulkRefusalAcceptsAValidRequest()
}//end class
