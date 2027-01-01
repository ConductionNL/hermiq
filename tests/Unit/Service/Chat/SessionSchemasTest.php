<?php

/**
 * Unit tests for SessionSchemas.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec exclude Value object, no functional requirement of its own.
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Chat;

use OCA\Hermiq\Service\Chat\SessionSchemas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionSchemas::class)]
class SessionSchemasTest extends TestCase {

	/**
	 * The chat session objects live in the hermiq register under fixed schema slugs.
	 *
	 * @return void
	 */
	public function testTheSlugsNameTheHermiqRegisterSchemas(): void {
		self::assertSame(expected: 'hermiq', actual: SessionSchemas::REGISTER_SLUG);
		self::assertSame(expected: 'agentsession', actual: SessionSchemas::CONVERSATION_SCHEMA);
		self::assertSame(expected: 'agentsessionturn', actual: SessionSchemas::MESSAGE_SCHEMA);
		self::assertSame(expected: 'feedback', actual: SessionSchemas::FEEDBACK_SCHEMA);
	}//end testTheSlugsNameTheHermiqRegisterSchemas()

	/**
	 * The four slugs are distinct, so a schema never reads another's objects.
	 *
	 * @return void
	 */
	public function testTheSchemaSlugsAreDistinct(): void {
		$slugs = [SessionSchemas::CONVERSATION_SCHEMA, SessionSchemas::MESSAGE_SCHEMA, SessionSchemas::FEEDBACK_SCHEMA];

		self::assertCount(expectedCount: 3, haystack: array_unique($slugs));
	}//end testTheSchemaSlugsAreDistinct()

	/**
	 * A conversation scan is bounded.
	 *
	 * @return void
	 */
	public function testAConversationScanIsBounded(): void {
		self::assertSame(expected: 1000, actual: SessionSchemas::MAX_CONVERSATION_SCAN);
	}//end testAConversationScanIsBounded()
}//end class
