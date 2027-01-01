<?php

/**
 * Hermiq CredentialScopeResolver: a credential shared with the acting user is a candidate.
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

use OCA\Hermiq\Service\Credential\CredentialScopeResolver;
use OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Shared credentials as the third candidate: after the user's own and the organisation's.
 *
 *
 * @spec openspec/specs/agent-credentials/spec.md#requirement-run-time-credential-resolution-precedence
 */
#[CoversClass(\OCA\Hermiq\Service\Credential\CredentialScopeResolver::class)]
#[CoversClass(\OCA\Hermiq\Service\Credential\CredentialShareMatch::class)]
#[UsesClass(\OCA\Hermiq\Service\Credential\CredentialActor::class)]
#[UsesClass(\OCA\Hermiq\Service\Credential\CredentialLookup::class)]
#[UsesClass(\OCA\Hermiq\Service\Credential\PinnedCredentialRefusedException::class)]
class CredentialScopeResolverSharedTest extends TestCase {

	/**
	 * A brokered credential with a share list.
	 *
	 * @param string $uuid The object uuid.
	 * @param string $owner The owning user.
	 * @param array<int, array<string, mixed>> $sharedWith The share entries.
	 * @param string $organisation The credential's organisation, or '' for none.
	 * @param string $scope `personal`|`organisation`.
	 *
	 * @return ObjectEntity
	 */
	private function credential(string $uuid, string $owner, array $sharedWith, string $organisation='', string $scope='personal'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setOwner($owner);
		$entity->setObject(
			[
				'provider' => 'openai',
				'scope' => $scope,
				'organisation' => $organisation,
				'allowedApps' => ['hermiq'],
				'sharedWith' => $sharedWith,
			]
		);
		return $entity;
	}//end credential()

	/**
	 * The resolver over the given credentials, with carla in group `redactie`.
	 *
	 * @param array<int, ObjectEntity> $credentials The stored credentials.
	 *
	 * @return CredentialScopeResolver
	 */
	private function resolver(array $credentials): CredentialScopeResolver {
		$objects = new class($credentials) extends ObjectService {
			/**
			 * @param array<int, ObjectEntity> $credentials The stored credentials.
			 */
			public function __construct(
				private array $credentials,
			) {
			}

			public function setRegister(mixed $register): static {
				return $this;
			}

			public function setSchema(mixed $schema): static {
				return $this;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return $this->credentials;
			}
		};
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $uid, string $group): bool => $uid === 'carla' && $group === 'redactie');

		return new CredentialScopeResolver(objectService: $objects, groupManager: $groups);
	}//end resolver()

	/**
	 * A key anja shared with carla is used when carla has no key of her own.
	 *
	 * @return void
	 */
	public function testAKeySharedWithTheUserIsUsed(): void {
		$resolver = $this->resolver([$this->credential('cred-anja', 'anja', [['type' => 'user', 'id' => 'carla', 'permission' => 'use']])]);

		$this->assertSame('cred-anja', $resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
	}//end testAKeySharedWithTheUserIsUsed()

	/**
	 * An entry without a permission grants use, as the broker reads it.
	 *
	 * @return void
	 */
	public function testAnEntryWithoutAPermissionGrantsUse(): void {
		$resolver = $this->resolver([$this->credential('cred-anja', 'anja', [['type' => 'user', 'id' => 'carla']])]);

		$this->assertSame('cred-anja', $resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
	}//end testAnEntryWithoutAPermissionGrantsUse()

	/**
	 * A share with a group the user is in selects the key; another group does not.
	 *
	 * @return void
	 */
	public function testAGroupShareSelectsForMembersOnly(): void {
		$resolver = $this->resolver([$this->credential('cred-anja', 'anja', [['type' => 'group', 'id' => 'redactie', 'permission' => 'use']])]);

		$this->assertSame('cred-anja', $resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
		$this->assertNull($resolver->resolve(provider: 'openai', actingUserId: 'bram', organisation: 'org-a'));
	}//end testAGroupShareSelectsForMembersOnly()

	/**
	 * The user's own key and the organisation's key both go before a shared one.
	 *
	 * @return void
	 */
	public function testOwnAndOrganisationKeysGoFirst(): void {
		$shared = $this->credential('cred-shared', 'anja', [['type' => 'user', 'id' => 'carla', 'permission' => 'use']]);
		$own = $this->credential('cred-own', 'carla', []);
		$org = $this->credential('cred-org', 'admin', [], 'org-a', 'organisation');

		$this->assertSame('cred-own', $this->resolver([$shared, $org, $own])->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
		$this->assertSame('cred-org', $this->resolver([$shared, $org])->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
	}//end testOwnAndOrganisationKeysGoFirst()

	/**
	 * A share never crosses an organisation, and a share with another permission or someone else selects nothing.
	 *
	 * @return void
	 */
	public function testAShareOutsideItsOrganisationOrForSomeoneElseSelectsNothing(): void {
		$resolver = $this->resolver(
			[
				$this->credential('cred-other-org', 'anja', [['type' => 'user', 'id' => 'carla', 'permission' => 'use']], 'org-b'),
				$this->credential('cred-read', 'anja', [['type' => 'user', 'id' => 'carla', 'permission' => 'read']]),
				$this->credential('cred-bram', 'anja', [['type' => 'user', 'id' => 'bram', 'permission' => 'use']]),
			]
		);

		$this->assertNull($resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a'));
	}//end testAShareOutsideItsOrganisationOrForSomeoneElseSelectsNothing()

	/**
	 * A pinned key shared with the user is admitted; a pinned key not shared with them still stops the run.
	 *
	 * @return void
	 */
	public function testAPinnedSharedKeyIsAdmitted(): void {
		$resolver = $this->resolver(
			[
				$this->credential('cred-shared', 'anja', [['type' => 'user', 'id' => 'carla', 'permission' => 'use']]),
				$this->credential('cred-private', 'anja', []),
			]
		);

		$this->assertSame('cred-shared', $resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a', pinned: ['openai' => 'cred-shared']));

		$this->expectException(PinnedCredentialRefusedException::class);
		$resolver->resolve(provider: 'openai', actingUserId: 'carla', organisation: 'org-a', pinned: ['openai' => 'cred-private']);
	}//end testAPinnedSharedKeyIsAdmitted()
}//end class
