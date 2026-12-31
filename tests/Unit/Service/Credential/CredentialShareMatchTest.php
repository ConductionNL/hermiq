<?php

/**
 * Unit tests for CredentialShareMatch.
 *
 * @category Test
 * @package  OCA\Hermiq\Tests\Unit\Service\Credential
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
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */

declare(strict_types=1);

namespace OCA\Hermiq\Tests\Unit\Service\Credential;

use OCA\Hermiq\Service\Credential\CredentialActor;
use OCA\Hermiq\Service\Credential\CredentialShareMatch;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/**
 * A share grants use to a named user or a member of a named group, inside the credential's organisation.
 *
 * @covers \OCA\Hermiq\Service\Credential\CredentialShareMatch
 * @uses \OCA\Hermiq\Service\Credential\CredentialActor
 *
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */
final class CredentialShareMatchTest extends TestCase {

	/**
	 * A matcher whose group manager says the user is in the given groups only.
	 *
	 * @param array<int, string> $groups The groups the user is in.
	 *
	 * @return CredentialShareMatch
	 */
	private function matcher(array $groups=[]): CredentialShareMatch {
		$manager = $this->createMock(IGroupManager::class);
		$manager->method('isInGroup')->willReturnCallback(
			static fn (string $userId, string $group): bool => in_array($group, $groups, true)
		);
		return new CredentialShareMatch($manager);
	}

	/**
	 * A user share with use grants the named user and nobody else.
	 *
	 * @return void
	 */
	public function testAUserShareGrantsTheNamedUserOnly(): void {
		$data = ['sharedWith' => [['type' => 'user', 'id' => 'alice', 'permission' => 'use']]];

		$this->assertTrue($this->matcher()->grantsUse($data, new CredentialActor('alice', 'org')));
		$this->assertFalse($this->matcher()->grantsUse($data, new CredentialActor('bob', 'org')));
	}

	/**
	 * A share without a permission reads as use.
	 *
	 * @return void
	 */
	public function testAShareWithoutPermissionReadsAsUse(): void {
		$data = ['sharedWith' => [['type' => 'user', 'id' => 'alice']]];

		$this->assertTrue($this->matcher()->grantsUse($data, new CredentialActor('alice', null)));
	}

	/**
	 * A permission other than use does not grant use.
	 *
	 * @return void
	 */
	public function testAnotherPermissionDoesNotGrantUse(): void {
		$data = ['sharedWith' => [['type' => 'user', 'id' => 'alice', 'permission' => 'manage']]];

		$this->assertFalse($this->matcher()->grantsUse($data, new CredentialActor('alice', null)));
	}

	/**
	 * A group share grants a member of that group, not a user outside it.
	 *
	 * @return void
	 */
	public function testAGroupShareGrantsItsMembers(): void {
		$data = ['sharedWith' => [['type' => 'group', 'id' => 'ops', 'permission' => 'use']]];

		$this->assertTrue($this->matcher(['ops'])->grantsUse($data, new CredentialActor('carol', null)));
		$this->assertFalse($this->matcher(['sales'])->grantsUse($data, new CredentialActor('carol', null)));
	}

	/**
	 * Without a group manager a group share matches nobody.
	 *
	 * @return void
	 */
	public function testAGroupShareMatchesNobodyWithoutAGroupManager(): void {
		$data = ['sharedWith' => [['type' => 'group', 'id' => 'ops']]];

		$this->assertFalse((new CredentialShareMatch())->grantsUse($data, new CredentialActor('carol', null)));
	}

	/**
	 * A credential of another organisation is never matched, even by name.
	 *
	 * @return void
	 */
	public function testAShareNeverCrossesAnOrganisation(): void {
		$data = ['organisation' => 'org-a', 'sharedWith' => [['type' => 'user', 'id' => 'alice']]];

		$this->assertFalse($this->matcher()->grantsUse($data, new CredentialActor('alice', 'org-b')));
		$this->assertTrue($this->matcher()->grantsUse($data, new CredentialActor('alice', 'org-a')));
	}

	/**
	 * Nothing shared, a malformed list, an empty id or an actor without a user grant nothing.
	 *
	 * @return void
	 */
	public function testMissingOrMalformedSharesGrantNothing(): void {
		$actor = new CredentialActor('alice', null);

		$this->assertFalse($this->matcher()->grantsUse([], $actor));
		$this->assertFalse($this->matcher()->grantsUse(['sharedWith' => []], $actor));
		$this->assertFalse($this->matcher()->grantsUse(['sharedWith' => 'alice'], $actor));
		$this->assertFalse($this->matcher()->grantsUse(['sharedWith' => ['alice']], $actor));
		$this->assertFalse($this->matcher()->grantsUse(['sharedWith' => [['type' => 'user', 'id' => '']]], $actor));
		$this->assertFalse(
			$this->matcher()->grantsUse(['sharedWith' => [['type' => 'user', 'id' => 'alice']]], new CredentialActor(null, null))
		);
	}
}
