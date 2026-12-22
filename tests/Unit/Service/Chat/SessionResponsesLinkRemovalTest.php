<?php

/**
 * Unit tests for SessionResponses::linkRemovalRefusal.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-entity-links/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionResponses;
use PHPUnit\Framework\TestCase;

/**
 * Refusals of a link removal that cannot be attempted.
 */
class SessionResponsesLinkRemovalTest extends TestCase {

	/**
	 * A scope without type or id is a 400, whatever the service state.
	 *
	 * @return void
	 */
	public function testMissingTypeOrIdIsBadRequest(): void {
		$responses = new SessionResponses();

		$this->assertSame(expected: 400, actual: $responses->linkRemovalRefusal(scope: ['type' => '', 'id' => '1'], linksAvailable: true)->getStatus());
		$this->assertSame(expected: 400, actual: $responses->linkRemovalRefusal(scope: ['type' => 'file', 'id' => ''], linksAvailable: false)->getStatus());
	}

	/**
	 * A named link without the links service is a 503.
	 *
	 * @return void
	 */
	public function testMissingServiceIsUnavailable(): void {
		$response = (new SessionResponses())->linkRemovalRefusal(scope: ['type' => 'file', 'id' => '1'], linksAvailable: false);

		$this->assertSame(expected: 503, actual: $response->getStatus());
		$this->assertSame(expected: 'Unavailable', actual: $response->getData()['error']);
	}

	/**
	 * A named link with the service wired is not refused.
	 *
	 * @return void
	 */
	public function testNamedLinkWithServiceIsNotRefused(): void {
		$this->assertNull(actual: (new SessionResponses())->linkRemovalRefusal(scope: ['type' => 'file', 'id' => '1'], linksAvailable: true));
	}
}
