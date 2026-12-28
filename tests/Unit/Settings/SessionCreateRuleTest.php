<?php

/**
 * Tests for the Session schema's create rule.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Settings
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
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-room-participants-become-session-participants
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * A signed-in member may open a session only for themselves.
 *
 * OpenRegister denies an action its schema declares no rule for, so without a
 * create rule a non-admin room member's Talk message never became a turn: the
 * binding could not open the session. The rule pins the owner to the caller,
 * the same condition the read rule already grants.
 *
 *
 * @spec openspec/specs/talk-agent-sessions/spec.md#requirement-room-participants-become-session-participants
 */
#[CoversNothing]
class SessionCreateRuleTest extends TestCase {

	/**
	 * The Session schema's authorization block.
	 *
	 * @return array<string, mixed>
	 */
	private function authorization(): array {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/hermiq_register.json'), true);
		$authorization = ($register['components']['schemas']['Session']['authorization'] ?? null);
		$this->assertIsArray(actual: $authorization);

		return $authorization;

	}//end authorization()

	/**
	 * Create admits an authenticated user only when the session's owner is that user.
	 *
	 * @return void
	 */
	public function testCreateIsPinnedToTheCaller(): void {
		$this->assertSame(
			expected: [['group' => 'authenticated', 'match' => ['userId' => '$userId']]],
			actual: ($this->authorization()['create'] ?? null)
		);

	}//end testCreateIsPinnedToTheCaller()

	/**
	 * Every create rule carries an owner match: no rule lets a member create a
	 * session owned by somebody else, and the read rules are left as they were.
	 *
	 * @return void
	 */
	public function testNoCreateRuleIsUnconditionalAndReadIsUnchanged(): void {
		$authorization = $this->authorization();
		foreach ($authorization['create'] as $rule) {
			$this->assertIsArray(actual: $rule);
			$this->assertSame(expected: '$userId', actual: ($rule['match']['userId'] ?? null));
		}

		$this->assertSame(
			expected: [
				['group' => 'authenticated', 'match' => ['userId' => '$userId']],
				['group' => 'authenticated', 'match' => ['participants' => ['$contains' => '$userId']]],
			],
			actual: ($authorization['read'] ?? null)
		);
		$this->assertArrayNotHasKey(key: 'update', array: $authorization);
		$this->assertArrayNotHasKey(key: 'delete', array: $authorization);

	}//end testNoCreateRuleIsUnconditionalAndReadIsUnchanged()
}//end class
