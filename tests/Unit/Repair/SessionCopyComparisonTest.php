<?php

/**
 * Tests for the field-by-field verification of the conversations-to-sessions migration.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/session-data-migration/spec.md
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Repair;

use OCA\Hermiq\Repair\Migration\SessionCopyComparison;
use OCA\Hermiq\Repair\Migration\SessionCopyPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A corrupted copy is named; a clean copy is not.
 */
#[CoversClass(SessionCopyComparison::class)]
#[CoversClass(SessionCopyPayload::class)]
final class SessionCopyComparisonTest extends TestCase {

	/**
	 * A source conversation.
	 *
	 * @return array<string, mixed>
	 */
	private function conversation(): array {
		return ['id' => 'c-1', 'title' => 'Hello', 'tags' => ['a' => 1, 'b' => 2], 'messages' => 3];
	}//end conversation()

	/**
	 * A faithful copy of a conversation reports nothing, even with the store's own properties added.
	 *
	 * @return void
	 */
	public function testAFaithfulSessionCopyHasNoDifferences(): void {
		$copy = ['id' => 'c-1', 'title' => 'Hello', 'tags' => ['b' => 2, 'a' => 1], 'messages' => 3, 'triggerOrigin' => 'human', '@self' => ['id' => 'x'], '_owner' => 'alice'];

		$this->assertSame([], (new SessionCopyComparison())->differences(source: $this->conversation(), copy: $copy, targetSchema: 'agentsession'));
	}//end testAFaithfulSessionCopyHasNoDifferences()

	/**
	 * One altered property is named.
	 *
	 * @return void
	 */
	public function testAnAlteredPropertyIsNamed(): void {
		$copy = ['id' => 'c-1', 'title' => 'Hellp', 'tags' => ['a' => 1, 'b' => 2], 'messages' => 3, 'triggerOrigin' => 'human'];

		$this->assertSame(['title'], (new SessionCopyComparison())->differences(source: $this->conversation(), copy: $copy, targetSchema: 'agentsession'));
	}//end testAnAlteredPropertyIsNamed()

	/**
	 * A copy that holds nothing is reported property by property, which a count of copies would not.
	 *
	 * @return void
	 */
	public function testAnEmptyCopyNamesEveryProperty(): void {
		$this->assertSame(
			['id', 'messages', 'tags', 'title', 'triggerOrigin'],
			(new SessionCopyComparison())->differences(source: $this->conversation(), copy: [], targetSchema: 'agentsession')
		);
	}//end testAnEmptyCopyNamesEveryProperty()

	/**
	 * A message's `conversationId` is expected under `sessionId` on its turn.
	 *
	 * @return void
	 */
	public function testATurnIsComparedUnderItsRenamedParent(): void {
		$message = ['id' => 'm-1', 'conversationId' => 'c-1', 'content' => 'Hi'];

		$this->assertSame([], (new SessionCopyComparison())->differences(source: $message, copy: ['id' => 'm-1', 'sessionId' => 'c-1', 'content' => 'Hi'], targetSchema: 'agentsessionturn'));
		$this->assertSame(['sessionId'], (new SessionCopyComparison())->differences(source: $message, copy: ['id' => 'm-1', 'sessionId' => 'c-2', 'content' => 'Hi'], targetSchema: 'agentsessionturn'));
	}//end testATurnIsComparedUnderItsRenamedParent()
}//end class
